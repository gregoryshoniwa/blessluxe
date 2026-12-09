<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\AI\GeminiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The marketing team: a Director that decides what is worth posting about
 * today, a Writer, a Studio that makes the picture, and a Guard that checks
 * the result against the shop's own facts. This class is the office they
 * work in — the switch, the budget and the order things happen in.
 *
 * THE RULES THAT MAKE IT SAFE TO LEAVE RUNNING:
 *
 *  - NOTHING IS POSTED WITHOUT A PERSON. Agents make drafts; a person approves
 *    each one at /admin/agents. Only then can the Publisher put it on Facebook
 *    or Instagram — by a button, or at once if the owner chose "post when I
 *    approve". Nothing in produce() or daily() may call the Publisher.
 *  - FACTS COME FROM THE DATABASE, NEVER FROM THE MODEL. The Director may only
 *    choose from candidates we listed (an id it invents is dropped); the Writer
 *    is handed the price, sizes and delivery promise and the Guard re-reads the
 *    live record and flags any figure that differs.
 *  - EVERY PAID CALL IS BUDGETED. `ask()` and the Studio check `left()` first,
 *    all spend is logged to ai_usage_logs under surface `agents`, and the
 *    month's cap is a hard stop, not a warning.
 *  - OFF MEANS OFF. `enabled` is the stop switch: no run, scheduled or by hand.
 *
 * It runs with or without a scheduler: `php artisan agents:run` is the daily
 * sitting (idempotent per date), and the admin page can do the same work one
 * item per request, because no queue worker runs in production.
 */
class Agents
{
    public const KEY = 'agents';
    public const SURFACE = 'agents';

    public const PLATFORMS = ['instagram', 'facebook', 'tiktok', 'whatsapp'];

    public const DEFAULTS = [
        'enabled'       => false,
        'monthly_cap'   => 3000,     // cents: $30
        'posts_per_day' => 2,
        'pictures'      => true,     // false = use the product's own photograph
        'platforms'     => self::PLATFORMS,
        'voice'         => '',       // the owner's own notes on how the brand speaks
        'auto_post'     => [],       // platforms posted to the moment a person approves (see Publisher)
        'reels'         => false,    // make a reel for every DAILY draft too (each is about 7 cents a second)
        'stories'       => false,    // make a story clip (the picture moving, with music) for every DAILY draft too
        'story_music'   => 'afro',   // the music those daily clips get (Stories::MUSIC)
        'reel_seconds'  => 8,
        'reel_voice'    => true,     // a voice-over speaks the draft's reel line (and music under it); off = music only
        'reel_trends'   => true,     // each reel's plan follows what is trending in Zimbabwe (one Google search a day, ~2 cents)
        // How an approved draft reaches the platforms ticked in `auto_post`: at once ("now"), or at the
        // next free posting time ("schedule"), Harare time. Either way a person approved it first.
        'post_mode'     => 'now',
        'post_times'    => ['09:00', '13:00', '18:30'],
    ];

    public const TIMEZONE = 'Africa/Harare';
    public const MAX_POST_TIMES = 8;

    /** What staff can type. A cap of 0 is a legitimate "spend nothing". */
    // A reel over 15 s is made in two parts: up to 15 s, then extended by the rest (at most 10 s more).
    public const LIMITS = ['monthly_cap' => [0, 200000], 'posts_per_day' => [1, 12], 'reel_seconds' => [4, 25]];

    /** Held back before a call so the cap is never overshot by the call that crosses it. */
    public const RESERVE_TEXT = 0.01;
    public const RESERVE_IMAGE = 0.10;

    /** A subject isn't posted about twice inside this many days. */
    public const REST_DAYS = 7;

