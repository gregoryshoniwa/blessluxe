<?php

namespace App\Services\WarRoom;

use App\Models\AiUsageLog;
use App\Services\Agents\OutOfBudget;
use App\Services\AI\AiConfig;
use App\Services\AI\Fal;
use App\Services\AI\GeminiService;
use App\Services\Media;
use App\Services\Notifications;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The War Room (/admin/war-room): the owner's AI company. A roster of roles —
 * marketing, creative, PR, sales and care, operations, finance — each an AI
 * with a name, a brief, a model it really runs on and the shop's own figures
 * to read (Desk). The owner talks to the room or to one of them, asks for a
 * proposal, accepts or turns it down, hires and dismisses. Every morning they
 * sit without the owner and leave proposals (and, from the designers, a
 * picture) waiting.
 *
 * THE RULES THAT MAKE IT SAFE TO LEAVE RUNNING:
 *
 *  - THEY READ FREELY; THEY CHANGE NOTHING WITHOUT A YES. Each member is an agent
 *    with tools (Tools): it may search the web and read the shop's records, but a
 *    tool that would change the shop only writes a request in `war_room_actions`.
 *    The owner approves it and App\Services\RoomActions — outside this folder —
 *    carries it out. Nothing in THIS folder may post, message a customer, move
 *    money or write to the shop; a test greps it.
 *  - NO CUSTOMER'S NAME, PHONE, EMAIL OR ADDRESS is ever shown to a member.
 *  - NUMBERS COME FROM THE DESK, NEVER FROM THE MODEL. Each is told that a
 *    figure not in its facts is not known, and to ask the owner instead.
 *  - EVERY PAID CALL IS BUDGETED AND HAS AN OWNER. All spend goes to
 *    ai_usage_logs under surface `war_room` with the staff member in `meta`;
 *    that is their "salary". The month's cap is a hard stop.
 *  - A DISMISSED MEMBER COSTS NOTHING. No call is ever made for someone fired.
 *  - THEY ARE AI ROLES, NOT PEOPLE. Names and experience are invented and the
 *    page says so; nothing they write is published as a person's words.
 *  - OFF MEANS OFF. Ships off.
 */
class WarRoom
{
    public const KEY = 'war_room';
    public const SURFACE = 'war_room';
    public const TIMEZONE = 'Africa/Harare';
    public const DIR = 'ai/war-room';
    public const ROOM = 'room';

    public const DEFAULTS = [
        'enabled'     => false,
        'monthly_cap' => 2000,   // cents: $20
        'daily'       => true,   // the morning sitting, when the scheduler calls
        'pictures'    => true,   // the designers attach a picture to their morning proposal
        'focus'       => 'Get the first 100 sales.', // the owner's standing goal — every member is told it
    ];

    public const LIMITS = ['monthly_cap' => [0, 100000]];
    public const MAX_STAFF = 30;

    /** Held back before a call so the cap is never overshot by the call that crosses it. */
    public const RESERVE_TEXT = 0.03;
    public const RESERVE_IMAGE = 0.10;

    /**
     * The text models a member can run on (ids and prices read from Google's
     * pages on 11 Dec 2026 — the prices themselves live on GeminiService).
     * Dearer = better judgement; cheaper = fine for routine answers.
     */
    public const MODELS = [
        'gemini-3.5-flash-lite' => ['name' => 'Gemini 3.5 Flash-Lite', 'for' => 'Routine answers — the cheapest'],
        'gemini-3.8-flash'      => ['name' => 'Gemini 3.8 Flash',      'for' => 'Planning and writing'],
        'gemini-4-hydrogen'     => ['name' => 'Gemini 4 Hydrogen',     'for' => 'Strategy and judgement'],
        'gemini-4-neon'         => ['name' => 'Gemini 4 Neon',         'for' => 'Hard reasoning'],
        'gemini-4-carbon'       => ['name' => 'Gemini 4 Carbon',       'for' => 'The strongest — and the dearest; talks to suppliers'],
    ];

    /** Who can make a picture, and what one costs (Google's price page; fal's model page). */
    public const PICTURES = [
        'google'   => ['name' => 'Nano Banana 2 (Google)', 'cost' => 0.07],
        'seedream' => ['name' => 'Seedream 4.5 (fal.ai)', 'cost' => 0.04, 'endpoint' => 'fal-ai/bytedance/seedream/v4.5/text-to-image'],
    ];

    /** shape => [what it is for, Google's ratio, Seedream's size] */
    public const SHAPES = [
        'wide' => ['Website banner or page cover', '16:9', ['width' => 2560, 'height' => 1440]],
        'post' => ['A post for the feed', '4:5', ['width' => 1920, 'height' => 2400]],
        'tall' => ['A story or status', '9:16', ['width' => 1440, 'height' => 2560]],
    ];

    /** Rides on every picture, whatever was asked for. Mood pictures: the clothes are invented. */
    private const PICTURE_HOUSE = 'Photorealistic luxury fashion campaign photograph for BLESSLUXE, an African fashion house in Zimbabwe. '
        . 'Natural skin texture, real fabric, soft warm light; a cream, black and gold palette unless told otherwise. '
        . 'No text, lettering, numbers, prices, logos, watermarks, borders or collage — one single photograph with calm space where words could later be placed. '
        . 'Any person shown is an adult. Never show a child or a minor: for children\'s clothing show the garments on their own, beautifully styled. Never a real or recognisable person.';

    /** How long a web request waits on fal before handing over to the page's polling. */
    public const PICTURE_WAIT = 22;
    public static ?int $pictureWait = null;

    // ─── Settings ──────────────────────────────────────────────────

