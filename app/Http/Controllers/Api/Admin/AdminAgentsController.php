<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContentItem;
use App\Services\AI\GeminiService;
use App\Services\Agents\Agents;
use App\Services\Agents\Guard;
use App\Models\Persona;
use App\Services\Agents\OutOfBudget;
use App\Services\Agents\Personas;
use App\Services\Agents\Video;
use App\Services\Agents\Publisher;
use App\Services\Agents\Studio;
use App\Services\Agents\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Services\Agents\Lookbooks;

/**
 * /admin/agents — the switch, the budget, and the queue of drafts waiting for
 * a person. See App\Services\Agents\Agents for the rules. No queue worker runs
 * in production, so the page drives the work itself: `run` plans (one model
 * call), then `produce` is called once per item.
 */
class AdminAgentsController extends Controller
{
    /** GET /api/admin/agents — settings, money, and whether the scheduler has ever called. */
    public function show()
    {
        return self::state();
    }

    /** PUT /api/admin/agents */
    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled'       => ['sometimes', 'boolean'],
            'monthly_cap'   => ['sometimes', 'integer', 'min:' . Agents::LIMITS['monthly_cap'][0], 'max:' . Agents::LIMITS['monthly_cap'][1]],
            'posts_per_day' => ['sometimes', 'integer', 'min:' . Agents::LIMITS['posts_per_day'][0], 'max:' . Agents::LIMITS['posts_per_day'][1]],
            'pictures'      => ['sometimes', 'boolean'],
            'platforms'     => ['sometimes', 'array', 'min:1'],
            'platforms.*'   => [Rule::in(Agents::PLATFORMS)],
            'voice'         => ['sometimes', 'nullable', 'string', 'max:600'],
            'reels'         => ['sometimes', 'boolean'],
            'reel_seconds'  => ['sometimes', 'integer', 'min:' . Agents::LIMITS['reel_seconds'][0], 'max:' . Agents::LIMITS['reel_seconds'][1]],
            'auto_post'     => ['sometimes', 'array'],
            'auto_post.*'   => [Rule::in(array_merge(Publisher::PLATFORMS, array_keys(Publisher::STORIES)))],
            'stories'       => ['sometimes', 'boolean'],
            'story_music'   => ['sometimes', Rule::in(array_keys(\App\Services\Agents\Stories::MUSIC))],
            'reel_voice'    => ['sometimes', 'boolean'],
            'reel_trends'   => ['sometimes', 'boolean'],
            'post_mode'     => ['sometimes', Rule::in(['now', 'schedule'])],
            'post_times'    => ['sometimes', 'array', 'min:1', 'max:' . Agents::MAX_POST_TIMES],
            'post_times.*'  => ['string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d$/'],
        ], ['post_times.*.regex' => 'Each posting time is a time of day, like 09:00 or 18:30.']);
        if (array_key_exists('voice', $data)) $data['voice'] = (string) $data['voice'];
        Agents::setConfig($data);

        return self::state();
    }

    /** GET /api/admin/agents/items?status=&page= */
    public function items(Request $request)
    {
        $groups = [
            'review'   => ['planned', 'review', 'flagged', 'failed'],
            'approved' => ['approved'],
            'posted'   => ['posted'],
            'rejected' => ['rejected'],
        ];
        $tab = (string) $request->query('status', 'review');
        $per = in_array((int) $request->query('per'), [10, 25, 50, 100], true) ? (int) $request->query('per') : 10;
        $q = ContentItem::whereIn('status', $groups[$tab] ?? $groups['review']);
        $total = (clone $q)->count();
        $last = max(1, (int) ceil($total / $per));
        $page = min($last, max(1, (int) $request->query('page', 1)));      // a page that no longer exists is the last one, not an empty list

        return [
            'items' => $q->orderByDesc('id')->offset(($page - 1) * $per)->limit($per)->get()->map(fn ($i) => self::shape($i))->all(),
            'pagination' => ['page' => $page, 'last_page' => $last, 'total' => $total, 'per' => $per,
                'from' => $total ? ($page - 1) * $per + 1 : 0, 'to' => min($total, $page * $per)],
            'counts' => collect($groups)->map(fn ($statuses) => ContentItem::whereIn('status', $statuses)->count())->all(),
        ];
    }

    /** POST /api/admin/agents/run — the Director's sitting, now. Returns the planned items; the page then makes each. */
    public function run()
    {
        try {
            $plan = Agents::plan('manual', (string) Auth::guard('web')->id());
        } catch (OutOfBudget $e) {
            return response()->json(['error' => $e->getMessage() . ' Raise the cap or wait for next month.'], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['items' => array_map(fn ($i) => self::shape($i), $plan['items']), 'note' => $plan['note']] + self::state();
    }

    /** POST /api/admin/agents/items/{id}/produce — write, picture and check one planned item. */
    public function produce(string $id)
    {
        $item = ContentItem::findOrFail($id);
        try {
            $item = Agents::produce($item);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['item' => self::shape($item)] + self::state();
    }

    /** PUT /api/admin/agents/items/{id} — staff's own edits. The free checks run again on what they wrote. */
    public function edit(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        if (! in_array($item->status, ['review', 'flagged', 'approved'], true)) return response()->json(['error' => 'This draft can\'t be edited now.'], 422);
        $data = $request->validate(['variants' => ['required', 'array'], 'variants.*' => ['nullable', 'string', 'max:2200'], 'reel_script' => ['sometimes', 'nullable', 'string', 'max:300'], 'reel_talk' => ['sometimes', 'nullable', 'string', 'max:300']]);
        if (array_key_exists('reel_script', $data)) $item->reel_script = trim((string) $data['reel_script']) ?: null;
        if (array_key_exists('reel_talk', $data)) $item->reel_talk = trim((string) $data['reel_talk']) ?: null;

        $variants = (array) $item->variants;
        foreach ($data['variants'] as $where => $text) {
            if (isset($variants[$where])) $variants[$where] = trim((string) $text);
        }
        $item->variants = $variants;
        if (isset($variants['instagram'])) $item->caption = $variants['instagram'];
        // The rule findings are worked out afresh. The reviewer's findings can't be re-run for
        // free, so: one about the picture stays until the picture is redone, and one about a
        // claim stays for as long as the words it quoted are still in the post.
        $text = \Illuminate\Support\Str::lower(implode("\n", $variants));
        $kept = array_values(array_filter((array) $item->issues, function ($i) use ($text) {
            if (str_starts_with($i, 'The AI picture')) return true;
            $prefix = 'Says something the shop\'s records don\'t: ';

            return str_starts_with($i, $prefix) && str_contains($text, \Illuminate\Support\Str::lower(trim(substr($i, strlen($prefix)), " \"'…")));
        }));
        $item->issues = array_values(array_unique(array_merge($kept, Guard::rules($item))));
        if ($item->status !== 'approved') $item->status = $item->issues ? 'flagged' : 'review';
        $item->save();

        return ['item' => self::shape($item)];
    }

    /** POST /api/admin/agents/items/{id}/redo { what: picture|words } — a paid second try, inside the budget. */
    public function redo(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        $what = $request->validate(['what' => ['required', Rule::in(['picture', 'words'])]])['what'];
        if (! in_array($item->status, ['review', 'flagged'], true)) return response()->json(['error' => 'Only a draft waiting for review can be redone.'], 422);
        if (! Agents::settings()['enabled']) return response()->json(['error' => 'The agents are switched off.'], 422);
        set_time_limit(240);

        try {
            if ($what === 'picture') {
                Studio::discard($item);
                // A reel made from the old picture no longer matches the post.
                if ($item->video_url || $item->video_status) Video::discard($item);
                if ($item->story_url || $item->story_status) \App\Services\Agents\Stories::discard($item);
                $item->cost += Studio::picture($item);
            } else {
                $item->cost += Writer::write($item);
            }
            $item->cost += Guard::check($item);
            $item->status = $item->issues ? 'flagged' : 'review';
            $item->save();
        } catch (OutOfBudget $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'That didn\'t work: ' . $e->getMessage()], 422);
        }

        return ['item' => self::shape($item)] + self::state();
    }

    /** POST /api/admin/agents/items/{id}/decide { decision: approve|reject|posted|reopen, reason? } */
    public function decide(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject', 'posted', 'reopen'])], 'reason' => ['nullable', 'string', 'max:300']]);
        $allowed = [
            'approve' => ['review', 'flagged'], 'reject' => ['planned', 'review', 'flagged', 'failed', 'approved'],
            'posted' => ['approved'], 'reopen' => ['approved', 'rejected'],
        ][$data['decision']];
        if (! in_array($item->status, $allowed, true)) return response()->json(['error' => 'That can\'t be done to this draft now.'], 422);

        $who = (string) Auth::guard('web')->id();
        match ($data['decision']) {
            'approve' => $item->fill(['status' => 'approved', 'reviewed_by' => $who, 'reviewed_at' => now()]),
            // The reason is the Director's lesson for next time — see Director::brief().
            'reject'  => tap($item, function ($i) { Video::discard($i); \App\Services\Agents\Stories::discard($i); })->fill(['status' => 'rejected', 'reject_reason' => trim((string) ($data['reason'] ?? '')) ?: null, 'reviewed_by' => $who, 'reviewed_at' => now()]),
            'posted'  => $item->fill(['status' => 'posted', 'posted_at' => now()]),
            'reopen'  => $item->fill(['status' => $item->caption ? ($item->issues ? 'flagged' : 'review') : 'planned', 'reject_reason' => null]),
        };
        $item->save();

        // "Post when I approve": the approval just given is the person. This answers at once with WHERE it
        // should now go; the page posts to each in its own request (a reel takes too long for one).
        // "Post at set times": it waits for the next free posting time instead, and agents:publish-due posts it.
        $toPost = $data['decision'] === 'approve' ? Publisher::dueOnApproval($item) : [];
        if ($toPost && Agents::settings()['post_mode'] === 'schedule') {
            $item->forceFill(['scheduled_for' => Agents::nextSlot()])->save();
            $toPost = [];
        }
        if (in_array($data['decision'], ['reject', 'reopen', 'posted'], true) && $item->scheduled_for) $item->forceFill(['scheduled_for' => null])->save();

        return ['item' => self::shape($item->fresh()), 'to_post' => $toPost];
    }

    /**
     * POST /api/admin/agents/items/{id}/schedule { action: now | cancel | next }
     * now = take it off the schedule and post it at once (answers with where to post, like approving);
     * cancel = take it off the schedule (it stays under "Ready to post"); next = give it the next free time.
     */
    public function schedule(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        $action = $request->validate(['action' => ['required', Rule::in(['now', 'cancel', 'next'])]])['action'];
        if ($item->status !== 'approved') return response()->json(['error' => 'Only a draft that is ready to post can be scheduled.'], 422);

        $item->forceFill(['scheduled_for' => $action === 'next' ? Agents::nextSlot() : null])->save();

        return ['item' => self::shape($item->fresh()), 'to_post' => $action === 'now' ? Publisher::dueOnApproval($item) : []];
    }

    /** POST /api/admin/agents/items/{id}/publish { platform } — put an approved draft on Facebook or Instagram now. */
    public function publish(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        $platform = $request->validate(['platform' => ['required', Rule::in(array_merge(Publisher::PLATFORMS, array_keys(Publisher::STORIES)))]])['platform'];
        $r = Publisher::publish($item, $platform, (string) Auth::guard('web')->id());

        return response()->json(['result' => $r, 'item' => self::shape($item->fresh())], $r['status'] === 'failed' ? 422 : 200);
    }

    // ─── Reels ─────────────────────────────────────────────────────

    /** POST /api/admin/agents/items/{id}/reel — start a reel from this draft's picture. Paid; the page then asks after it. */
    public function startReel(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        $data = $request->validate(['mode' => ['sometimes', Rule::in(Video::MODES)], 'engine' => ['sometimes', Rule::in(array_keys(Video::ENGINES))],
            'style' => ['sometimes', Rule::in(Video::STYLES)], 'sound' => ['sometimes', Rule::in(Video::SOUNDS)]]);
        $mode = $data['mode'] ?? 'voiceover';
        try {
            Video::start($item, $mode, $data['engine'] ?? 'google', $data['style'] ?? 'show_first', $data['sound'] ?? 'music');
        } catch (OutOfBudget $e) {
            return response()->json(['error' => $e->getMessage() . ' Raise the cap or wait for next month.'], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['item' => self::shape($item->fresh())] + self::state();
    }

    /** GET /api/admin/agents/items/{id}/reel — is it ready yet? Collects and stores it the moment it is. */
    public function reel(string $id)
    {
        $item = Video::collect(ContentItem::findOrFail($id));

        return ['item' => self::shape($item)] + ($item->video_status === 'making' ? [] : self::state());
    }

    /** POST /api/admin/agents/items/{id}/reel-idea — throw away the reel's plan; the next "Make a reel" writes a new one. */
    public function newReelIdea(string $id)
    {
        $item = ContentItem::findOrFail($id);
        if ($item->video_status === 'making') return response()->json(['error' => 'Wait for the reel being made first.'], 422);
        $item->forceFill(['reel_plan' => null])->save();

        return ['item' => self::shape($item->fresh())];
    }

    /** DELETE /api/admin/agents/items/{id}/reel — post the picture after all. */
    public function removeReel(string $id)
    {
        $item = ContentItem::findOrFail($id);
        Video::discard($item);

        return ['item' => self::shape($item->fresh())];
    }

    // ─── Stories ───────────────────────────────────────────────────

    /** POST /api/admin/agents/items/{id}/story { music } — start a story clip (the picture moving, with music). Paid. */
    public function startStory(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        $music = $request->validate(['music' => ['sometimes', Rule::in(array_keys(\App\Services\Agents\Stories::MUSIC))]])['music'] ?? 'afro';
        try {
            \App\Services\Agents\Stories::start($item, $music);
        } catch (OutOfBudget $e) {
            return response()->json(['error' => $e->getMessage() . ' Raise the cap or wait for next month.'], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['item' => self::shape($item->fresh())] + self::state();
    }

    /** GET /api/admin/agents/items/{id}/story — is the clip ready yet? Collects it the moment it is. */
    public function story(string $id)
    {
        $item = \App\Services\Agents\Stories::collect(ContentItem::findOrFail($id));

        return ['item' => self::shape($item)] + ($item->story_status === 'making' ? [] : self::state());
    }

    /** DELETE /api/admin/agents/items/{id}/story — the story is the picture after all. */
    public function removeStory(string $id)
    {
        $item = ContentItem::findOrFail($id);
        \App\Services\Agents\Stories::discard($item);

        return ['item' => self::shape($item->fresh())];
    }

    // ─── Lookbooks: several approved pieces in one album ───────────

    /** GET /api/admin/agents/lookbooks */
    public function lookbooks()
    {
        return [
            'lookbooks' => DB::table('lookbooks')->where('status', '!=', 'rejected')->orderByDesc('created_at')->limit(12)->get()->map(fn ($l) => Lookbooks::shape($l))->all(),
            'ready' => count(Lookbooks::candidates()),
            'min' => Lookbooks::MIN,
        ];
    }

    /** POST /api/admin/agents/lookbooks — the Director puts one together from approved drafts. One small text call. */
    public function makeLookbook()
    {
        try {
            $made = Lookbooks::make((string) Auth::guard('web')->id());
        } catch (OutOfBudget $e) {
            return response()->json(['error' => $e->getMessage() . ' Raise the cap or wait for next month.'], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['lookbook' => $made] + $this->lookbooks();
    }

    /** PUT /api/admin/agents/lookbooks/{id} { title?, intro?, remove?, status? } — the words, taking a piece out, approving or turning down. */
    public function updateLookbook(Request $request, string $id)
    {
        $l = DB::table('lookbooks')->where('id', $id)->first();
        abort_unless($l, 404);
        if ($l->status === 'posted') return response()->json(['error' => 'It has been posted, so it can no longer be changed.'], 422);
        $data = $request->validate([
            'title'  => ['sometimes', 'string', 'min:2', 'max:80'],
            'intro'  => ['sometimes', 'nullable', 'string', 'max:300'],
            'remove' => ['sometimes', 'string'],
            'status' => ['sometimes', Rule::in(['review', 'approved', 'rejected'])],
        ]);
        $patch = [];
        if (isset($data['title'])) $patch['title'] = trim($data['title']);
        if (array_key_exists('intro', $data)) $patch['intro'] = trim((string) $data['intro']) ?: null;
        if (isset($data['remove'])) {
            $ids = array_values(array_filter((array) json_decode((string) $l->item_ids, true), fn ($i) => $i !== $data['remove']));
            if (count($ids) < Lookbooks::MIN) return response()->json(['error' => 'A lookbook needs at least ' . Lookbooks::MIN . ' pieces.'], 422);
            $patch['item_ids'] = json_encode($ids);
        }
        // Changed words are looked at again by a person before anything is posted.
        if ($patch && $l->status === 'approved' && ! isset($data['status'])) $patch['status'] = 'review';
        if ($patch) DB::table('lookbooks')->where('id', $id)->update($patch + ['updated_at' => now()]);

        if (isset($data['status'])) {
            if ($data['status'] === 'approved') {
                $issues = Lookbooks::find($id)['issues'];
                if ($issues) return response()->json(['error' => $issues[0], 'lookbook' => Lookbooks::find($id)], 422);
            }
            DB::table('lookbooks')->where('id', $id)->update(['status' => $data['status'], 'updated_at' => now()]);
        }

        return ['lookbook' => Lookbooks::find($id)];
    }

    /** POST /api/admin/agents/lookbooks/{id}/publish { platform } — one platform per request, like drafts. */
    public function publishLookbook(Request $request, string $id)
    {
        $platform = $request->validate(['platform' => ['required', Rule::in(Publisher::PLATFORMS)]])['platform'];
        $r = Lookbooks::publish($id, $platform, (string) Auth::guard('web')->id());

        return ['result' => $r, 'lookbook' => Lookbooks::find($id)];
    }

    // ─── Personas: the shop's AI stylists ──────────────────────────

    /** POST /api/admin/agents/personas { name, gender, look, voice? } */
    public function storePersona(Request $request)
    {
        if (Persona::where('status', '!=', 'retired')->count() >= Personas::MAX) return response()->json(['error' => 'That is the most stylists the shop can have. Retire one first.'], 422);
        $p = Persona::create($this->personaFields($request, true) + ['status' => 'draft']);
        // "A real person" is only a claim here; it becomes true with the say-so and photos (personaPhotos).

        return ['persona' => self::personaShape($p)] + self::state();
    }

    /** PUT /api/admin/agents/personas/{id} { name?, gender?, look?, voice?, status?: active|retired } */
    public function updatePersona(Request $request, string $id)
    {
        $p = Persona::findOrFail($id);
        $data = $this->personaFields($request, false);
        $status = $request->validate(['status' => ['sometimes', Rule::in(['active', 'retired'])]])['status'] ?? null;
        if ($status === 'active' && ! $p->portrait_url) return response()->json(['error' => 'Approve a portrait first — she needs a face before she can work.'], 422);
        $p->update($data + ($status ? ['status' => $status] : []));
        if ($status === 'retired') Personas::forget($p);

        return ['persona' => self::personaShape($p)] + self::state();
    }

    /** POST /api/admin/agents/personas/{id}/portrait — make a portrait to look at. Paid, one picture. */
    public function portrait(string $id)
    {
        $p = Persona::findOrFail($id);
        if (! Agents::settings()['enabled']) return response()->json(['error' => 'Switch the agents on first.'], 422);
        try {
            Personas::portrait($p);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e instanceof OutOfBudget ? $e->getMessage() : 'The portrait couldn\'t be made: ' . $e->getMessage()], 422);
        }

        return ['persona' => self::personaShape($p->fresh())] + self::state();
    }

    /**
     * POST /api/admin/agents/personas/{id}/upload { image, invented } — the owner's own model picture
     * or character sheet. Free. Only with the tick that it is AI-made and nobody real; it still waits
     * for "yes, that is her" before anything uses it.
     */
    public function uploadPortrait(Request $request, string $id)
    {
        $p = Persona::findOrFail($id);
        // An invented model needs the "nobody real" tick; a real presenter's own sheet needs their say-so instead.
        $request->validate(['image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240']]
            + ($p->real ? ['consent' => ['accepted']] : ['invented' => ['accepted']]), [
            'invented.accepted' => 'Tick the box to confirm this is an AI-made model and not a photo of a real person.',
            'consent.accepted'  => 'Tick the box to confirm they have agreed to this.',
        ]);

        Personas::upload($p, $request->file('image'));
        \Illuminate\Support\Facades\Log::info('[agents] a model picture was uploaded', ['persona' => (string) $p->id, 'by' => Auth::guard('web')->user()?->email]);

        return ['persona' => self::personaShape($p->fresh())] + self::state();
    }

    /**
     * POST /api/admin/agents/personas/{id}/photos { photos[], consent } — a REAL person's own photos,
     * only with the tick that they agreed (who ticked it is kept). Free: nothing is made here — the
     * sheet is the next press (`portrait`), so neither request runs long.
     */
    public function personaPhotos(Request $request, string $id)
    {
        $p = Persona::findOrFail($id);
        $request->validate([
            'photos'   => ['required', 'array', 'min:' . Personas::MIN_PHOTOS, 'max:' . Personas::MAX_PHOTOS],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'consent'  => ['accepted'],
        ], ['consent.accepted' => 'Tick the box to confirm they have agreed to appear as the shop\'s presenter in AI-made pictures and videos.',
            'photos.min' => 'Add at least ' . Personas::MIN_PHOTOS . ' clear photos of them.']);
        try {
            Personas::photos($p, (array) $request->file('photos'), Auth::guard('web')->user()?->email);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        \Illuminate\Support\Facades\Log::info('[agents] a real presenter was added with their permission', ['persona' => (string) $p->id, 'by' => Auth::guard('web')->user()?->email]);

        return ['persona' => self::personaShape($p->fresh())] + self::state();
    }

    /** POST /api/admin/agents/personas/{id}/approve — "yes, that is her". */
    public function approvePortrait(string $id)
    {
        $p = Persona::findOrFail($id);
        try {
            Personas::approve($p);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['persona' => self::personaShape($p->fresh())] + self::state();
    }

    private function personaFields(Request $request, bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';

        $d = $request->validate([
            'name'   => [$need, 'string', 'min:2', 'max:40'],
            'gender' => [$need, Rule::in(['woman', 'man'])],
            // For a real person the "look" is only notes on which hair and glasses to keep — optional.
            'look'   => $request->boolean('real') || Persona::where('id', $request->route('id'))->value('real') ? ['sometimes', 'nullable', 'string', 'max:600'] : [$need, 'string', 'min:20', 'max:600'],
            'voice'  => ['sometimes', 'nullable', 'string', 'max:300'],
        ], ['look.min' => 'Describe how they look in a sentence or two — age, hair, build, style.']);
        if (array_key_exists('look', $d)) $d['look'] = (string) $d['look'];
        elseif ($creating) $d['look'] = '';

        return $d;
    }

    private static function personaShape(Persona $p): array
    {
        return ['id' => (string) $p->id, 'name' => $p->name, 'gender' => $p->gender, 'look' => $p->look, 'voice' => $p->voice,
            'portrait_url' => $p->portrait_url, 'preview_url' => $p->preview_url, 'status' => $p->status,
            'real' => (bool) $p->real, 'photos' => count((array) $p->photos), 'consent_at' => $p->consent_at?->toIso8601String()];
    }

    /** GET /api/admin/agents/connections?fresh=1 — ask Meta again what the token can reach. */
    public function connections(Request $request)
    {
        return ['connections' => Publisher::connections($request->boolean('fresh'))];
    }

    private static function state(): array
    {
        $s = Agents::settings();
        $last = Agents::lastDaily();

        return [
            'settings' => $s,
            'limits' => Agents::LIMITS,
            'all_platforms' => Agents::PLATFORMS,
            'connections' => Publisher::connections(),
            'tiktok' => \App\Services\Agents\TikTok::connection(),
            'youtube' => \App\Services\Agents\YouTube::connection() + ['privacy' => \App\Services\Agents\YouTube::PRIVACY],
            // What the reels are following today (read from the cache; never searched for on a page load).
            'trends' => \App\Services\Agents\Trends::cached(),
            'personas' => Persona::where('status', '!=', 'retired')->orderBy('created_at')->get()->map(fn ($p) => self::personaShape($p))->all(),
            'max_personas' => Personas::MAX, 'persona_photos' => [Personas::MIN_PHOTOS, Personas::MAX_PHOTOS],
            'reel_estimate' => Video::estimate(),
            'story_estimate' => \App\Services\Agents\Stories::estimate(),
            'story_music' => collect(\App\Services\Agents\Stories::MUSIC)->map(fn ($m, $id) => ['id' => $id, 'name' => $m['name']])->values()->all(),
            'influencer_estimate' => Video::estimate('influencer'),
            // Who can make an influencer reel (the extra engines need FAL_KEY on this server).
            'reel_engines' => Video::engines(),
            // When she talks first her line has the whole reel: the most words per engine.
            'talk_first_rooms' => collect(Video::ENGINES)->except('google')->map(fn ($e, $id) => Video::talkFirstRoom($id))->all(),
            // How many words each spoken line may have, and the pace they're measured at (the page counts as staff type).
            'speech' => ['line_room' => \App\Services\Agents\Writer::lineRoom(), 'talk_room' => \App\Services\Agents\Writer::talkRoom(), 'wps' => \App\Services\Agents\Speech::WORDS_PER_SECOND],
            'ai_ready' => (new GeminiService())->isConfigured(),
            'spent' => round(Agents::spent(), 4),
            'left' => round(Agents::left(), 4),
            // Null = the scheduler has never called: the daily run isn't happening by itself.
            'last_daily' => $last ? Carbon::parse($last)->toIso8601String() : null,
            'daily_overdue' => $s['enabled'] && (! $last || Carbon::parse($last)->lt(now()->subHours(36))),
            'drafts_this_month' => DB::table('content_items')->where('created_at', '>=', now()->startOfMonth())->whereNotIn('status', ['planned', 'failed'])->count(),
        ];
    }

    private static function shape(ContentItem $i): array
    {
        return [
            'id' => (string) $i->id, 'status' => $i->status, 'subject_type' => $i->subject_type, 'title' => $i->title,
            'angle' => $i->angle, 'why' => $i->why, 'caption' => $i->caption, 'hashtags' => (array) $i->hashtags,
            'variants' => collect((array) $i->variants)->except('_raw')->all(), 'link' => $i->link,
            'image_url' => $i->image_url, 'image_ai' => (bool) $i->image_ai, 'source_image_url' => $i->source_image_url,
            'price' => $i->facts['price'] ?? null,
            'posts' => Publisher::posts((string) $i->id),
            'persona' => $i->persona_id ? Persona::where('id', $i->persona_id)->value('name') : null,
            'video_url' => $i->video_url, 'video_status' => $i->video_status, 'video_error' => $i->video_error,
            'story_url' => $i->story_url, 'story_status' => $i->story_status, 'story_error' => $i->story_error, 'story_music' => $i->story_music,
            'issues' => (array) $i->issues, 'cost' => round((float) $i->cost, 4), 'error' => $i->error, 'reject_reason' => $i->reject_reason,
            'created_at' => $i->created_at?->toIso8601String(), 'reviewed_at' => $i->reviewed_at?->toIso8601String(), 'posted_at' => $i->posted_at?->toIso8601String(),
            'scheduled_for' => $i->scheduled_for?->toIso8601String(), 'reel_script' => $i->reel_script, 'reel_talk' => $i->reel_talk,
            'influencer_estimate' => \App\Services\Agents\Video::estimate('influencer', $i),
            'engine_estimates' => collect(Video::ENGINES)->map(fn ($e, $id) => Video::estimate('influencer', $i, $id))->all(),
            'engine_estimates_talk' => collect(Video::ENGINES)->except('google')->map(fn ($e, $id) => Video::estimate('influencer', $i, $id, 'talk_first'))->all(),
            'reel_plan' => $i->reel_plan ? array_intersect_key($i->reel_plan, array_flip(['concept', 'music', 'shots', 'seconds', 'stage', 'mode', 'engine', 'style', 'sound'])) : null,
        ];
    }
}