    public static function settings(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($saved)) {
            $saved = self::DEFAULTS;
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($saved), 'updated_at' => now()]);
        }
        $s = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        foreach (self::LIMITS as $k => [$lo, $hi]) $s[$k] = max($lo, min($hi, (int) $s[$k]));
        $s['enabled'] = (bool) $s['enabled'];
        $s['pictures'] = (bool) $s['pictures'];
        $s['reels'] = (bool) $s['reels'];
        $s['stories'] = (bool) $s['stories'];
        $s['story_music'] = isset(Stories::MUSIC[$s['story_music']]) ? $s['story_music'] : 'afro';
        $s['platforms'] = array_values(array_intersect(self::PLATFORMS, (array) $s['platforms'])) ?: self::PLATFORMS;
        $s['voice'] = Str::limit(trim(strip_tags((string) $s['voice'])), 600, '');
        $s['auto_post'] = array_values(array_intersect(array_merge(Publisher::PLATFORMS, array_keys(Publisher::STORIES)), (array) $s['auto_post']));
        $s['reel_voice'] = (bool) $s['reel_voice'];
        $s['reel_trends'] = (bool) $s['reel_trends'];
        $s['post_mode'] = $s['post_mode'] === 'schedule' ? 'schedule' : 'now';
        // "9:5", " 18:30 " and repeats are tidied; anything that isn't a time of day is dropped.
        $times = [];
        foreach ((array) $s['post_times'] as $t) {
            if (preg_match('/^\s*([01]?\d|2[0-3]):([0-5]\d)\s*$/', (string) $t, $m)) $times[sprintf('%02d:%02d', $m[1], $m[2])] = true;
        }
        $times = array_keys($times);
        sort($times);
        $s['post_times'] = array_slice($times, 0, self::MAX_POST_TIMES) ?: self::DEFAULTS['post_times'];

        return $s;
    }

    // ─── Posting at set times ──────────────────────────────────────

    /**
     * The next posting time nobody has taken, at least five minutes from now,
     * Harare time. One draft per time, so the feed is spread across the day
     * rather than five posts landing at once.
     */
    public static function nextSlot(): \Illuminate\Support\Carbon
    {
        $times = self::settings()['post_times'];
        $taken = ContentItem::whereNotNull('scheduled_for')->where('scheduled_for', '>', now())->pluck('scheduled_for')
            ->map(fn ($t) => \Illuminate\Support\Carbon::parse($t)->timezone(self::TIMEZONE)->format('Y-m-d H:i'))->flip();
        $day = now(self::TIMEZONE)->startOfDay();
        for ($d = 0; $d < 60; $d++, $day = $day->copy()->addDay()) {
            foreach ($times as $t) {
                [$h, $m] = array_map('intval', explode(':', $t));
                $at = $day->copy()->setTime($h, $m);
                if ($at->lt(now()->addMinutes(5)) || isset($taken[$at->format('Y-m-d H:i')])) continue;

                return $at->utc();
            }
        }

        return now()->addHour();
    }

    /**
     * Post every scheduled draft whose time has come, to the platforms the owner
     * ticked. A reel Instagram is still preparing keeps its time and is carried on
     * next run; anything else is done with (a refusal is kept on the draft, under
     * "Ready to post", to try again by hand).
     *
     * @return array{posted: int, waiting: int, failed: int}
     */
    public static function publishDue(): array
    {
        $out = ['posted' => 0, 'waiting' => 0, 'failed' => 0];
        $platforms = self::settings()['auto_post'];
        foreach (ContentItem::where('status', 'approved')->whereNotNull('scheduled_for')->where('scheduled_for', '<=', now())->orderBy('scheduled_for')->limit(10)->get() as $item) {
            $still = false;
            foreach (array_merge(array_intersect($platforms, array_keys((array) $item->variants)), array_intersect(array_keys(Publisher::STORIES), $platforms)) as $platform) {
                $r = Publisher::publish($item->fresh(), $platform, null);
                $r['status'] === 'posting' ? $still = true : ($r['status'] === 'posted' ? $out['posted']++ : $out['failed']++);
            }
            if ($still) { $out['waiting']++; continue; }
            ContentItem::where('id', $item->id)->update(['scheduled_for' => null]);
        }

        return $out;
    }

    public static function setConfig(array $patch): array
    {
        $next = array_merge(self::settings(), array_intersect_key($patch, self::DEFAULTS));
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($next), 'updated_at' => now()]);

        return self::settings();
    }

    // ─── Money ─────────────────────────────────────────────────────

    /** Dollars spent by the agents this calendar month, from the same ledger every AI call writes to. */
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
        if (self::left() < $reserve) throw new OutOfBudget('The agents have reached this month\'s spending cap.');
    }

    /**
     * One budgeted question to the text model, answered as JSON.
     *
     * @return array{0: array, 1: float} the decoded answer and what it cost
     */
    public static function ask(string $system, string $user, array $opts = []): array
    {
        self::requireBudget(self::RESERVE_TEXT);
        GeminiService::$usageContext = ['surface' => self::SURFACE];
        GeminiService::$lastUsage = null;
        try {
            $raw = (new GeminiService())->generateText($system, $user, $opts + ['json_mode' => true, 'temperature' => 0.7, 'max_output_tokens' => 4096]);
        } finally {
            GeminiService::$usageContext = [];
        }
        $cost = (float) (GeminiService::$lastUsage['cost'] ?? 0);
        $json = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true);

        return [is_array($json) ? $json : [], $cost];
    }

    // ─── The day's work ────────────────────────────────────────────

    /**
     * The Director's sitting: decide today's posts and write them down as
     * `planned` items. Costs one text call. Returns the run id and the items.
     *
     * @return array{run: string, items: list<ContentItem>, note: ?string}
     */
    public static function plan(string $trigger, ?string $adminId = null, ?int $count = null): array
    {
        $s = self::settings();
        if (! $s['enabled']) throw new \RuntimeException('The agents are switched off.');
        if (! (new GeminiService())->isConfigured()) throw new \RuntimeException('The Google AI key is not set.');

        $runId = (string) Str::ulid();
        DB::table('agent_runs')->insert(['id' => $runId, 'trigger' => $trigger, 'status' => 'planning', 'for_date' => now()->toDateString(), 'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);

        try {
            [$picks, $cost, $note] = Director::choose($count ?? $s['posts_per_day']);
        } catch (OutOfBudget $e) {
            DB::table('agent_runs')->where('id', $runId)->update(['status' => 'out_of_budget', 'note' => $e->getMessage(), 'updated_at' => now()]);
            throw $e;
        } catch (\Throwable $e) {
            DB::table('agent_runs')->where('id', $runId)->update(['status' => 'failed', 'note' => Str::limit($e->getMessage(), 500), 'updated_at' => now()]);
            throw $e;
        }

        $items = [];
        foreach ($picks as $p) {
            $items[] = ContentItem::create([
                'run_id' => $runId, 'status' => 'planned', 'subject_type' => $p['type'], 'subject_id' => $p['id'], 'product_id' => $p['product_id'],
                'title' => $p['title'], 'angle' => $p['angle'], 'why' => $p['why'],
            ]);
        }
        DB::table('agent_runs')->where('id', $runId)->update(['status' => 'done', 'planned' => count($items), 'cost' => $cost, 'note' => $note, 'updated_at' => now()]);

        return ['run' => $runId, 'items' => $items, 'note' => $note];
    }

    /**
     * Turn one planned item into a finished draft: the words, the picture, the
     * check. One item per call so the admin page can do it inside a request.
     */
    public static function produce(ContentItem $item): ContentItem
    {
        if (! self::settings()['enabled']) throw new \RuntimeException('The agents are switched off.');
        if (! in_array($item->status, ['planned', 'failed'], true)) return $item;
        set_time_limit(240);

        try {
            $facts = Brief::facts($item->subject_type, $item->subject_id);
            if (! $facts) throw new \RuntimeException('It is no longer on sale.');
            $item->facts = $facts;
            $item->link = $facts['link'];
            // Whose face this is, if the shop has stylists: they take turns.
            $item->persona_id ??= Personas::pickFor($facts['department'] ?? null)?->id;

            $item->cost += Writer::write($item);
            $item->cost += Studio::picture($item);
            $item->cost += Guard::check($item);

            $item->status = $item->issues ? 'flagged' : 'review';
            $item->error = null;
        } catch (OutOfBudget $e) {
            $item->status = 'failed';
            $item->error = $e->getMessage();
        } catch (\Throwable $e) {
            Log::warning('[agents] could not make a draft', ['item' => $item->id, 'error' => $e->getMessage()]);
            $item->status = 'failed';
            $item->error = Str::limit($e->getMessage(), 300);
        }
        $item->save();

        return $item;
    }

    /** The whole day in one go — what the scheduler runs. Once per date, whatever calls it twice. */
    public static function daily(): array
    {
        if (! self::settings()['enabled']) return ['ran' => false, 'reason' => 'switched off'];
        DB::table('settings')->updateOrInsert(['key' => self::KEY . '.last_daily'], ['value' => now()->toIso8601String(), 'updated_at' => now()]);
        if (DB::table('agent_runs')->where('trigger', 'daily')->where('for_date', now()->toDateString())->exists()) {
            return ['ran' => false, 'reason' => 'already ran today'];
        }
        try {
            $plan = self::plan('daily');
        } catch (\Throwable $e) {
            return ['ran' => false, 'reason' => $e->getMessage()];
        }
        $made = 0;
        $drafts = [];
        foreach ($plan['items'] as $item) {
            $item = self::produce($item);
            if (in_array($item->status, ['review', 'flagged'], true)) { $made++; $drafts[] = $item; }
        }

        // A reel for each, when the owner asked for that. A command can wait where a
        // web request can't: they are started together and collected as they finish.
        $reels = 0;
        if (self::settings()['reels']) {
            $making = [];
            foreach ($drafts as $item) {
                try { Video::start($item); $making[] = $item; } catch (\Throwable $e) { Log::info('[agents] no reel for a draft', ['item' => $item->id, 'why' => $e->getMessage()]); }
            }
            for ($i = 0; $i < 45 && $making; $i++) {
                if (! app()->runningUnitTests()) sleep(8);
                $making = array_values(array_filter($making, function ($item) use (&$reels) {
                    $item = Video::collect($item);
                    if ($item->video_status === 'ready') $reels++;

                    return $item->video_status === 'making';
                }));
            }
        }

        // A story clip for each, the same way.
        $stories = 0;
        if (self::settings()['stories']) {
            $making = [];
            foreach ($drafts as $item) {
                try { Stories::start($item->fresh(), self::settings()['story_music']); $making[] = $item->fresh(); } catch (\Throwable $e) { Log::info('[agents] no story clip for a draft', ['item' => $item->id, 'why' => $e->getMessage()]); }
            }
            for ($i = 0; $i < 30 && $making; $i++) {
                if (! app()->runningUnitTests()) sleep(8);
                $making = array_values(array_filter($making, function ($item) use (&$stories) {
                    $item = Stories::collect($item);
                    if ($item->story_status === 'ready') $stories++;

                    return $item->story_status === 'making';
                }));
            }
        }

        return ['ran' => true, 'planned' => count($plan['items']), 'made' => $made] + ($reels ? ['reels' => $reels] : []) + ($stories ? ['stories' => $stories] : []);
    }

    /** When the scheduler last called in — null means it never has (it isn't switched on). */
    public static function lastDaily(): ?string
    {
        return DB::table('settings')->where('key', self::KEY . '.last_daily')->value('value');
    }
}