    public static function settings(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($saved)) {
            $saved = self::DEFAULTS;
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($saved), 'updated_at' => now()]);
        }
        $s = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        foreach (['enabled', 'daily', 'pictures'] as $k) $s[$k] = (bool) $s[$k];
        $s['monthly_cap'] = max(self::LIMITS['monthly_cap'][0], min(self::LIMITS['monthly_cap'][1], (int) $s['monthly_cap']));
        $s['focus'] = Str::limit(trim(strip_tags((string) $s['focus'])), 600, '');

        return $s;
    }

    public static function setConfig(array $patch): array
    {
        $next = array_merge(self::settings(), array_intersect_key($patch, self::DEFAULTS));
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($next), 'updated_at' => now()]);

        return self::settings();
    }

    /** The market brief: the owner's own text once they have saved one, the researched default until then. */
    public static function brief(): string
    {
        $saved = trim((string) DB::table('settings')->where('key', self::KEY . '.brief')->value('value'));

        return $saved !== '' ? $saved : Playbook::DEFAULT;
    }

    public static function setBrief(?string $text): void
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY . '.brief'], ['value' => Str::limit(trim(strip_tags((string) $text)), 12000, ''), 'updated_at' => now()]);
    }

    // ─── Money ─────────────────────────────────────────────────────

    public static function spent(): float
    {
        return (float) DB::table('ai_usage_logs')->where('surface', self::SURFACE)->where('created_at', '>=', now()->startOfMonth())->sum('cost');
    }

    public static function left(): float
    {
        return max(0.0, self::settings()['monthly_cap'] / 100 - self::spent());
    }

    public static function requireBudget(float $reserve): void
    {
        if (self::left() < $reserve) throw new OutOfBudget('The War Room has reached this month\'s spending cap. Raise it in the room\'s settings to carry on.');
    }

    /**
     * What each member cost: this month and last, from the ledger every AI call
     * writes to. @return array<string, array{month: float, last: float, calls: int}>
     */
    public static function salaries(): array
    {
        $month = now()->startOfMonth();
        $out = [];
        // meta is JSON; summed here rather than in SQL so MySQL and the tests' SQLite agree.
        foreach (DB::table('ai_usage_logs')->where('surface', self::SURFACE)->where('created_at', '>=', $month->copy()->subMonth())->get(['cost', 'meta', 'created_at']) as $r) {
            $who = json_decode((string) $r->meta, true)['staff'] ?? '-';
            $out[$who] ??= ['month' => 0.0, 'last' => 0.0, 'calls' => 0];
            if ($r->created_at >= $month->toDateTimeString()) { $out[$who]['month'] += (float) $r->cost; $out[$who]['calls']++; }
            else $out[$who]['last'] += (float) $r->cost;
        }

        return $out;
    }

    /**
     * One member's file, for the card the owner opens: what they have done and what
     * they have cost, month by month. Read-only, and only ever about an AI role.
     */
    public static function record(string $id): ?array
    {
        $m = DB::table('war_room_staff')->where('id', $id)->first();
        if (! $m) return null;

        // Six months of pay, oldest first. meta is JSON, so it is summed here (MySQL and SQLite agree).
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $d = now()->startOfMonth()->subMonths($i);
            $months[$d->format('Y-m')] = ['month' => $d->format('M'), 'cost' => 0.0, 'calls' => 0];
        }
        $kinds = [];
        foreach (DB::table('ai_usage_logs')->where('surface', self::SURFACE)->where('created_at', '>=', now()->startOfMonth()->subMonths(5))->get(['cost', 'meta', 'kind', 'model', 'created_at']) as $r) {
            if ((json_decode((string) $r->meta, true)['staff'] ?? null) !== $id) continue;
            $k = substr((string) $r->created_at, 0, 7);
            if (! isset($months[$k])) continue;
            $months[$k]['cost'] += (float) $r->cost;
            $months[$k]['calls']++;
            if ($k === now()->format('Y-m')) {
                $what = $r->kind === 'image' ? 'Pictures' : (self::MODELS[$r->model]['name'] ?? (string) $r->model);
                $kinds[$what] = ($kinds[$what] ?? 0) + (float) $r->cost;
            }
        }

        $mine = fn () => DB::table('war_room_messages')->where('staff_id', $id);
        $by = $mine()->where('kind', 'proposal')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $decided = (int) ($by['accepted'] ?? 0) + (int) ($by['done'] ?? 0) + (int) ($by['declined'] ?? 0);

        return [
            'id' => $id,
            'pay' => array_values(array_map(fn ($x) => ['month' => $x['month'], 'cost' => round($x['cost'], 4), 'calls' => $x['calls']], $months)),
            'pay_by' => array_map(fn ($v) => round($v, 4), $kinds),
            'proposals' => [
                'total' => array_sum($by), 'new' => (int) ($by['new'] ?? 0), 'accepted' => (int) ($by['accepted'] ?? 0), 'done' => (int) ($by['done'] ?? 0), 'declined' => (int) ($by['declined'] ?? 0),
                // Of the ones the owner decided, how many were taken up. Null until one has been decided.
                'taken_up' => $decided ? (int) round(100 * (((int) ($by['accepted'] ?? 0)) + ((int) ($by['done'] ?? 0))) / $decided) : null,
            ],
            'answers' => $mine()->where('kind', 'chat')->count(),
            'briefings' => $mine()->where('kind', 'briefing')->count(),
            'pictures' => $mine()->whereNotNull('image_url')->count(),
            'sittings' => $mine()->whereIn('kind', ['proposal', 'pass'])->whereNotNull('for_date')->count(),
            'last_active' => self::iso($mine()->max('created_at')),
            'recent' => $mine()->where('kind', 'proposal')->orderByDesc('id')->limit(5)->get()->map(fn ($r) => [
                'id' => $r->id, 'title' => (string) (json_decode((string) $r->proposal, true)['title'] ?? 'Proposal'), 'status' => $r->status, 'at' => self::iso($r->created_at), 'image_url' => $r->image_url,
            ])->all(),
            'last_said' => ($l = $mine()->where('kind', 'chat')->orderByDesc('id')->first()) ? ['body' => Str::limit((string) $l->body, 280), 'at' => self::iso($l->created_at)] : null,
        ];
    }

    // ─── The staff ─────────────────────────────────────────────────

    /** The built-in company, written down once. Someone dismissed stays dismissed. */
    public static function seed(): void
    {
        $have = DB::table('war_room_staff')->whereNotNull('key')->pluck('key')->flip();
        foreach (Roster::STAFF as $key => $r) {
            if (isset($have[$key])) continue;
            DB::table('war_room_staff')->insert([
                'id' => (string) Str::ulid(), 'key' => $key, 'name' => $r['name'], 'title' => $r['title'], 'department' => $r['department'],
                'profile' => $r['profile'], 'brief' => $r['brief'], 'model' => $r['model'], 'picture_engine' => $r['picture_engine'] ?? null,
                'desks' => json_encode($r['desks']), 'search' => ! empty($r['search']), 'status' => 'active', 'hired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public static function member(string $id): ?object
    {
        $m = DB::table('war_room_staff')->where('id', $id)->first();
        if ($m) $m->desks = json_decode((string) $m->desks, true) ?: [];

        return $m;
    }

    /** Someone who may be asked to work: on the roster and not dismissed. */
    private static function working(string $id): object
    {
        $m = self::member($id);
        if (! $m) throw new \RuntimeException('That person is not on the roster.');
        if ($m->status !== 'active') throw new \RuntimeException($m->name . ' no longer works here. Hire them back to ask them.');

        return $m;
    }

    /** @return list<array> the roster as the page shows it, salaries included */
    public static function staff(): array
    {
        self::seed();
        $pay = self::salaries();
        $order = array_flip(array_keys(Roster::DEPARTMENTS));

        return DB::table('war_room_staff')->orderBy('created_at')->orderBy('id')->get()->map(function ($m) use ($pay) {
            [$in, $out] = GeminiService::modelPrice($m->model);
            $p = $pay[$m->id] ?? ['month' => 0.0, 'last' => 0.0, 'calls' => 0];

            return [
                'id' => $m->id, 'key' => $m->key, 'name' => $m->name, 'title' => $m->title, 'department' => $m->department,
                'department_name' => Roster::DEPARTMENTS[$m->department] ?? Str::headline($m->department),
                'profile' => $m->profile, 'brief' => $m->brief, 'model' => $m->model, 'model_name' => self::MODELS[$m->model]['name'] ?? $m->model,
                'price_in' => $in, 'price_out' => $out,
                'picture_engine' => $m->picture_engine, 'picture_name' => self::PICTURES[$m->picture_engine]['name'] ?? null, 'picture_cost' => self::PICTURES[$m->picture_engine]['cost'] ?? null,
                'desks' => json_decode((string) $m->desks, true) ?: [], 'search' => (bool) $m->search,
                'status' => $m->status, 'hired_at' => self::iso($m->hired_at), 'fired_at' => self::iso($m->fired_at),
                'salary' => round($p['month'], 4), 'salary_last' => round($p['last'], 4), 'calls' => $p['calls'],
                'tools' => Tools::listFor($m), 'lessons' => array_reverse(Tools::notes($m)['lessons']),
            ];
        })->sortBy(fn ($m) => $order[$m['department']] ?? 99)->values()->all();
    }

    /** Clean what the owner typed for a new hire or a change. Unknown models, desks and engines are dropped. */
    public static function clean(array $in, bool $new): array
    {
        $out = [];
        foreach (['name' => 80, 'title' => 120] as $k => $max) {
            if (array_key_exists($k, $in)) $out[$k] = Str::limit(trim(strip_tags((string) $in[$k])), $max, '');
        }
        foreach (['profile' => 800, 'brief' => 2000] as $k => $max) {
            if (array_key_exists($k, $in)) $out[$k] = Str::limit(trim(strip_tags((string) $in[$k])), $max, '');
        }
        if (array_key_exists('department', $in)) $out['department'] = isset(Roster::DEPARTMENTS[$in['department']]) ? $in['department'] : 'marketing';
        if (array_key_exists('model', $in)) $out['model'] = isset(self::MODELS[$in['model']]) ? $in['model'] : AiConfig::DEFAULT_MODEL;
        if (array_key_exists('picture_engine', $in)) $out['picture_engine'] = isset(self::PICTURES[$in['picture_engine']]) ? $in['picture_engine'] : null;
        if (array_key_exists('desks', $in)) $out['desks'] = json_encode(array_values(array_intersect(array_keys(Desk::DESKS), (array) $in['desks'])));
        if (array_key_exists('search', $in)) $out['search'] = (bool) $in['search'];
        if ($new) $out += ['department' => 'marketing', 'model' => AiConfig::DEFAULT_MODEL, 'desks' => json_encode(['sales', 'catalogue']), 'search' => false, 'profile' => '', 'brief' => ''];

        return $out;
    }

    public static function hire(array $in): string
    {
        if (DB::table('war_room_staff')->count() >= self::MAX_STAFF) throw new \RuntimeException('The roster is full (' . self::MAX_STAFF . '). Change someone\'s role instead.');
        $row = self::clean($in, true);
        if (($row['name'] ?? '') === '' || ($row['title'] ?? '') === '') throw new \RuntimeException('A new member needs a name and a job title.');
        $id = (string) Str::ulid();
        DB::table('war_room_staff')->insert($row + ['id' => $id, 'status' => 'active', 'hired_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public static function setStatus(string $id, bool $active): void
    {
        DB::table('war_room_staff')->where('id', $id)->update($active
            ? ['status' => 'active', 'hired_at' => now(), 'fired_at' => null, 'updated_at' => now()]
            : ['status' => 'fired', 'fired_at' => now(), 'updated_at' => now()]);
    }

    // ─── Talking ───────────────────────────────────────────────────

    /** Who a member is and the rules they keep, as the model's instructions. */
    public static function persona(object $m): string
    {
        $focus = self::settings()['focus'];

        return "You are {$m->name}, {$m->title} at BLESSLUXE — an online fashion shop in Zimbabwe (women's, men's and children's wear, imported mainly from Turkey; single pieces and \"series\", which are group buys where each buyer holds one size for free, pays only once every size is held and the owner has confirmed the run with the supplier, and the run is imported once every size is paid). "
            . "You are one of the owner's AI staff in the War Room, a private room only the owner sees. Experience you work at: {$m->profile}\n"
            . "How you work: {$m->brief}\n"
            . ($focus !== '' ? "The owner's standing goal: {$focus}\n" : '')
            . Goals::forPrompt($m->id ?? null)
            . "\nRULES YOU NEVER BREAK:\n"
            . "- Every figure you state must be in the FACTS you are given. If a number is not there, say it is not on record and ask the owner for it — never estimate it as if it were known. A benchmark from another country is called that.\n"
            . "- You have TOOLS. Reading is yours to do freely: search the web, read any desk, look up the shop's records — do it instead of guessing or asking the owner for something you can read. When your advice depends on what works today (an ad, a UGC video script, a hook, a WhatsApp campaign), search for current best practice FIRST and build on what you found, saying where it came from.\n"
            . "- A tool that CHANGES the shop does not change it: it puts a request in front of the owner, who approves or turns it down. After calling one, say it is WAITING FOR APPROVAL — never that it is done. Use one when the owner asks for the thing, or when the facts clearly call for it; do not pile up requests.\n"
            . "- What nobody in this room can do, even with approval: move money (refunds, payouts, credit, Bees), message a customer, post in public, change a price, or change the software. For those, say which admin screen or which person does it. A bug is described exactly — what happened, where, what the records show — for a developer.\n"
            . "- If a task needs a tool you do not have, call request_tool once and carry on with what you can do.\n"
            . "- When the owner corrects you or tells you what they prefer, or you find a practice worth keeping, call save_lesson so you remember it next time.\n"
            . "- Never propose fake urgency or countdowns, invented testimonials or reviews, bought followers, unlabelled AI pictures, AI pictures of children, or anything posted without the owner's approval.\n"
            . "- A series that does not fill comes back as BLESSLUXE credit or a voucher — never say money back, cash or to the card. Loyalty points are called Bees. Delivery is within Zimbabwe only.\n"
            . "- Write like a capable colleague talking to the owner: plain words, short, specific to THIS shop today. No flattery, no \"great question\", no generic marketing lecture. Plain text only: no markdown — no asterisks, no backticks, no headings. Use short lines starting with a dash only when listing steps.\n"
            . "- Words you write for the public (a script, a caption, a banner, a template) keep the shop's rules: no price or saving that is not in your facts (never \"factory cost\", \"half price\"), nothing called free, and an AI presenter never speaks as a customer (\"I bought\", \"I found\", \"I love mine\") — a real creator may, in her own words.\n"
            . "- You are an AI playing this role. If asked, say so. Do not claim a real career, real clients or real past results.";
    }

    /** The last messages of a thread, oldest first, as a transcript the model can follow. */
    private static function transcript(string $thread, int $limit = 16): string
    {
        $rows = DB::table('war_room_messages')->where('thread', $thread)->whereIn('kind', ['chat', 'proposal', 'briefing'])->orderByDesc('id')->limit($limit)->get()->reverse();
        $names = DB::table('war_room_staff')->pluck('name', 'id');
        $lines = [];
        foreach ($rows as $r) {
            $who = $r->author === 'owner' ? 'THE OWNER' : ($names[$r->staff_id] ?? 'A colleague');
            $p = $r->proposal ? json_decode($r->proposal, true) : null;
            $said = $p ? '[proposal] ' . ($p['title'] ?? '') . ' — ' . ($p['summary'] ?? '') : (string) $r->body;
            $lines[] = $who . ': ' . Str::limit(trim($said), 900);
        }

        return $lines ? implode("\n", $lines) : '(nothing said yet)';
    }

    /**
     * One budgeted call for a member, on their own model. A model Google refuses
     * (retired, or not open to this key) is tried once more on the shop's default
     * model rather than leaving the member mute — and the log says so.
     *
     * @return array{0: string, 1: float} the text and what it cost
     */
    public static function ask(object $m, string $system, string $user, array $opts = []): array
    {
        if (! self::settings()['enabled']) throw new \RuntimeException('The War Room is switched off.');
        self::requireBudget(self::RESERVE_TEXT);
        $g = app(GeminiService::class);
        if (! $g->isConfigured()) throw new \RuntimeException('The Google AI key is not set.');
        GeminiService::$usageContext = ['surface' => self::SURFACE, 'meta' => ['staff' => $m->id]];
        $cost = 0.0;
        try {
            GeminiService::$lastUsage = null;
            try {
                $text = $g->generateText($system, $user, $opts + ['model' => $m->model, 'temperature' => 0.7, 'max_output_tokens' => 3000]);
            } catch (\RuntimeException $e) {
                if ($m->model === AiConfig::model() || ! preg_match('/\b(400|404)\b|not found|no longer available|not supported/i', $e->getMessage())) throw $e;
                Log::warning('[war room] a member\'s model was refused; answered on the default model', ['staff' => $m->id, 'model' => $m->model, 'error' => $e->getMessage()]);
                $text = $g->generateText($system, $user, $opts + ['model' => AiConfig::model(), 'temperature' => 0.7, 'max_output_tokens' => 3000]);
            }
            $cost = (float) (GeminiService::$lastUsage['cost'] ?? 0);
        } finally {
            GeminiService::$usageContext = [];
        }

        return [$text, $cost];
    }

    private static function json(string $raw): array
    {
        $json = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true);

        return is_array($json) ? $json : [];
    }

    private static function write(array $row): object
    {
        $id = (string) Str::ulid();
        DB::table('war_room_messages')->insert($row + ['id' => $id, 'kind' => 'chat', 'cost' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('war_room_messages')->where('id', $id)->first();
    }

    /** A thread is the meeting, or a private word with one member. */
    public static function threadOf(?string $staffId): string
    {
        return $staffId ? 'staff:' . $staffId : self::ROOM;
    }

    /**
     * The owner speaks. Stored at once; the answer is NOT made here — the page
     * asks each member named in `to_answer` in its own request, so no request
     * waits on more than one model call.
     *
     * @return array{message: array, to_answer: list<string>}
     */
    public static function say(string $thread, string $body, ?int $adminId): array
    {
        if (! self::settings()['enabled']) throw new \RuntimeException('The War Room is switched off.');
        $body = Str::limit(trim($body), 4000, '');
        if ($body === '') throw new \RuntimeException('Say something first.');
        $msg = self::write(['thread' => $thread, 'author' => 'owner', 'admin_id' => $adminId, 'body' => $body]);

        return ['message' => self::present($msg), 'to_answer' => self::route($thread, $body)];
    }

    /**
     * Who should answer. In a private thread: that member. In the meeting: anyone
     * the owner named; everyone when they said so; otherwise the Chief of Staff
     * picks up to three (one small call) — and with no chief, the first three.
     *
     * @return list<string> staff ids
     */
    public static function route(string $thread, string $body): array
    {
        self::seed();
        $active = DB::table('war_room_staff')->where('status', 'active')->orderBy('created_at')->orderBy('id')->get();
        if (str_starts_with($thread, 'staff:')) {
            $id = substr($thread, 6);

            return $active->contains('id', $id) ? [$id] : [];
        }
        if ($active->isEmpty()) return [];

        $lower = Str::lower($body);
        if (preg_match('/\b(everyone|everybody|all of you|whole team|each of you)\b/', $lower)) return $active->pluck('id')->take(8)->all();
        $named = $active->filter(function ($m) use ($lower) {
            $first = Str::lower(Str::before($m->name, ' '));

            return (bool) preg_match('/\b' . preg_quote($first, '/') . '\b/', $lower) || str_contains($lower, Str::lower($m->title));
        });
        if ($named->isNotEmpty()) return $named->pluck('id')->take(6)->values()->all();

        $chief = $active->firstWhere('key', 'chief');
        if ($chief) {
            try {
                $list = $active->map(fn ($m) => "{$m->id} = {$m->name}, {$m->title}")->implode("\n");
                $chief->model = AiConfig::model(); // choosing who speaks is a small job: the cheap model does it
                [$raw] = self::ask($chief, 'You chair a meeting. Choose who should answer the owner: the one to three people whose job the message is really about. Answer as JSON: {"who": ["id", ...]} using only ids from the list.', "THE TEAM\n{$list}\n\nTHE OWNER SAID\n{$body}", ['json_mode' => true, 'temperature' => 0.1, 'max_output_tokens' => 300]);
                $picked = array_values(array_intersect((array) (self::json($raw)['who'] ?? []), $active->pluck('id')->all()));
                if ($picked) return array_slice($picked, 0, 3);
            } catch (OutOfBudget $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::info('[war room] the chair could not choose who answers', ['error' => $e->getMessage()]);
            }

            return [$chief->id];
        }

        return $active->pluck('id')->take(3)->all();
    }

    /** How many times a member may go back to their tools in one answer. */
    public const MAX_STEPS = 5;

    /** How long one model call inside a chat request may take (s). The host cuts a request off at about 30 s. */
    public const STEP_WAIT = 24;

    /** What a member has written in their notebook, as they are reminded of it before every answer. */
    private static function notebook(object $m): string
    {
        $lessons = Tools::notes($m)['lessons'];

        return $lessons ? "\n\nYOUR NOTEBOOK (what you have learned working here — keep to it)\n" . implode("\n", array_map(fn ($l) => '- ' . ($l['t'] ?? ''), $lessons)) : '';
    }

    /**
     * One member answers the thread as it stands — as an agent: it may go to its tools
     * (search, read, look up, ask for a change) up to MAX_STEPS times before it speaks.
     *
     * NO REQUEST HOLDS MORE THAN ONE STEP. A step is one model call and the tools it asked
     * for (a web search is itself a model call of ten seconds or more). Measured against the
     * real Google, search → look-up → a written script was 45 seconds end to end — past what
     * one request should take here. So when a step used tools this answers
     * `['pending' => token, 'doing' => [...]]`, the turn is kept in the cache, and the page
     * asks again with the token; it shows what the member is doing meanwhile.
     * Anything it asked to CHANGE is waiting in `war_room_actions`; one bell tells the owner.
     *
     * @return array a message as the page shows it, or {pending, doing}
     */
    public static function answer(string $staffId, string $thread, ?string $resume = null): array
    {
        if (! $resume) return self::step($staffId, $thread, null);
        // A step asked for again (the host cut the first request off, and the page retried) gives back what it
        // gave the first time — its tools are never run twice, so nothing is put to the owner twice.
        $key = 'war-room-done:' . $resume . ':' . $staffId . ':' . $thread;
        if (is_array($done = Cache::get($key))) return $done;
        $lock = Cache::lock('war-room-step:' . $resume, 90);
        if (! $lock->get()) throw new \RuntimeException('Still working on that — wait a moment and look again.');
        try {
            $r = self::step($staffId, $thread, $resume);
            Cache::put($key, $r, now()->addMinutes(10));

            return $r;
        } finally {
            $lock->release();
        }
    }

    private static function step(string $staffId, string $thread, ?string $resume): array
    {
        $m = self::working($staffId);
        if (! self::settings()['enabled']) throw new \RuntimeException('The War Room is switched off.');
        $g = app(GeminiService::class);
        if (! $g->isConfigured()) throw new \RuntimeException('The Google AI key is not set.');

        // Read, not pulled: a step the host cut off can be asked again with the same token.
        $turn = $resume ? Cache::get('war-room-turn:' . $resume) : null;
        if ($resume && (! is_array($turn) || $turn['staff'] !== $m->id || $turn['thread'] !== $thread)) throw new \RuntimeException($m->name . ' lost their place. Ask again.');
        if (! $turn) {
            $user = "FACTS (the shop's own records, read just now — your first source of numbers; your tools read more)\n" . Desk::facts($m->desks)
                . "\n\nTHE CONVERSATION SO FAR (" . ($thread === self::ROOM ? 'the meeting room — colleagues may have answered already; add what is yours to add, do not repeat them' : 'a private word between you and the owner') . ")\n" . self::transcript($thread)
                . "\n\nAnswer the owner now, as {$m->name}. Use your tools first if the answer needs them. At most 180 words unless they asked for something long (a script, a plan, a prompt — then write it in full).";
            $turn = ['staff' => $m->id, 'thread' => $thread, 'step' => 0, 'model' => $m->model, 'cost' => 0.0, 'used' => [], 'raised' => [],
                'messages' => [['role' => 'system', 'content' => self::persona($m) . self::notebook($m)], ['role' => 'user', 'content' => $user]]];
        }

        // The tools the model asked for last time are run in a request of their OWN — a web search is a paid call
        // of 10–20 s, and with the model's own call in the same request it ran past the host's limit (a 504, Dec 2026).
        if (! empty($turn['todo'])) {
            $results = [];
            $searches = 0;
            foreach ($turn['todo'] as $n => $call) {
                // Four tools a step, and one web search among them: each search is a slow paid call of its own.
                $tooMany = $n >= 4 || ($call['name'] === 'web_search' && ++$searches > 1);
                if (! $tooMany) $turn['used'][] = $call['name'];
                Tools::$spent = 0.0;
                GeminiService::$usageContext = ['surface' => self::SURFACE, 'meta' => ['staff' => $m->id]];
                try {
                    $results[] = ['id' => $call['id'], 'name' => $call['name'], 'result' => $tooMany ? ['error' => 'One at a time — call it again in your next step if still needed.'] : Tools::run($m, $call['name'], (array) $call['arguments'], $turn['raised'])];
                } finally {
                    GeminiService::$usageContext = [];
                }
                $turn['cost'] += Tools::$spent;
            }
            $turn['messages'][] = ['role' => 'tool', 'tool_results' => $results];
            $turn['todo'] = [];
            $turn['step']++;
            $token = (string) Str::ulid();
            Cache::put('war-room-turn:' . $token, $turn, now()->addMinutes(10));

            return ['pending' => $token, 'doing' => ['Thinking it over']];
        }

        // A model Google refused for us lately is not asked again first: every step paid for two calls.
        if (Cache::get('war-room-refused:' . $turn['model'])) $turn['model'] = AiConfig::model();
        self::requireBudget(self::RESERVE_TEXT);
        // The last step gets no tools: it has to speak.
        $offer = $turn['step'] < self::MAX_STEPS ? Tools::defsFor($m) : [];
        Tools::$spent = 0.0;
        try {
            GeminiService::$usageContext = ['surface' => self::SURFACE, 'meta' => ['staff' => $m->id]];
            GeminiService::$lastUsage = null;
            try {
                $r = $g->chatWithTools($turn['messages'], $offer, ['model' => $turn['model'], 'timeout' => self::STEP_WAIT]);
            } catch (\Illuminate\Http\Client\ConnectionException) {
                throw new \RuntimeException($m->name . ' took too long to think this time. Ask again — a shorter question helps.');
            } catch (\RuntimeException $e) {
                if ($turn['step'] > 0 || $turn['model'] === AiConfig::model() || ! preg_match('/\b(400|404)\b|not found|no longer available|not supported/i', $e->getMessage())) throw $e;
                Log::warning('[war room] a member\'s model was refused; answered on the default model', ['staff' => $m->id, 'model' => $turn['model'], 'error' => $e->getMessage()]);
                Cache::put('war-room-refused:' . $turn['model'], true, now()->addHours(6));
                // The second call is the step's own: it may not take the whole wait again.
                $turn['model'] = AiConfig::model();
                try {
                    $r = $g->chatWithTools($turn['messages'], $offer, ['model' => $turn['model'], 'timeout' => 12]);
                } catch (\Illuminate\Http\Client\ConnectionException) {
                    throw new \RuntimeException($m->name . ' took too long to think this time. Ask again.');
                }
            }
            $turn['cost'] += (float) (GeminiService::$lastUsage['cost'] ?? 0);

            if ($r['tool_calls'] && $offer) {
                // The model's turn goes back exactly as it came (Google signs its tool calls). Its tools run next request.
                $turn['messages'][] = ['role' => 'assistant', 'raw_parts' => $r['raw_parts']];
                $turn['todo'] = array_values($r['tool_calls']);
                $doing = collect($turn['todo'])->take(4)->map(fn ($c) => Tools::TOOLS[$c['name']]['label'] ?? Str::headline($c['name']))->unique()->values()->all();
                $token = (string) Str::ulid();
                Cache::put('war-room-turn:' . $token, $turn, now()->addMinutes(10));

                return ['pending' => $token, 'doing' => $doing];
            }
        } finally {
            GeminiService::$usageContext = [];
        }

        $text = trim($r['content']);
        $raised = $turn['raised'];
        if ($text === '' && $raised) $text = 'I have put ' . count($raised) . ' ' . Str::plural('thing', count($raised)) . ' in front of you for approval.';
        if ($text === '') throw new \RuntimeException($m->name . ' had nothing to say. Ask again.');

        $used = array_values(array_unique($turn['used']));
        $msg = self::write(['thread' => $thread, 'author' => 'staff', 'staff_id' => $m->id, 'body' => $text, 'cost' => $turn['cost'], 'meta' => $used || $raised ? json_encode(['tools' => $used, 'actions' => $raised]) : null]);
        if ($raised) {
            DB::table('war_room_actions')->whereIn('id', $raised)->update(['message_id' => $msg->id]);
            self::ring($m, $raised);
        }

        return self::present($msg);
    }

    /** One bell for what a member has put to the owner in one go. */
    private static function ring(object $m, array $ids): void
    {
        $titles = DB::table('war_room_actions')->whereIn('id', $ids)->pluck('title');
        Notifications::forAllAdmins('war_room_action', $m->name . ' needs your approval' . ($titles->count() > 1 ? ' (' . $titles->count() . ')' : ''), Str::limit($titles->implode(' · '), 200), '/admin/war-room?tab=approvals');
    }

    // ─── Approvals ─────────────────────────────────────────────────

    public static function presentAction(object $a): array
    {
        $args = (array) json_decode((string) $a->args, true);

        return [
            'id' => $a->id, 'staff_id' => $a->staff_id, 'message_id' => $a->message_id, 'tool' => $a->tool, 'tool_label' => Tools::TOOLS[$a->tool]['label'] ?? Str::headline($a->tool),
            'title' => $a->title, 'summary' => $a->summary, 'reason' => $a->reason, 'image' => $args['_image'] ?? null,
            'status' => $a->status, 'result' => $a->result, 'decided_by' => $a->decided_by, 'at' => self::iso($a->created_at), 'decided_at' => self::iso($a->decided_at),
        ];
    }

    /** What is waiting for the owner (all of it), then what was decided, newest first, paged. */
    public static function actions(int $page = 1, int $per = 15): array
    {
        $done = DB::table('war_room_actions')->where('status', '!=', 'pending');

        return [
            'pending' => DB::table('war_room_actions')->where('status', 'pending')->orderByDesc('id')->limit(60)->get()->map(fn ($a) => self::presentAction($a))->all(),
            'decided' => (clone $done)->orderByDesc('decided_at')->orderByDesc('id')->offset(($page - 1) * $per)->limit($per)->get()->map(fn ($a) => self::presentAction($a))->all(),
            'total' => $done->count(), 'page' => $page, 'per' => $per,
        ];
    }

    /** The owner says no. The reason is what the member is told next time (it goes in their notebook). */
    public static function declineAction(string $id, ?string $note, ?string $by): array
    {
        $note = Str::limit(trim(strip_tags((string) $note)), 300, '');
        $n = DB::table('war_room_actions')->where('id', $id)->where('status', 'pending')->update(['status' => 'declined', 'result' => $note ?: null, 'decided_by' => $by, 'decided_at' => now(), 'updated_at' => now()]);
        $a = DB::table('war_room_actions')->where('id', $id)->first();
        if (! $a) throw new \RuntimeException('That request is not there.');
        if ($n && $note !== '' && ($m = DB::table('war_room_staff')->where('id', $a->staff_id)->first())) {
            $notes = Tools::notes($m);
            $notes['lessons'][] = ['t' => Str::limit('The owner turned down "' . $a->title . '": ' . $note, 300, ''), 'at' => self::today()];
            $notes['lessons'] = array_slice($notes['lessons'], -Tools::MAX_LESSONS);
            DB::table('war_room_staff')->where('id', $m->id)->update(['notes' => json_encode($notes), 'updated_at' => now()]);
        }

        return self::presentAction($a);
    }

    // ─── Proposals ─────────────────────────────────────────────────

    /**
     * A member writes a proposal: about what the owner asked for, or — when
     * `$topic` is null (the morning sitting) — about whatever in their facts most
     * deserves it, and nothing at all if nothing does.
     *
     * @return ?array the proposal as the page shows it; null when they had nothing to raise
     */
    public static function propose(string $staffId, ?string $topic, string $thread, ?string $forDate = null): ?array
    {
        $m = self::working($staffId);
        $cost = 0.0;
        $found = '';
        if ($m->search) {
            // Looking things up and answering as JSON can't be one call (Google's rule): research first, in words.
            [$found, $c] = self::ask($m, self::persona($m), "Look up on Google what you need for this, and report what you FOUND in under 250 words, naming where each thing came from. "
                . ($topic ? "The owner asked for a proposal on: {$topic}" : 'Subject: what fashion sellers and competitors are doing on social media this week that BLESSLUXE should know, and what is in fashion in Zimbabwe and southern Africa this month.'), ['search' => true, 'temperature' => 0.4]);
            $cost += $c;
        }

        $mine = DB::table('war_room_messages')->where('staff_id', $m->id)->where('kind', 'proposal')->orderByDesc('id')->limit(8)->get();
        $before = $mine->map(function ($r) {
            $p = json_decode((string) $r->proposal, true) ?: [];

            return '- "' . ($p['title'] ?? '') . '" — ' . ($r->status ?: 'new') . ($r->owner_note ? ' (the owner said: ' . $r->owner_note . ')' : '');
        })->implode("\n");

        $makes = (bool) $m->picture_engine;
        $shape = '{"nothing": false, "title": "seven words or fewer", "summary": "two sentences: what to do and what it should bring", "why": "the facts that make this worth doing now", '
            . '"steps": ["3 to 6 steps, each one thing a person does, naming the admin screen or the person"], "cost": "money and time it needs, or \"nothing but time\"", "measure": "the one number that will show it worked, and by when", "goal": "the goal it moves (G1, G2…), or none"'
            . ($makes ? ', "image_brief": "ONE photograph described in 50-80 words: who or what, what is worn, the place, the light, the mood, where the empty space is. No words in the picture, never a child.", "shape": "wide | post | tall"' : '') . '}';
        $user = "FACTS (the shop's own records, read just now — your only source of numbers)\n" . Desk::facts($m->desks)
            . ($found !== '' ? "\n\nWHAT YOU FOUND ONLINE JUST NOW\n{$found}" : '')
            . ($before !== '' ? "\n\nYOUR EARLIER PROPOSALS (do not repeat one; learn from what was turned down)\n{$before}" : '')
            . "\n\n" . ($topic
                ? "The owner asks you for a proposal on: {$topic}\nWrite it."
                : "It is the morning sitting and the owner is not here. From YOUR desk, is there ONE thing worth the owner's attention today that moves the company's goals — a goal you lead or one that is behind first? If there genuinely is not, answer {\"nothing\": true}. Otherwise write the proposal.")
            . "\nAnswer as JSON exactly in this shape: {$shape}";
        [$raw, $c] = self::ask($m, self::persona($m), $user, ['json_mode' => true]);
        $cost += $c;
        $p = self::json($raw);

        if (! empty($p['nothing']) || trim((string) ($p['title'] ?? '')) === '') {
            // Remembered, so the morning sitting doesn't ask the same person twice in a day.
            if ($forDate) self::write(['thread' => $thread, 'author' => 'staff', 'staff_id' => $m->id, 'kind' => 'pass', 'for_date' => $forDate, 'cost' => $cost]);
            if ($topic) throw new \RuntimeException($m->name . ' could not write that proposal. Ask again, or word it differently.');

            return null;
        }

        $proposal = [
            'title' => Str::limit(trim((string) $p['title']), 120, ''),
            'summary' => Str::limit(trim((string) ($p['summary'] ?? '')), 600, ''),
            'why' => Str::limit(trim((string) ($p['why'] ?? '')), 600, ''),
            'steps' => array_slice(array_values(array_filter(array_map(fn ($s) => Str::limit(trim((string) (is_array($s) ? implode(' ', $s) : $s)), 300, ''), (array) ($p['steps'] ?? [])))), 0, 8),
            'cost' => Str::limit(trim((string) ($p['cost'] ?? '')), 200, ''),
            'measure' => Str::limit(trim((string) ($p['measure'] ?? '')), 240, ''),
            'asked' => $topic ? Str::limit($topic, 300, '') : null,
            // Which of the owner's goals it serves — only a real, active one; anything else is "none".
            'goal' => Goals::idOf((string) ($p['goal'] ?? '')),
        ];
        if ($makes && trim((string) ($p['image_brief'] ?? '')) !== '') {
            $proposal['image_brief'] = Str::limit(trim((string) $p['image_brief']), 900, '');
            $proposal['shape'] = isset(self::SHAPES[$p['shape'] ?? '']) ? $p['shape'] : 'wide';
        }

        return self::present(self::write([
            'thread' => $thread, 'author' => 'staff', 'staff_id' => $m->id, 'kind' => 'proposal', 'status' => 'new',
            'proposal' => json_encode($proposal), 'for_date' => $forDate, 'cost' => $cost,
        ]));
    }

    /**
     * Make the picture a proposal describes, on its author's engine. Google's
     * comes back inside the call; Seedream's is queued — waited on for a while
     * here, then left `making` for `collectPicture` (the page asks).
     */
    public static function picture(string $messageId, ?string $brief = null): array
    {
        $row = DB::table('war_room_messages')->where('id', $messageId)->where('kind', 'proposal')->first();
        if (! $row) throw new \RuntimeException('That proposal is not there.');
        $m = self::working((string) $row->staff_id);
        if (! $m->picture_engine) throw new \RuntimeException($m->name . ' does not make pictures. Ask one of the designers.');
        if (! self::settings()['enabled']) throw new \RuntimeException('The War Room is switched off.');
        if ($row->image_status === 'making') return self::collectPicture($messageId);

        $p = json_decode((string) $row->proposal, true) ?: [];
        if ($brief !== null && trim($brief) !== '') $p['image_brief'] = Str::limit(trim(strip_tags($brief)), 900, '');
        if (trim((string) ($p['image_brief'] ?? '')) === '') throw new \RuntimeException('This proposal has no picture described. Write what the picture should show.');
        $shape = isset(self::SHAPES[$p['shape'] ?? '']) ? $p['shape'] : 'wide';
        [$what, $ratio, $size] = self::SHAPES[$shape];
        $prompt = self::PICTURE_HOUSE . "\nFraming: {$ratio}, for: {$what}.\n\nThe picture: " . $p['image_brief'];
        self::requireBudget(self::RESERVE_IMAGE);
        $old = $row->image_url;
        DB::table('war_room_messages')->where('id', $messageId)->update(['proposal' => json_encode($p), 'image_status' => 'making', 'image_error' => null, 'image_job' => null, 'updated_at' => now()]);

        try {
            if ($m->picture_engine === 'seedream') {
                if (! Fal::configured()) throw new \RuntimeException('The fal.ai key (FAL_KEY) is not set, so ' . $m->name . ' cannot make pictures. Give them Google\'s engine instead.');
                $job = Fal::start(self::PICTURES['seedream']['endpoint'], ['prompt' => $prompt, 'image_size' => $size, 'num_images' => 1]);
                DB::table('war_room_messages')->where('id', $messageId)->update(['image_job' => json_encode($job + ['old' => $old])]);
                $wait = self::$pictureWait ?? self::PICTURE_WAIT;
                $until = microtime(true) + $wait;
                do {
                    if ($wait > 0) usleep(2_500_000);
                    $out = self::collectPicture($messageId);
                } while ($out['image_status'] === 'making' && microtime(true) < $until);

                return $out;
            }

            GeminiService::$usageContext = ['surface' => self::SURFACE, 'meta' => ['staff' => $m->id]];
            GeminiService::$lastUsage = null;
            try {
                $result = app(GeminiService::class)->generateImage($prompt, [], $ratio);
            } finally {
                GeminiService::$usageContext = [];
            }
            if (! $result) throw new \RuntimeException('The model returned no picture. Change the description and try again.');
            DB::table('war_room_messages')->where('id', $messageId)->update([
                'image_url' => Media::putRender(self::DIR, $result), 'image_status' => 'ready',
                'cost' => DB::raw('cost + ' . round((float) (GeminiService::$lastUsage['cost'] ?? 0), 4)), 'updated_at' => now(),
            ]);
            if ($old) Media::delete($old);
        } catch (\Throwable $e) {
            DB::table('war_room_messages')->where('id', $messageId)->update(['image_status' => 'failed', 'image_error' => Str::limit($e->getMessage(), 290), 'updated_at' => now()]);
            if ($e instanceof OutOfBudget) throw $e;
        }

        return self::present(DB::table('war_room_messages')->where('id', $messageId)->first());
    }

    /** How a queued picture is doing; stored (and paid for in the ledger) once, behind a lock. */
    public static function collectPicture(string $messageId): array
    {
        $lock = Cache::lock('war-room-picture:' . $messageId, 60);
        if (! $lock->get()) return self::present(DB::table('war_room_messages')->where('id', $messageId)->first());
        try {
            $row = DB::table('war_room_messages')->where('id', $messageId)->first();
            $job = json_decode((string) $row->image_job, true);
            if ($row->image_status !== 'making' || ! $job) return self::present($row);

            $r = Fal::status($job);
            if ($r['status'] === 'making') {
                // Seedream takes about half a minute; ten minutes without a picture is a lost job.
                if (now()->diffInMinutes($row->updated_at, true) < 10) return self::present($row);
                $r = ['status' => 'failed', 'error' => 'The picture did not arrive. Try again.'];
            }
            if ($r['status'] === 'ready') {
                $ext = str_starts_with($r['bytes'], "\x89PNG") ? 'png' : (str_starts_with($r['bytes'], 'RIFF') ? 'webp' : 'jpg');
                $price = self::PICTURES['seedream']['cost'];
                AiUsageLog::create(['surface' => self::SURFACE, 'kind' => 'image', 'model' => 'seedream-4.5 (fal)', 'units' => 1, 'cost' => $price, 'meta' => ['staff' => $row->staff_id]]);
                DB::table('war_room_messages')->where('id', $messageId)->update(['image_url' => Media::put(self::DIR, $ext, $r['bytes']), 'image_status' => 'ready', 'image_job' => null, 'cost' => DB::raw('cost + ' . $price), 'updated_at' => now()]);
                if (! empty($job['old'])) Media::delete($job['old']);
            } else {
                DB::table('war_room_messages')->where('id', $messageId)->update(['image_status' => 'failed', 'image_job' => null, 'image_error' => Str::limit((string) ($r['error'] ?? 'The picture could not be made.'), 290), 'updated_at' => now()]);
            }

            return self::present(DB::table('war_room_messages')->where('id', $messageId)->first());
        } finally {
            $lock->release();
        }
    }

    /** The owner's word on a proposal. Turning one down with a reason is what teaches its author. */
    public static function decide(string $messageId, string $status, ?string $note): array
    {
        if (! in_array($status, ['new', 'accepted', 'declined', 'done'], true)) throw new \RuntimeException('Not a decision.');
        DB::table('war_room_messages')->where('id', $messageId)->where('kind', 'proposal')->update([
            'status' => $status, 'owner_note' => $note !== null ? Str::limit(trim(strip_tags($note)), 590, '') : DB::raw('owner_note'),
            'decided_at' => $status === 'new' ? null : now(), 'updated_at' => now(),
        ]);
        $row = DB::table('war_room_messages')->where('id', $messageId)->first();
        if (! $row) throw new \RuntimeException('That proposal is not there.');

        return self::present($row);
    }

    /** Tick a step of an accepted proposal off (or back on). */
    public static function tick(string $messageId, int $step, bool $done): array
    {
        $row = DB::table('war_room_messages')->where('id', $messageId)->where('kind', 'proposal')->first();
        if (! $row) throw new \RuntimeException('That proposal is not there.');
        $ticked = array_flip(json_decode((string) $row->steps_done, true) ?: []);
        if ($done) $ticked[$step] = true; else unset($ticked[$step]);
        DB::table('war_room_messages')->where('id', $messageId)->update(['steps_done' => json_encode(array_keys($ticked)), 'updated_at' => now()]);

        return self::present(DB::table('war_room_messages')->where('id', $messageId)->first());
    }

    // ─── The morning sitting ───────────────────────────────────────

    public static function today(): string
    {
        return now(self::TIMEZONE)->toDateString();
    }

    /** Who has not sat yet today. Each member sits once per Harare day, whoever calls. */
    public static function toSit(): array
    {
        self::seed();
        $sat = DB::table('war_room_messages')->where('for_date', self::today())->whereIn('kind', ['proposal', 'pass'])->pluck('staff_id')->flip();

        return DB::table('war_room_staff')->where('status', 'active')->where(fn ($w) => $w->whereNull('key')->orWhere('key', '!=', 'chief'))
            ->orderBy('created_at')->orderBy('id')->pluck('id')->reject(fn ($id) => isset($sat[$id]))->values()->all();
    }

    /** One member's morning: a proposal, or nothing. Their picture is a separate step (`picture`). */
    public static function sit(string $staffId): ?array
    {
        if (DB::table('war_room_messages')->where('for_date', self::today())->where('staff_id', $staffId)->whereIn('kind', ['proposal', 'pass'])->exists()) return null;

        return self::propose($staffId, null, self::ROOM, self::today());
    }

    /**
     * The Chief of Staff's briefing on the day, and ONE bell for the owner — once
     * per date. With no chief the bell still rings.
     */
    public static function closeSitting(): ?array
    {
        $today = self::today();
        if (DB::table('war_room_messages')->where('for_date', $today)->where('kind', 'briefing')->exists()) return null;
        $new = DB::table('war_room_messages')->where('for_date', $today)->where('kind', 'proposal')->get();
        $names = DB::table('war_room_staff')->pluck('name', 'id');
        $briefing = null;
        $chief = DB::table('war_room_staff')->where('key', 'chief')->where('status', 'active')->first();
        if ($chief) {
            $chief = self::member($chief->id);
            $list = $new->map(fn ($r) => '- ' . ($names[$r->staff_id] ?? '?') . ': ' . (json_decode((string) $r->proposal, true)['title'] ?? ''))->implode("\n");
            try {
                [$text, $cost] = self::ask($chief, self::persona($chief), "FACTS (the shop's own records, read just now — your only source of numbers)\n" . Desk::facts($chief->desks)
                    . "\n\nPROPOSALS THE TEAM LEFT THIS MORNING\n" . ($list ?: '(none)')
                    . (($goals = array_filter(Goals::all(), fn ($g) => $g['status'] === 'active')) ? "\n\nGOAL PROGRESS (counted from the records)\n" . implode("\n", array_map(fn ($g) => '- ' . Goals::line($g), $goals)) : '')
                    . "\n\nWrite the owner's morning briefing: " . ($goals ? 'one line per goal — where it stands and, for any that is behind, what the team is doing about it; then ' : '') . "the things they should know from the facts (with the figures), which ONE of the team's proposals to read first and why, and the ONE thing to do today. Under " . ($goals ? 230 : 170) . " words. Plain lines, no headings.");
                $briefing = self::write(['thread' => self::ROOM, 'author' => 'staff', 'staff_id' => $chief->id, 'kind' => 'briefing', 'body' => trim($text), 'for_date' => $today, 'cost' => $cost]);
            } catch (\Throwable $e) {
                Log::info('[war room] no briefing this morning', ['error' => $e->getMessage()]);
            }
        }
        if (! $briefing) $briefing = self::write(['thread' => self::ROOM, 'author' => 'system', 'kind' => 'briefing', 'body' => 'The morning sitting is done: ' . $new->count() . ' new proposal(s).', 'for_date' => $today]);
        try {
            if ($posts = Tools::watchTelegram()) {
                Notifications::forAllAdmins('war_room_action', $posts . ' new ' . Str::plural('post', $posts) . ' in the Telegram channels you watch', 'Each is waiting for your yes or no to draft a series from it.', '/admin/war-room?tab=approvals');
            }
        } catch (\Throwable $e) {
            Log::info('[war room] the watched Telegram channels could not be read', ['error' => $e->getMessage()]);
        }
        if ($new->count()) {
            Notifications::forAllAdmins('war_room', 'The War Room has ' . $new->count() . ' new ' . Str::plural('proposal', $new->count()), Str::limit($new->map(fn ($r) => json_decode((string) $r->proposal, true)['title'] ?? '')->implode(' · '), 200), '/admin/war-room?tab=proposals');
        }

        return self::present($briefing);
    }

    /** The whole morning in one go — what the scheduler runs. A command can wait where a web request can't. */
    public static function daily(): array
    {
        $s = self::settings();
        DB::table('settings')->updateOrInsert(['key' => self::KEY . '.last_daily'], ['value' => now()->toIso8601String(), 'updated_at' => now()]);
        if (! $s['enabled']) return ['ran' => false, 'reason' => 'switched off'];
        if (! $s['daily']) return ['ran' => false, 'reason' => 'the morning sitting is switched off'];
        if (DB::table('war_room_messages')->where('for_date', self::today())->where('kind', 'briefing')->exists()) return ['ran' => false, 'reason' => 'already sat today'];

        $made = 0;
        $pictures = 0;
        foreach (self::toSit() as $id) {
            try {
                $p = self::sit($id);
                if (! $p) continue;
                $made++;
                if ($s['pictures'] && ! empty($p['proposal']['image_brief'])) {
                    $pic = self::picture($p['id']);
                    for ($i = 0; $i < 20 && $pic['image_status'] === 'making'; $i++) {
                        if (! app()->runningUnitTests()) sleep(5);
                        $pic = self::collectPicture($p['id']);
                    }
                    if ($pic['image_status'] === 'ready') $pictures++;
                }
            } catch (OutOfBudget $e) {
                break;
            } catch (\Throwable $e) {
                Log::info('[war room] a member could not sit this morning', ['staff' => $id, 'error' => $e->getMessage()]);
            }
        }
        self::closeSitting();

        return ['ran' => true, 'proposals' => $made, 'pictures' => $pictures];
    }

    public static function lastDaily(): ?string
    {
        return DB::table('settings')->where('key', self::KEY . '.last_daily')->value('value');
    }

    // ─── Shapes for the page ───────────────────────────────────────

    private static function iso($t): ?string
    {
        return $t ? \Illuminate\Support\Carbon::parse($t)->toIso8601String() : null;
    }

    public static function present(object $r): array
    {
        $meta = isset($r->meta) ? (array) json_decode((string) $r->meta, true) : [];

        return [
            'id' => $r->id, 'thread' => $r->thread, 'author' => $r->author, 'staff_id' => $r->staff_id, 'kind' => $r->kind, 'body' => $r->body,
            'proposal' => $r->proposal ? json_decode($r->proposal, true) : null,
            'image_url' => $r->image_url, 'image_status' => $r->image_status, 'image_error' => $r->image_error,
            'status' => $r->status, 'owner_note' => $r->owner_note, 'steps_done' => json_decode((string) $r->steps_done, true) ?: [],
            'cost' => round((float) $r->cost, 4), 'at' => self::iso($r->created_at), 'decided_at' => self::iso($r->decided_at),
            // An answer's working: the tools it went to, and what it put to the owner for approval.
            'tools' => array_map(fn ($t) => Tools::TOOLS[$t]['label'] ?? Str::headline($t), (array) ($meta['tools'] ?? [])),
            'actions' => ! empty($meta['actions']) ? DB::table('war_room_actions')->whereIn('id', $meta['actions'])->orderBy('id')->get()->map(fn ($a) => self::presentAction($a))->all() : [],
        ];
    }

    /** A window of a thread, newest last; `before` pages back. */
    public static function thread(string $thread, ?string $before = null, int $limit = 40): array
    {
        $rows = DB::table('war_room_messages')->where('thread', $thread)->where('kind', '!=', 'pass')
            ->when($before, fn ($q) => $q->where('id', '<', $before))->orderByDesc('id')->limit($limit + 1)->get();

        return ['messages' => $rows->take($limit)->reverse()->map(fn ($r) => self::present($r))->values()->all(), 'has_more' => $rows->count() > $limit];
    }

    public static function proposals(?string $status, int $page = 1, int $per = 12): array
    {
        $q = DB::table('war_room_messages')->where('kind', 'proposal')->when($status, fn ($q) => $q->where('status', $status));
        $total = (clone $q)->count();

        return [
            'proposals' => $q->orderByDesc('id')->offset(($page - 1) * $per)->limit($per)->get()->map(fn ($r) => self::present($r))->all(),
            'total' => $total, 'page' => $page, 'per' => $per,
            'counts' => DB::table('war_room_messages')->where('kind', 'proposal')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all(),
        ];
    }
}
