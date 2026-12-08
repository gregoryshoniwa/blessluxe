<?php

namespace App\Services\Agents;

use App\Services\AI\GeminiService;
use App\Services\Media;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Makes a tutorial into a video: portrait (9:16, Reels/TikTok/Shorts) or
 * landscape (16:9, YouTube), in one of three styles —
 *
 *   presenter  a real-looking presenter (the shop's approved stylist when there
 *              is one) shows and gestures while a NARRATOR speaks the script;
 *              they don't lip-sync, which the video model can't do reliably.
 *   cartoon    a bright, friendly 2D/3D animated explainer, same narration.
 *   website    the shop's OWN screenshots (staff upload them) shown on a phone
 *              or laptop, scrolled and tapped, same narration. The model can blur
 *              or redraw small text, so the page says to check it.
 *
 * Paid like a reel (about 7 cents a second, made in the background, ≤25 s:
 * over 15 s in two parts) and budgeted against the agents' monthly cap. Never
 * made by surprise: only when a person presses Create.
 */
class TutorialVideos
{
    public const FOLDER = 'agents/tutorials';
    public const FORMATS = ['portrait' => '9:16', 'landscape' => '16:9'];
    public const STYLES = ['presenter', 'cartoon', 'website'];
    public const MAX_SECONDS = 25;

    public static function estimate(array $tutorial, string $engine = 'google'): float
    {
        $rate = Video::ENGINES[$engine]['rate'] ?? null;

        return $rate === null ? GeminiService::videoEstimate(self::seconds($tutorial)) : round(self::seconds($tutorial) * $rate, 2);
    }

    /**
     * Who can make this tutorial: Google (two parts, any style), or one of the reels' other engines
     * through fal.ai, which make it in ONE pass — so the script must fit the engine's longest clip — and
     * work FROM A PICTURE (a stylist's portrait for the presenter style, screenshots for the website
     * style): the cartoon style, which has none, is Google's only.
     */
    public static function engines(array $tutorial): array
    {
        $seconds = self::seconds($tutorial);

        return collect(Video::ENGINES)->map(function ($e, $id) use ($tutorial, $seconds) {
            $fal = $id !== 'google';
            $why = match (true) {
                $fal && ! \App\Services\AI\Fal::configured() => 'No key for it on this server.',
                $fal && $seconds > $e['max'] => "Makes at most {$e['max']} seconds; this script is {$seconds}.",
                default => self::timingProblem($tutorial, $fal),
            };

            return ['id' => $id, 'name' => $e['name'], 'estimate' => self::estimate($tutorial, $id), 'one_pass' => $fal, 'problem' => $why];
        })->values()->all();
    }

    /**
     * Where the video is joined: [first, more]. Google makes up to 15 s and adds up to 10,
     * so a video over 15 s is cut at a SCENE BOUNDARY between (length − 10) and 15 s —
     * a line split across the join would be said twice or cut off. Null when no scene
     * ends in that window.
     */
    public static function split(array $tutorial): ?array
    {
        $total = self::seconds($tutorial);
        if ($total <= 15) return [$total, 0];
        $cuts = collect($tutorial['scenes'] ?? [])->pluck('to')->map(fn ($x) => (int) $x)->filter(fn ($b) => $b <= 15 && $b >= 4 && $total - $b <= 10);

        return $cuts->isEmpty() ? null : [$cuts->max(), $total - $cuts->max()];
    }

    /** Why this script's narration would NOT be said in time — null when every line fits. */
    public static function timingProblem(array $tutorial, bool $onePass = false): ?string
    {
        $total = self::seconds($tutorial);
        $split = $onePass ? [$total, 0] : self::split($tutorial);
        if (! $split) return 'The video is made in two parts joined between ' . max(4, $total - 10) . ' and 15 seconds, and no scene ends there. Make one scene end in that range, so no line is split across the join.';
        [$first, $more] = $split;
        foreach (array_values((array) $tutorial['scenes']) as $n => $s) {
            $words = Speech::words((string) ($s['voice'] ?? ''));
            $room = (int) floor(((int) $s['to'] - (int) $s['from']) * Speech::WORDS_PER_SECOND) + 1;
            if ($words > $room) return 'Scene ' . ($n + 1) . " ({$s['from']}–{$s['to']}s) says {$words} words, but it has room for about {$room}. Shorten it or give the scene more seconds.";
        }
        foreach ([[0, $first, Speech::LEAD], [$first, $total, 0.3]] as [$from, $to, $lead]) {
            if ($to <= $from) continue;
            $voice = self::voiceOf($tutorial, $from, $to);
            $room = Speech::room($to - $from, $lead);
            if (Speech::words($voice) > $room) return "The narration from {$from} to {$to} seconds is " . Speech::words($voice) . " words, but that part has room for {$room}. Shorten a line in it.";
        }

        return null;
    }

