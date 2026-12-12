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
 *   talking    the presenter TALKS TO THE CAMERA, lip-synced, like a creator on her phone — the
 *              reels' other engines only (one pass), and only with an approved stylist's face
 *   presenter  a real-looking presenter (the shop's approved stylist when there
 *              is one) shows and gestures while a NARRATOR speaks the script;
 *              they don't lip-sync, which the video model can't do reliably.
 *   cartoon    a bright, friendly 2D/3D animated explainer, same narration.
 *   website    the shop's OWN screenshots (staff upload them) shown on a phone
 *              or laptop, scrolled and tapped, same narration. The model can blur
 *              or redraw small text, so the page says to check it.
 *
 * Paid like a reel (about 7 cents a second, made in the background) and budgeted against the
 * agents' monthly cap. Up to 30 s: Google makes at most 15 s at once and adds at most 10 at a
 * time, so a longer video is made in PARTS joined at scene ends (a 30-second one is three:
 * 0–15 · 15–23 · 23–30). Each part is kept the moment it is back, so a refused later part
 * still leaves a video. Never
 * made by surprise: only when a person presses Create.
 */
class TutorialVideos
{
    public const FOLDER = 'agents/tutorials';
    public const FORMATS = ['portrait' => '9:16', 'landscape' => '16:9'];
    public const STYLES = ['presenter', 'talking', 'cartoon', 'website'];
    public const MAX_SECONDS = 30;
    /** Google: the first part, and each part added to it. */
    public const FIRST_PART = 15;
    public const NEXT_PART = 10;
    public const MAX_PARTS = 3;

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
     * Where the video is joined: the second each part ENDS at, e.g. [15, 23, 30]. Google makes up to
     * 15 s and adds up to 10 at a time, and a join must fall where a SCENE ENDS — a line split
     * across a join would be said twice or cut off. Null when the scenes leave no such place.
     *
     * @return list<int>|null
     */
    public static function parts(array $tutorial): ?array
    {
        $total = self::seconds($tutorial);
        $ends = collect($tutorial['scenes'] ?? [])->pluck('to')->map(fn ($x) => (int) $x)->unique()->sort()->values();
        $out = [];
        $at = 0;
        $room = self::FIRST_PART;
        while ($total - $at > $room) {
            // The latest scene end this part can reach — and at least 4 s long, the shortest clip.
            $next = $ends->filter(fn ($e) => $e >= $at + 4 && $e <= $at + $room && $e < $total)->max();
            if (! $next || count($out) + 1 >= self::MAX_PARTS) return null;
            $out[] = $next;
            $at = $next;
            $room = self::NEXT_PART;
        }
        $out[] = $total;

        return $out;
    }

    /** [the first part's length, the rest] — null when it can't be joined. */
    public static function split(array $tutorial): ?array
    {
        $parts = self::parts($tutorial);

        return $parts ? [$parts[0], self::seconds($tutorial) - $parts[0]] : null;
    }

