<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Agents\OutOfBudget;
use App\Services\AI\Fal;
use App\Services\AI\GeminiService;
use App\Services\Media;
use App\Services\RoomActions;
use App\Services\SitePictures;
use App\Services\WarRoom\Desk;
use App\Services\WarRoom\Roster;
use App\Services\WarRoom\WarRoom;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * /admin/war-room — the owner's AI staff. See App\Services\WarRoom\WarRoom for
 * the rules. No queue worker runs in production, so the page drives the work:
 * the owner's message is stored and answered by each member in its own request,
 * and the morning sitting can be held from the page one member at a time.
 */
class AdminWarRoomController extends Controller
{
    /** GET /api/admin/war-room — the switch, the money, the roster and what the forms offer. */
    public function show()
    {
        return self::state();
    }

    /** PUT /api/admin/war-room */
    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled'     => ['sometimes', 'boolean'],
            'monthly_cap' => ['sometimes', 'integer', 'min:' . WarRoom::LIMITS['monthly_cap'][0], 'max:' . WarRoom::LIMITS['monthly_cap'][1]],
            'daily'       => ['sometimes', 'boolean'],
            'pictures'    => ['sometimes', 'boolean'],
            'focus'       => ['sometimes', 'nullable', 'string', 'max:600'],
            'brief'       => ['sometimes', 'nullable', 'string', 'max:12000'],
        ]);
        if (array_key_exists('brief', $data)) WarRoom::setBrief($data['brief']);
        if (array_key_exists('focus', $data)) $data['focus'] = (string) $data['focus'];
        WarRoom::setConfig($data);

        return self::state();
    }

    // ─── Staff ─────────────────────────────────────────────────────

    /** POST /api/admin/war-room/staff — hire someone the owner described. */
    public function hire(Request $request)
    {
        $data = $request->validate(self::staffRules(true));

        return self::guarded(function () use ($data) {
            WarRoom::hire($data);

            return self::state();
        });
    }

    /** PUT /api/admin/war-room/staff/{id} — change a role, a model, a brief; dismiss or hire back. */
    public function staff(Request $request, string $id)
    {
        $data = $request->validate(self::staffRules(false) + ['status' => ['sometimes', Rule::in(['active', 'fired'])]]);
        if (! WarRoom::member($id)) abort(404);
        $row = WarRoom::clean($data, false);
        if (isset($row['name']) && $row['name'] === '') unset($row['name']);
        if (isset($row['title']) && $row['title'] === '') unset($row['title']);
        if ($row) DB::table('war_room_staff')->where('id', $id)->update($row + ['updated_at' => now()]);
        if (isset($data['status'])) WarRoom::setStatus($id, $data['status'] === 'active');

        return self::state();
    }

    private static function staffRules(bool $new): array
    {
        $need = $new ? 'required' : 'sometimes';

        return [
            'name'           => [$need, 'string', 'max:80'],
            'title'          => [$need, 'string', 'max:120'],
            'department'     => ['sometimes', Rule::in(array_keys(Roster::DEPARTMENTS))],
            'profile'        => ['sometimes', 'nullable', 'string', 'max:800'],
            'brief'          => ['sometimes', 'nullable', 'string', 'max:2000'],
            'model'          => ['sometimes', Rule::in(array_keys(WarRoom::MODELS))],
            'picture_engine' => ['sometimes', 'nullable', Rule::in(array_keys(WarRoom::PICTURES))],
            'desks'          => ['sometimes', 'array'],
            'desks.*'        => [Rule::in(array_keys(Desk::DESKS))],
            'search'         => ['sometimes', 'boolean'],
        ];
    }

    // ─── Talking ───────────────────────────────────────────────────

    /** GET /api/admin/war-room/staff/{id} — one member's file: work record and six months of pay. */
    public function member(string $id)
    {
        $r = WarRoom::record($id);
        abort_unless($r, 404);

        return ['record' => $r];
    }

    /** GET /api/admin/war-room/thread?staff=ID&before=ID — the meeting, or a private word. */
    public function thread(Request $request)
    {
        return WarRoom::thread(WarRoom::threadOf($request->query('staff') ?: null), $request->query('before') ?: null);
    }

    /** POST /api/admin/war-room/say {body, staff?} — the owner speaks; answers `to_answer` (staff ids) for the page to ask in turn. */
    public function say(Request $request)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:4000'], 'staff' => ['sometimes', 'nullable', 'string', 'max:26']]);

        return self::guarded(fn () => WarRoom::say(WarRoom::threadOf($data['staff'] ?? null), $data['body'], Auth::guard('web')->id()));
    }

    /**
     * POST /api/admin/war-room/answer {staff_id, staff?, resume?} — one STEP of a member's answer.
     * Answers `message` when they have spoken, or `pending` (a token) + `doing` (the tools they just
     * used) when they went to their tools: the page asks again with `resume`, so no request holds
     * more than one model call and its tools.
     */
    public function answer(Request $request)
    {
        $data = $request->validate(['staff_id' => ['required', 'string', 'max:26'], 'staff' => ['sometimes', 'nullable', 'string', 'max:26'], 'resume' => ['sometimes', 'nullable', 'string', 'max:26']]);
        set_time_limit(120);

        return self::guarded(function () use ($data) {
            $r = WarRoom::answer($data['staff_id'], WarRoom::threadOf($data['staff'] ?? null), $data['resume'] ?? null);

            return (isset($r['pending']) ? $r : ['message' => $r]) + ['money' => self::money()];
        });
    }

    // ─── Approvals: what a member asked to change ──────────────────

    /** GET /api/admin/war-room/actions?page= — waiting first, then what was decided. */
    public function actions(Request $request)
    {
        return WarRoom::actions(max(1, (int) $request->query('page', 1)));
    }

    /**
     * POST /api/admin/war-room/actions/{id}/approve — the ONE place a member's request becomes a change.
     * RoomActions checks it again against the shop as it is now, and runs it once.
     */
    public function approve(string $id)
    {
        $row = DB::table('war_room_actions')->where('id', $id)->first();
        abort_unless($row, 404);
        set_time_limit(120);
        $r = RoomActions::run($id, Auth::guard('web')->user()?->email);

        return ['action' => WarRoom::presentAction(DB::table('war_room_actions')->where('id', $id)->first()), 'ok' => $r['ok'], 'message' => $r['result'], 'pending' => DB::table('war_room_actions')->where('status', 'pending')->count()];
    }

    /** POST /api/admin/war-room/actions/{id}/decline {note?} — the reason goes into the member's notebook. */
    public function decline(Request $request, string $id)
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:300']]);

        return self::guarded(fn () => ['action' => WarRoom::declineAction($id, $data['note'] ?? null, Auth::guard('web')->user()?->email), 'pending' => DB::table('war_room_actions')->where('status', 'pending')->count()]);
    }

    // ─── Proposals ─────────────────────────────────────────────────

    /** GET /api/admin/war-room/proposals?status=&page= */
    public function proposals(Request $request)
    {
        $status = in_array($request->query('status'), ['new', 'accepted', 'declined', 'done'], true) ? $request->query('status') : null;

        return WarRoom::proposals($status, max(1, (int) $request->query('page', 1)));
    }

    /** POST /api/admin/war-room/staff/{id}/propose {topic, room?} — ask one member for a proposal. */
    public function propose(Request $request, string $id)
    {
        $data = $request->validate(['topic' => ['required', 'string', 'max:600'], 'room' => ['sometimes', 'boolean']]);
        set_time_limit(150);

        return self::guarded(fn () => ['message' => WarRoom::propose($id, trim($data['topic']), ! empty($data['room']) ? WarRoom::ROOM : WarRoom::threadOf($id)), 'money' => self::money()]);
    }

    /** POST /api/admin/war-room/proposals/{id}/picture {brief?} — make (or remake) its picture. */
    public function picture(Request $request, string $id)
    {
        $data = $request->validate(['brief' => ['sometimes', 'nullable', 'string', 'max:900']]);
        set_time_limit(180);

        return self::guarded(fn () => ['message' => WarRoom::picture($id, $data['brief'] ?? null), 'money' => self::money()]);
    }

    /** GET /api/admin/war-room/proposals/{id} — also how the page asks after a picture still being made. */
    public function proposal(string $id)
    {
        $row = DB::table('war_room_messages')->where('id', $id)->where('kind', 'proposal')->first();
        if (! $row) abort(404);

        return ['message' => $row->image_status === 'making' ? WarRoom::collectPicture($id) : WarRoom::present($row)];
    }

    /** POST /api/admin/war-room/proposals/{id}/decide {status, note?} */
    public function decide(Request $request, string $id)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['new', 'accepted', 'declined', 'done'])], 'note' => ['sometimes', 'nullable', 'string', 'max:590']]);

        return self::guarded(fn () => ['message' => WarRoom::decide($id, $data['status'], $data['note'] ?? null)]);
    }

    /** POST /api/admin/war-room/proposals/{id}/tick {step, done} */
    public function tick(Request $request, string $id)
    {
        $data = $request->validate(['step' => ['required', 'integer', 'min:0', 'max:20'], 'done' => ['required', 'boolean']]);

        return self::guarded(fn () => ['message' => WarRoom::tick($id, (int) $data['step'], (bool) $data['done'])]);
    }

    /**
     * POST /api/admin/war-room/proposals/{id}/keep — copy its picture into the site's
     * picture library (/admin/content), where it can go on the hero. A COPY, so
     * deleting it from one place never breaks the other. Only the wide shape fits there.
     */
    public function keep(string $id)
    {
        $row = DB::table('war_room_messages')->where('id', $id)->where('kind', 'proposal')->first();
        if (! $row || ! $row->image_url || ! Media::isUnder($row->image_url, WarRoom::DIR)) abort(404);
        $p = json_decode((string) $row->proposal, true) ?: [];
        if (($p['shape'] ?? 'wide') !== 'wide') return response()->json(['message' => 'Only a wide picture fits the website\'s hero. Download this one instead.'], 422);
        if (! empty($p['kept'])) return ['message' => WarRoom::present($row)];
        $bytes = Media::get($row->image_url);
        if (! $bytes) return response()->json(['message' => 'The picture could not be read.'], 422);
        $ext = strtolower(pathinfo(parse_url($row->image_url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)) ?: 'png';
        DB::table('site_pictures')->insert([
            'id' => (string) Str::ulid(), 'url' => Media::put(SitePictures::DIR, in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true) ? $ext : 'png', $bytes), 'shape' => '16:9',
            'prompt' => Str::limit((string) ($p['image_brief'] ?? ''), 900, ''), 'cost' => 0, 'made_by' => 'War Room', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $p['kept'] = true;
        DB::table('war_room_messages')->where('id', $id)->update(['proposal' => json_encode($p), 'updated_at' => now()]);

        return ['message' => WarRoom::present(DB::table('war_room_messages')->where('id', $id)->first())];
    }

    // ─── The morning sitting, held from the page ───────────────────

    /** POST /api/admin/war-room/sitting — who still has to sit today (the page then asks each). */
    public function sitting()
    {
        if (! WarRoom::settings()['enabled']) return response()->json(['message' => 'The War Room is switched off.'], 422);

        return ['to_sit' => WarRoom::toSit(), 'done' => DB::table('war_room_messages')->where('for_date', WarRoom::today())->where('kind', 'briefing')->exists()];
    }

    /** POST /api/admin/war-room/staff/{id}/sit — one member's morning: a proposal or nothing. */
    public function sit(string $id)
    {
        set_time_limit(150);

        return self::guarded(fn () => ['message' => WarRoom::sit($id), 'money' => self::money()]);
    }

    /** POST /api/admin/war-room/sitting/close — the Chief of Staff's briefing and the bell, once a day. */
    public function close()
    {
        set_time_limit(120);

        return self::guarded(fn () => ['message' => WarRoom::closeSitting(), 'money' => self::money()]);
    }

    // ───────────────────────────────────────────────────────────────

    private static function guarded(\Closure $do)
    {
        try {
            return $do();
        } catch (OutOfBudget $e) {
            return response()->json(['message' => $e->getMessage(), 'needs' => 'budget'], 402);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private static function money(): array
    {
        $s = WarRoom::settings();

        return ['spent' => round(WarRoom::spent(), 4), 'left' => round(WarRoom::left(), 4), 'cap' => $s['monthly_cap'] / 100];
    }

    // ─── Goals: the owner's, never a member's ─────────────────────

    /** POST /api/admin/war-room/goals · PUT …/goals/{id} */
    public function saveGoal(Request $request, ?string $id = null)
    {
        $d = $request->validate([
            'title' => [$id ? 'sometimes' : 'required', 'string', 'max:160'],
            'why' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'metric' => ['sometimes', 'nullable', 'string', 'max:30'],
            'target' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'starts_on' => ['sometimes', 'nullable', 'date'],
            'due_on' => ['sometimes', 'nullable', 'date'],
            'lead_staff_id' => ['sometimes', 'nullable', 'string', 'max:26'],
            'status' => ['sometimes', 'in:active,done,dropped'],
        ]);
        if ($id) {
            $g = DB::table('war_room_goals')->where('id', $id)->first();
            if (! $g) return response()->json(['error' => 'That goal is no longer there.'], 404);
            $d += (array) $g;
        }
        try {
            return ['goals' => \App\Services\WarRoom\Goals::save($d, $id)];
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /** DELETE /api/admin/war-room/goals/{id} */
    public function deleteGoal(string $id)
    {
        return ['goals' => \App\Services\WarRoom\Goals::remove($id)];
    }

    /** GET /api/admin/war-room/outreach — the public places and sellers the team found, each with a first line. Nothing is sent from here. */
    public function outreach()
    {
        return ['leads' => \App\Services\WarRoom\Outreach::all()];
    }

    /** PUT /api/admin/war-room/outreach/{id} — where the owner's own conversation stands. */
    public function outreachStatus(Request $request, string $id)
    {
        \App\Services\WarRoom\Outreach::setStatus($id, (string) $request->input('status'));

        return $this->outreach();
    }

    /** DELETE /api/admin/war-room/outreach/{id} */
    public function outreachRemove(string $id)
    {
        \App\Services\WarRoom\Outreach::remove($id);

        return $this->outreach();
    }

    private static function state(): array
    {
        $staff = WarRoom::staff();
        $prices = [];
        foreach (WarRoom::MODELS as $id => $m) {
            [$in, $out] = GeminiService::modelPrice($id);
            $prices[] = ['id' => $id, 'name' => $m['name'], 'for' => $m['for'], 'in' => $in, 'out' => $out];
        }

        return [
            'settings' => WarRoom::settings(),
            'goals' => \App\Services\WarRoom\Goals::all(),
            'brief' => WarRoom::brief(),
            'analytics' => \App\Services\Ga4::connection(),
            'money' => self::money(),
            'staff' => $staff,
            'departments' => Roster::DEPARTMENTS,
            'options' => [
                'models' => $prices,
                'pictures' => array_map(fn ($k, $p) => ['id' => $k, 'name' => $p['name'], 'cost' => $p['cost'], 'ready' => $k === 'google' ? app(GeminiService::class)->isConfigured() : Fal::configured()], array_keys(WarRoom::PICTURES), WarRoom::PICTURES),
                'desks' => Desk::DESKS,
                'shapes' => array_map(fn ($s) => $s[0], WarRoom::SHAPES),
                'max_staff' => WarRoom::MAX_STAFF,
                'metrics' => array_map(fn ($k, $v) => ['id' => $k, 'name' => $v[0], 'unit' => $v[1]], array_keys(\App\Services\WarRoom\Goals::METRICS), \App\Services\WarRoom\Goals::METRICS),
            ],
            'ready' => app(GeminiService::class)->isConfigured(),
            'last_daily' => WarRoom::lastDaily(),
            'sat_today' => DB::table('war_room_messages')->where('for_date', WarRoom::today())->where('kind', 'briefing')->exists(),
            'new_proposals' => DB::table('war_room_messages')->where('kind', 'proposal')->where('status', 'new')->count(),
            'pending_actions' => DB::table('war_room_actions')->where('status', 'pending')->count(),
            'telegram' => array_map(fn ($c) => '@' . $c, array_keys(\App\Services\TelegramChannels::watched())),
            // The floor: what each member did at today's sitting, and the latest briefing.
            'today' => DB::table('war_room_messages')->where('for_date', WarRoom::today())->whereIn('kind', ['proposal', 'pass'])->get(['id', 'staff_id', 'kind', 'proposal', 'image_url'])
                ->mapWithKeys(fn ($r) => [$r->staff_id => $r->kind === 'proposal'
                    ? ['state' => 'raised', 'id' => $r->id, 'title' => (string) (json_decode((string) $r->proposal, true)['title'] ?? 'A proposal'), 'image_url' => $r->image_url]
                    : ['state' => 'passed']])->all() ?: new \stdClass(),
            'briefing' => ($b = DB::table('war_room_messages')->where('kind', 'briefing')->orderByDesc('id')->first()) ? WarRoom::present($b) : null,
        ];
    }
}