    /** The narration of the scenes that START inside this part, in order. */
    private static function voiceOf(array $tutorial, int $from, int $to): string
    {
        $scenes = array_filter((array) $tutorial['scenes'], fn ($s) => (int) $s['from'] >= $from && (int) $s['from'] < $to);

        return trim(implode(' ', array_map(fn ($s) => trim((string) ($s['voice'] ?? '')), $scenes)));
    }

    public static function seconds(array $tutorial): int
    {
        $end = (int) collect($tutorial['scenes'] ?? [])->max('to');

        return max(4, min(self::MAX_SECONDS, $end ?: 15));
    }

    /**
     * Begin one video. $screenshots are our own stored image addresses (website style).
     *
     * @return string the new video's id
     */
    public static function start(array $tutorial, string $format, string $style, array $screenshots = [], string $engine = 'google'): string
    {
        if (! isset(self::FORMATS[$format]) || ! in_array($style, self::STYLES, true) || ! isset(Video::ENGINES[$engine])) throw new \RuntimeException('Choose a format, a style and who makes it.');
        if ($style === 'website' && ! $screenshots) throw new \RuntimeException('The website style is made from screenshots of the shop — add at least one.');
        $fal = $engine !== 'google';
        $cfg = Video::ENGINES[$engine];
        $seconds = self::seconds($tutorial);
        if ($fal && ! \App\Services\AI\Fal::configured()) throw new \RuntimeException("{$cfg['name']} has no key on this server.");
        if ($fal && $seconds > $cfg['max']) throw new \RuntimeException("{$cfg['name']} makes at most {$cfg['max']} seconds and this script is {$seconds}. Shorten the script, or choose another engine. Nothing has been paid for.");
        if ($why = self::timingProblem($tutorial, $fal)) throw new \RuntimeException($why . ' Nothing has been paid for.');
        Agents::requireBudget(self::estimate($tutorial, $engine) + 0.05);

        $refs = [];
        foreach (array_slice($screenshots, 0, 4) as $url) if ($r = Media::asReference($url)) $refs[] = $r;
        if ($style === 'presenter') {
            // The scripts are written with a woman presenter ("she"): a woman stylist first, so the
            // face and the words agree (the first video paired a male stylist with "a woman scrolls…").
            $p = Personas::active()->sortBy(fn ($x) => [($x->gender ?? 'woman') === 'woman' ? 0 : 1, $x->last_used_at?->timestamp ?? 0])->first();
            if ($p && ($face = Media::asReference($p->portrait_url))) { $refs[] = $face; $presenter = $p; }
        }
        if ($fal) {
            if (! $refs) throw new \RuntimeException("{$cfg['name']} works from a picture: approve a stylist for the presenter style, or use the website style with screenshots. The cartoon style is made by Google only. Nothing has been paid for.");
            // Each engine names its reference pictures its own way; say what each one IS.
            $names = [];
            foreach ($refs as $i => $_) {
                $isFace = isset($presenter) && $i === count($refs) - 1;
                $names[] = sprintf($cfg['ref'], $i + 1) . ($isFace ? ' is the presenter: the exact same person, not a lookalike, in every scene' : ' is a real screenshot of the BLESSLUXE website, to be shown exactly as it is');
            }
            $job = \App\Services\AI\Fal::start($cfg['endpoint'], [
                'prompt' => 'THE PICTURES: ' . implode('; ', $names) . ".\n\n" . self::prompt($tutorial, $format, $style, 0, $seconds, count($refs), $presenter ?? null),
                $cfg['images'] => array_map(fn ($r) => "data:{$r['mime']};base64,{$r['base64']}", $refs),
                'resolution' => $cfg['resolution'], 'aspect_ratio' => self::FORMATS[$format],
                'duration' => $cfg['duration'] === 'string' ? (string) $seconds : $seconds,
            ]);
            $id = (string) Str::ulid();
            DB::table('tutorial_videos')->insert([
                'id' => $id, 'tutorial_id' => $tutorial['id'], 'format' => $format, 'style' => $style, 'status' => 'making', 'job' => 'fal:' . $job['id'],
                'engine' => $engine, 'fal_job' => json_encode($job), 'stage' => 2, 'seconds' => $seconds, 'first' => $seconds,
                'screenshots' => $screenshots ? json_encode(array_values($screenshots)) : null, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }
        [$first] = self::split($tutorial);

        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        try {
            $job = (new GeminiService())->startVideo($refs, self::prompt($tutorial, $format, $style, 0, $first, count($refs), $presenter ?? null), $first, self::FORMATS[$format]);
        } finally {
            GeminiService::$usageContext = [];
        }
        $id = (string) Str::ulid();
        DB::table('tutorial_videos')->insert([
            'id' => $id, 'tutorial_id' => $tutorial['id'], 'format' => $format, 'style' => $style, 'status' => 'making', 'job' => $job,
            'stage' => 1, 'seconds' => $seconds, 'first' => $first, 'screenshots' => $screenshots ? json_encode(array_values($screenshots)) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Ask after a video being made; keep it when it is there; start its second part when it needs one. */
    public static function collect(string $videoId): ?object
    {
        $v = DB::table('tutorial_videos')->where('id', $videoId)->first();
        if (! $v || $v->status !== 'making' || ! $v->job) return $v;
        $lock = Cache::lock('tutorial-video-' . $videoId, 170);
        if (! $lock->get()) return $v;
        $save = fn (array $patch) => DB::table('tutorial_videos')->where('id', $videoId)->update($patch + ['updated_at' => now()]);
        try {
            $v = DB::table('tutorial_videos')->where('id', $videoId)->first();
            if ($v->status !== 'making' || ! $v->job) return $v;
            if (($v->engine ?? 'google') !== 'google') {
                // One pass through fal: there, or not yet, or failed. Its cost is seconds × the engine's rate.
                $r = \App\Services\AI\Fal::status((array) json_decode((string) $v->fal_job, true));
                if ($r['status'] === 'ready') {
                    $cfg = Video::ENGINES[$v->engine] ?? [];
                    $cost = round((int) $v->seconds * (float) ($cfg['rate'] ?? 0), 4);
                    \App\Models\AiUsageLog::create(['surface' => Agents::SURFACE, 'kind' => 'video', 'model' => $cfg['endpoint'] ?? 'fal', 'units' => (int) $v->seconds, 'cost' => $cost]);
                    $save(['url' => Media::put(self::FOLDER, 'mp4', $r['bytes']), 'cost' => $cost, 'job' => null, 'fal_job' => null, 'status' => 'ready', 'error' => null]);
                } elseif ($r['status'] === 'failed') {
                    $save(['job' => null, 'fal_job' => null, 'status' => 'failed', 'error' => Str::limit((string) ($r['error'] ?? 'The video could not be made.'), 300)]);
                } elseif (\Illuminate\Support\Carbon::parse($v->updated_at)->lt(now()->subMinutes(15))) {
                    $save(['job' => null, 'fal_job' => null, 'status' => 'failed', 'error' => 'It took too long and was given up on.']);
                }

                return DB::table('tutorial_videos')->where('id', $videoId)->first();
            }
            GeminiService::$usageContext = ['surface' => Agents::SURFACE];
            $r = (new GeminiService())->videoStatus($v->job);
            $tutorial = Tutorials::find((string) $v->tutorial_id);
            $first = (int) ($v->first ?? min(15, (int) $v->seconds));
            $more = max(0, min(10, (int) $v->seconds - $first));

            if ($r['status'] === 'ready') {
                if ($v->url) Media::delete($v->url);
                $url = Media::put(self::FOLDER, 'mp4', $r['bytes']);
                $cost = (float) $v->cost + (float) $r['cost'];
                if ((int) $v->stage === 1 && $more > 0 && $tutorial) {
                    // The first part is kept now, so a failed second part still leaves a video.
                    try {
                        Agents::requireBudget(GeminiService::videoEstimate($more) + 0.02);
                        $next = (new GeminiService())->extendVideo($v->job, self::prompt($tutorial, $v->format, $v->style, $first, (int) $v->seconds, 0, null, true), $more, [], '720p', self::FORMATS[$v->format]);
                        $save(['url' => $url, 'cost' => $cost, 'job' => $next, 'stage' => 2]);
                    } catch (\Throwable $e) {
                        $save(['url' => $url, 'cost' => $cost, 'job' => null, 'status' => 'ready', 'error' => 'The first ' . $first . ' seconds were made; the rest could not be: ' . Str::limit($e->getMessage(), 150)]);
                    }
                } else {
                    $save(['url' => $url, 'cost' => $cost, 'job' => null, 'status' => 'ready', 'error' => null]);
                }
            } elseif ($r['status'] === 'failed') {
                $v->url
                    ? $save(['job' => null, 'status' => 'ready', 'error' => 'The rest could not be made, so the video is the first ' . $first . ' seconds.'])
                    : $save(['job' => null, 'status' => 'failed', 'error' => Str::limit((string) ($r['error'] ?? 'The video could not be made.'), 300)]);
            } elseif (\Illuminate\Support\Carbon::parse($v->updated_at)->lt(now()->subMinutes(15))) {
                $save(['job' => null, 'status' => $v->url ? 'ready' : 'failed', 'error' => 'It took too long and was given up on.']);
            }
        } catch (\Throwable $e) {
            Log::warning('[tutorials] could not collect a video', ['video' => $videoId, 'error' => $e->getMessage()]);
        } finally {
            GeminiService::$usageContext = [];
            $lock->release();
        }

        return DB::table('tutorial_videos')->where('id', $videoId)->first();
    }

    public static function delete(string $videoId): void
    {
        $v = DB::table('tutorial_videos')->where('id', $videoId)->first();
        if (! $v) return;
        if ($v->url) Media::delete($v->url);
        foreach ((array) json_decode((string) $v->screenshots, true) as $s) {
            // A screenshot is only ours to delete when no other video of the tutorial uses it.
            if (! DB::table('tutorial_videos')->where('id', '!=', $videoId)->where('screenshots', 'like', '%' . $s . '%')->exists()) Media::delete($s);
        }
        DB::table('tutorial_videos')->where('id', $videoId)->delete();
    }

    /**
     * The words the video model is given. Scenes between $from and $to seconds, shown with
     * timecodes relative to this part; the narration is the scenes' voice lines, in order.
     */
    public static function prompt(array $t, string $format, string $style, int $from, int $to, int $images = 0, $presenter = null, bool $continuing = false): string
    {
        $scenes = array_values(array_filter((array) $t['scenes'], fn ($s) => (int) $s['to'] > $from && (int) $s['from'] < $to));
        $lines = implode("\n", array_map(fn ($s) => '[' . max(0, (int) $s['from'] - $from) . '-' . (min($to, (int) $s['to']) - $from) . 's] ' . trim($s['visual']) . (trim((string) ($s['voice'] ?? '')) !== '' && (int) $s['from'] >= $from ? ' (narration: "' . \App\Services\AI\AiConfig::spoken(trim($s['voice'])) . '")' : ''), $scenes));
        // Only lines whose scene STARTS in this part are said here, so nothing is said twice.
        $voice = self::voiceOf($t, $from, $to);
        $pacing = $voice !== '' ? ' ' . Speech::pacing($voice, $to - $from, $continuing ? 0.3 : Speech::LEAD) . ' Each line is said during its own scene.' : '';
        $shape = $format === 'portrait' ? 'Vertical 9:16, framed for a phone screen (Reels, TikTok, Shorts).' : 'Landscape 16:9, framed for YouTube, with room on both sides.';
        $look = match ($style) {
            'cartoon' => 'A bright, friendly, premium 2D/3D animated explainer in a clean modern style — rounded shapes, soft shadows, smooth motion — in the brand colours gold, cream and black, with warm Zimbabwean characters (adults only). Playful, clear and easy to follow.',
            'website' => 'A clean, modern product-demo look: the reference screenshots are the BLESSLUXE website, shown on a phone screen held in a hand (portrait) or a laptop on a tidy desk (landscape) in soft daylight. Scroll and tap through them smoothly, zooming gently into the part being explained. Keep the screenshots exactly as they are — do not invent new screens, buttons or words.',
            default => 'A 100% photorealistic, warm, premium brand film: a friendly, stylish Zimbabwean presenter' . ($presenter ? ' — the person in the reference portrait, the same face throughout; wherever the scenes say "a woman", "she", "a man" or "he", it means THIS presenter —' : '') . ' in a bright, elegant boutique or studio, explaining with natural gestures, holding a phone, pointing, smiling at the camera. Soft cinematic light, smooth camera moves, shallow depth of field. The presenter does NOT speak on camera — their lips do not move; the voice is a narrator.',
        };
        $sound = $voice !== ''
            ? "SOUND: a warm, clear, friendly narrator with a soft Southern African English accent says: \"" . \App\Services\AI\AiConfig::spoken($voice) . "\"{$pacing} " . \App\Services\AI\AiConfig::SAY_NAME . " Under it, light, upbeat, modern instrumental music at a low level. No other voices, no singing."
            : 'SOUND: the same light, upbeat instrumental music continues. No voices.';
        // Made-up apps with garbled words were the most visible fault of the first video: unless the
        // screens ARE the point (website style, from real screenshots), a screen shows no writing.
        $screens = $style === 'website' ? '' : 'Any phone or laptop screen shows only a soft blur of gold and cream shapes — never readable words, numbers, buttons or logos.';
        $open = $continuing
            ? 'Continue this video seamlessly from its last frame, in exactly the same style, setting and look.'
            : 'A short, high-quality tutorial advert for BLESSLUXE, a fashion shop in Zimbabwe, that explains one thing clearly. ' . ($t['hook'] ? 'It opens with a strong hook in the first two seconds.' : '');

        return <<<TXT
{$open} {$shape}

STYLE: {$look}

THE SCENES:
{$lines}

{$sound}

No on-screen text, captions, subtitles, logos or watermarks are drawn by you (captions are added afterwards). No lettering anywhere: not on hangers, bags, clothing, signs or walls. {$screens} No children. Smooth, clean transitions between scenes. One presenter only — the same person from the first frame to the last.
TXT;
    }
}