    /** Why this script's narration would NOT be said in time — null when every line fits. */
    public static function timingProblem(array $tutorial, bool $onePass = false): ?string
    {
        $total = self::seconds($tutorial);
        $parts = $onePass ? [$total] : self::parts($tutorial);
        if (! $parts) return 'A video over ' . self::FIRST_PART . ' seconds is made in parts — the first up to ' . self::FIRST_PART . ' seconds, each one after it up to ' . self::NEXT_PART . ', ' . self::MAX_PARTS . ' at most — and a part has to end where a scene ends. Move a scene\'s end (for 30 seconds: scenes ending at 15 and 23), so no line is split across a join.';
        foreach (array_values((array) $tutorial['scenes']) as $n => $s) {
            $words = Speech::words((string) ($s['voice'] ?? ''));
            $room = (int) floor(((int) $s['to'] - (int) $s['from']) * Speech::WORDS_PER_SECOND) + 1;
            if ($words > $room) return 'Scene ' . ($n + 1) . " ({$s['from']}–{$s['to']}s) says {$words} words, but it has room for about {$room}. Shorten it or give the scene more seconds.";
        }
        $from = 0;
        foreach ($parts as $n => $to) {
            $spans[] = [$from, $to, $n === 0 ? Speech::LEAD : 0.3];
            $from = $to;
        }
        foreach ($spans as [$from, $to, $lead]) {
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
     * Who can present one: the approved stylists (see Personas — invented people, or an AI-made
     * model the owner uploaded; never a real person).
     *
     * @return list<array{id: string, name: string, gender: string, portrait: string}>
     */
    public static function presenters(): array
    {
        return Personas::active()->sortBy('name')->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) $p->name, 'gender' => (string) ($p->gender ?? 'woman'), 'portrait' => (string) $p->portrait_url])->values()->all();
    }

    /**
     * Begin one video. $screenshots are our own stored image addresses (website style).
     *
     * @return string the new video's id
     */
    public static function start(array $tutorial, string $format, string $style, array $screenshots = [], string $engine = 'google', ?string $presenterId = null): string
    {
        if (! isset(self::FORMATS[$format]) || ! in_array($style, self::STYLES, true) || ! isset(Video::ENGINES[$engine])) throw new \RuntimeException('Choose a format, a style and who makes it.');
        if ($style === 'website' && ! $screenshots) throw new \RuntimeException('The website style is made from screenshots of the shop — add at least one.');
        $fal = $engine !== 'google';
        $talking = $style === 'talking';
        // On-camera speech from a picture is what the one-pass engines do; Google only lip-syncs when
        // extending a clip it made. And she speaks with a face that is an approved stylist's.
        if ($talking && ! $fal) throw new \RuntimeException('Talking to the camera is made by the other engines (MiniMax, Happy Horse, Seedance) — choose one under "Made by". Nothing has been paid for.');
        if ($talking && $presenterId === 'none') throw new \RuntimeException('Talking to the camera needs one of your approved stylists — choose who presents it. Nothing has been paid for.');
        // She is AI: what she SAYS on camera is never a testimonial.
        if ($talking && Guard::testimonial(implode(' ', array_column((array) $tutorial['scenes'], 'voice')))) throw new \RuntimeException('The script has her vouch from experience (buying, wearing or recommending it). The presenter is AI — she can explain the shop, not review it. Change that line. Nothing has been paid for.');
        $cfg = Video::ENGINES[$engine];
        $seconds = self::seconds($tutorial);
        if ($fal && ! \App\Services\AI\Fal::configured()) throw new \RuntimeException("{$cfg['name']} has no key on this server.");
        if ($fal && $seconds > $cfg['max']) throw new \RuntimeException("{$cfg['name']} makes at most {$cfg['max']} seconds and this script is {$seconds}. Shorten the script, or choose another engine. Nothing has been paid for.");
        if ($why = self::timingProblem($tutorial, $fal)) throw new \RuntimeException($why . ' Nothing has been paid for.');
        Agents::requireBudget(self::estimate($tutorial, $engine) + 0.05);

        $refs = [];
        foreach (array_slice($screenshots, 0, 4) as $url) if ($r = Media::asReference($url)) $refs[] = $r;
        if ($style === 'presenter' || $talking) {
            // The scripts are written with a woman presenter ("she"): a woman stylist first, so the
            // face and the words agree (the first video paired a male stylist with "a woman scrolls…").
            // A person may choose WHO presents it (an approved stylist), or nobody in particular
            // ('none': the model invents a presenter); with no choice, the stylists take turns.
            if ($presenterId === 'none') {
                $p = null;
            } elseif ($presenterId) {
                $p = Personas::active()->firstWhere('id', $presenterId);
                if (! $p) throw new \RuntimeException('That stylist is not approved any more — choose another presenter. Nothing has been paid for.');
            } else {
                $p = Personas::active()->sortBy(fn ($x) => [($x->gender ?? 'woman') === 'woman' ? 0 : 1, $x->last_used_at?->timestamp ?? 0])->first();
            }
            if ($p && ($face = Media::asReference($p->portrait_url))) { $refs[] = $face; $presenter = $p; }
            elseif ($p && $presenterId) throw new \RuntimeException("{$p->name}'s portrait could not be read — choose another presenter. Nothing has been paid for.");
            // Her sheet says who she is; a close-up cut from it (the LAST picture) is what holds the face.
            $described = count($refs);
            if (isset($presenter) && ($closeUp = Personas::faceRef($presenter))) $refs[] = $closeUp;
        }
        // Seedance refuses a real person's picture (it answers "likenesses of real people… cannot be processed").
        if ($engine === 'seedance' && isset($presenter) && $presenter->real) throw new \RuntimeException("Seedance does not accept pictures of real people, and {$presenter->name} is one. Choose another engine under \"Made by\", or another presenter. Nothing has been paid for.");
        if ($talking && ! isset($presenter)) throw new \RuntimeException('Talking to the camera needs an approved stylist to be the face — approve or upload one on the Marketing agents page. Nothing has been paid for.');
        if ($fal) {
            if (! $refs) throw new \RuntimeException("{$cfg['name']} works from a picture: approve a stylist for the presenter style, or use the website style with screenshots. The cartoon style is made by Google only. Nothing has been paid for.");
            // Each engine names its reference pictures its own way; say what each one IS.
            $names = [];
            $described ??= count($refs);
            foreach (array_slice($refs, 0, $described) as $i => $_) {
                $isFace = isset($presenter) && $i === $described - 1;
                $names[] = sprintf($cfg['ref'], $i + 1) . ($isFace ? ' is the presenter: the exact same person, not a lookalike, in every scene (it may be a sheet of several views: take only who the person is from it, never its layout or clothing)' : ' is a real screenshot of the BLESSLUXE website, to be shown exactly as it is');
            }
            $job = \App\Services\AI\Fal::start($cfg['endpoint'], [
                'prompt' => 'THE PICTURES: ' . implode('; ', $names) . ".\n\n" . self::prompt($tutorial, $format, $style, 0, $seconds, $described, $presenter ?? null) . (count($refs) > $described ? Personas::faceNote(sprintf($cfg['ref'], count($refs))) : ''),
                $cfg['images'] => array_map(fn ($r) => "data:{$r['mime']};base64,{$r['base64']}", $refs),
                'resolution' => $cfg['resolution'], 'aspect_ratio' => self::FORMATS[$format],
                'duration' => $cfg['duration'] === 'string' ? (string) $seconds : $seconds,
            ]);
            $id = (string) Str::ulid();
            DB::table('tutorial_videos')->insert([
                'id' => $id, 'tutorial_id' => $tutorial['id'], 'format' => $format, 'style' => $style, 'status' => 'making', 'job' => 'fal:' . $job['id'],
                'engine' => $engine, 'fal_job' => json_encode($job), 'stage' => 2, 'seconds' => $seconds, 'first' => $seconds, 'presenter' => isset($presenter) ? $presenter->name : null,
                'screenshots' => $screenshots ? json_encode(array_values($screenshots)) : null, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }
        $cuts = self::parts($tutorial);
        $first = $cuts[0];

        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        try {
            $job = (new GeminiService())->startVideo($refs, self::prompt($tutorial, $format, $style, 0, $first, $described ?? count($refs), $presenter ?? null) . (count($refs) > ($described ?? count($refs)) ? Personas::faceNote('The last reference image') : ''), $first, self::FORMATS[$format]);
        } finally {
            GeminiService::$usageContext = [];
        }
        $id = (string) Str::ulid();
        DB::table('tutorial_videos')->insert([
            'id' => $id, 'tutorial_id' => $tutorial['id'], 'format' => $format, 'style' => $style, 'status' => 'making', 'job' => $job,
            'stage' => 1, 'seconds' => $seconds, 'first' => $first, 'cuts' => json_encode($cuts), 'presenter' => isset($presenter) ? $presenter->name : null, 'screenshots' => $screenshots ? json_encode(array_values($screenshots)) : null,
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
            // The part just asked after ends at $made; the one after it (if any) runs to $next.
            $cuts = array_values(array_map('intval', (array) json_decode((string) ($v->cuts ?? ''), true))) ?: array_values(array_unique([(int) ($v->first ?? min(15, (int) $v->seconds)), (int) $v->seconds]));
            $stage = max(1, (int) $v->stage);
            $made = $cuts[$stage - 1] ?? (int) $v->seconds;
            $next = $cuts[$stage] ?? null;
            $more = $next ? max(0, min(self::NEXT_PART, $next - $made)) : 0;
            $before = $stage > 1 ? $cuts[$stage - 2] : 0;      // what is already kept if this part fails

            if ($r['status'] === 'ready') {
                if ($v->url) Media::delete($v->url);
                $url = Media::put(self::FOLDER, 'mp4', $r['bytes']);
                $cost = (float) $v->cost + (float) $r['cost'];
                if ($more > 0 && $tutorial) {
                    // What is made so far is kept now, so a refused next part still leaves a video.
                    try {
                        Agents::requireBudget(GeminiService::videoEstimate($more) + 0.02);
                        $job = (new GeminiService())->extendVideo($v->job, self::prompt($tutorial, $v->format, $v->style, $made, $next, 0, null, true), $more, [], '720p', self::FORMATS[$v->format]);
                        $save(['url' => $url, 'cost' => $cost, 'job' => $job, 'stage' => $stage + 1]);
                    } catch (\Throwable $e) {
                        $save(['url' => $url, 'cost' => $cost, 'job' => null, 'status' => 'ready', 'error' => 'The first ' . $made . ' seconds were made; the rest could not be: ' . Str::limit($e->getMessage(), 150)]);
                    }
                } else {
                    $save(['url' => $url, 'cost' => $cost, 'job' => null, 'status' => 'ready', 'error' => null]);
                }
            } elseif ($r['status'] === 'failed') {
                $v->url
                    ? $save(['job' => null, 'status' => 'ready', 'error' => 'The rest could not be made, so the video is the first ' . $before . ' seconds.'])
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
        $lines = implode("\n", array_map(fn ($s) => '[' . max(0, (int) $s['from'] - $from) . '-' . (min($to, (int) $s['to']) - $from) . 's] ' . trim($s['visual']) . (trim((string) ($s['voice'] ?? '')) !== '' && (int) $s['from'] >= $from ? ' (' . ($style === 'talking' ? 'she says' : 'narration') . ': "' . \App\Services\AI\AiConfig::spoken(trim($s['voice'])) . '")' : ''), $scenes));
        // Only lines whose scene STARTS in this part are said here, so nothing is said twice.
        $voice = self::voiceOf($t, $from, $to);
        $pacing = $voice !== '' ? ' ' . Speech::pacing($voice, $to - $from, $continuing ? 0.3 : Speech::LEAD) . ' Each line is said during its own scene.' : '';
        $shape = $format === 'portrait' ? 'Vertical 9:16, framed for a phone screen (Reels, TikTok, Shorts).' : 'Landscape 16:9, framed for YouTube, with room on both sides.';
        $their = ($presenter->gender ?? 'woman') === 'man' ? 'his' : 'her';
        $look = match ($style) {
            'talking' => "A 100% photorealistic creator video, filmed the way a real person films herself for followers: selfie-style on the phone's front camera at arm's length or propped up (the phone that is filming is never seen), handheld, natural daylight, at home or in a bright boutique. The presenter is the person in the reference portrait — the exact same person, not a lookalike, the same face, skin tone, hair and build in every shot; the reference may be a sheet of several views: take ONLY who the person is from it, never its layout, text or clothing. Wherever the scenes say \"a woman\", \"she\", \"a man\" or \"he\", it means THIS presenter. THE PRESENTER SPEAKS EVERY LINE TO THE CAMERA: looking straight into the lens, face and mouth fully visible, {$their} lips moving in perfect sync with the words, with real expressions and small natural gestures — never stiff, never posed. When a scene cuts away to something else (a screen, a hand, a parcel), the same voice simply carries on over it and the video comes back to {$their} face.",
            'cartoon' => 'A bright, friendly, premium 2D/3D animated explainer in a clean modern style — rounded shapes, soft shadows, smooth motion — in the brand colours gold, cream and black, with warm Zimbabwean characters (adults only). Playful, clear and easy to follow.',
            'website' => 'A clean, modern product-demo look: the reference screenshots are the BLESSLUXE website, shown on a phone screen held in a hand (portrait) or a laptop on a tidy desk (landscape) in soft daylight. Scroll and tap through them smoothly, zooming gently into the part being explained. Keep the screenshots exactly as they are — do not invent new screens, buttons or words.',
            default => 'A 100% photorealistic, warm, premium brand film: a friendly, stylish Zimbabwean presenter' . ($presenter ? ' — the person in the reference portrait, the same face throughout; wherever the scenes say "a woman", "she", "a man" or "he", it means THIS presenter —' : '') . ' in a bright, elegant boutique or studio, explaining with natural gestures, holding a phone, pointing, smiling at the camera. Soft cinematic light, smooth camera moves, shallow depth of field. The presenter does NOT speak on camera — their lips do not move; the voice is a narrator.',
        };
        // A built-in script may ask for its own music (a GENRE, never a song) and for no dead air between lines.
        $own = Tutorials::DEFINITIONS[$t['key'] ?? ''] ?? [];
        $music = trim((string) ($own['music'] ?? ''));
        $quiet = $music !== '' ? "Under it, {$music}, clearly heard but always below the voice. An original instrumental in that style — never an existing song." : 'Under it only the quiet of the room, or very low, light instrumental music.';
        $bed = $music !== '' ? "Under it, {$music}, clearly heard but always below the voice. An original instrumental in that style — never an existing song." : 'Under it, light, upbeat, modern instrumental music at a low level.';
        if ($voice !== '' && ! empty($own['tight'])) $pacing .= ' NO DEAD AIR: each line follows the one before after no more than a breath, and there is never a shot held in silence — the voice or the music always carries the picture.';
        $sound = $voice !== '' && $style === 'talking'
            ? "SOUND: ONE voice — the presenter's own, the person on screen, the same from the first second to the last — talking the way a creator talks to followers, with a soft Southern African English accent: lively, warm, a smile in the voice, real ups and downs. Not an announcer, never flat or robotic. The first line lands hard, like stopping a friend in the street; a beat after a question; the last line bright and inviting. The words are exactly: \"" . \App\Services\AI\AiConfig::spoken($voice) . "\"{$pacing} " . \App\Services\AI\AiConfig::SAY_NAME . " {$quiet} No other voices, no singing."
            : ($voice !== ''
            ? "SOUND: ONE voice, the same from the first second to the last — a young Zimbabwean woman talking the way she would to a friend, with a soft Southern African English accent: lively, warm, a smile in her voice, real ups and downs. NOT an announcer, not a read-out list, never flat or robotic. She lands the first line hard, like she has just stopped you in the street; she pauses for a beat after a question; she leans on the one word that matters in each line; the last line is bright and inviting. She says: \"" . \App\Services\AI\AiConfig::spoken($voice) . "\"{$pacing} " . \App\Services\AI\AiConfig::SAY_NAME . " {$bed} No other voices, no singing."
            : ($music !== '' ? "SOUND: {$music} continues — an original instrumental, never an existing song. No voices." : 'SOUND: the same light, upbeat instrumental music continues. No voices.'));
        // Made-up apps with garbled words were the most visible fault of the first video: unless the
        // screens ARE the point (website style, from real screenshots), a screen shows no writing.
        $screens = $style === 'website' ? '' : 'Any phone or laptop screen shows only a soft blur of gold and cream shapes — never readable words, numbers, buttons or logos.';
        $open = $continuing
            ? 'Continue this video seamlessly from its last frame, in exactly the same style, setting and look.'
            : 'A short, high-quality tutorial advert for BLESSLUXE, a fashion shop in Zimbabwe, that explains one thing clearly. ' . ($t['hook'] ? 'THE FIRST TWO SECONDS MUST STOP A THUMB: it opens mid-action on the first scene\'s moment — a face or a hand close to the lens, a sudden gesture, direct eye contact — with no slow establishing shot, no fade-in, no title. Then it keeps moving: a new angle or action every few seconds, handheld energy, real expressions.' : '');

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
