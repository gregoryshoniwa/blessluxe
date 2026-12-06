<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\AI\GeminiService;
use App\Services\Media;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turns a draft's picture into a reel: a short vertical clip of the same
 * person in the same piece, moving a little. Made by Google's video model
 * from the draft's own picture, so it opens on the frame the owner has
 * already seen.
 *
 * A clip takes about a minute and costs real money (about 7 cents a second),
 * so it is never made by surprise: a person presses "Make a reel", or the
 * owner has switched on a reel for every daily draft. It is made in the
 * background — `start()` hands back at once and `collect()` is asked until it
 * is there (the admin page polls; the daily command waits in-process).
 *
 * The same rules as the Studio: the garment must stay the garment (said in
 * the prompt, and the owner compares it before approving — there is no
 * automatic check of a video yet), and no clips of children's pieces.
 */
class Video
{
    public const FOLDER = 'agents/reels';

    public static function estimate(string $mode = 'voiceover', ?ContentItem $item = null): float
    {
        return GeminiService::videoEstimate(self::seconds($mode, $item));
    }

    /**
     * Why this draft's spoken line would NOT be said in time, or null when it fits.
     * Checked before anything is paid for: a line cut off mid-sentence is a wasted reel.
     */
    public static function timingProblem(ContentItem $item, string $mode): ?string
    {
        if ($mode === 'influencer') {
            $talk = trim((string) $item->reel_talk);
            $room = Speech::room(10);

            return Speech::words($talk) > $room ? Speech::tooLong('What she says to camera', $talk, $room, 'her part (at most 10 seconds, the longest Google adds)') : null;
        }
        $line = trim((string) $item->reel_script);
        if (! Agents::settings()['reel_voice'] || $line === '') return null;
        $first = min(15, Agents::settings()['reel_seconds']);
        $room = Speech::room($first);

        return Speech::words($line) > $room ? Speech::tooLong('The voice-over', $line, $room, "a {$first}-second clip" . ($first < 15 ? ' (or make reels longer in the settings)' : '')) : null;
    }

    /** How long a reel of this kind runs: an influencer reel is the try-on plus her talking (as long as her line needs, ≤ 10 s). */
    public static function seconds(string $mode = 'voiceover', ?ContentItem $item = null): int
    {
        $s = Agents::settings()['reel_seconds'];
        if ($mode !== 'influencer') return $s;
        $talk = $item && trim((string) $item->reel_talk) !== '' ? Speech::needs((string) $item->reel_talk, 4, 10) : 8;

        return max(6, min(15, $s - $talk)) + $talk;
    }

    public const MODES = ['voiceover', 'influencer'];

    /**
     * Begin a clip for this draft. Throws with a reason a person can read.
     *   voiceover   a try-on with a narrator over music.
     *   influencer  she tries it on (part one), then talks to her phone's camera (part two —
     *               the video model only does on-camera speech when it CONTINUES a clip it made).
     */
    public static function start(ContentItem $item, string $mode = 'voiceover'): void
    {
        if (! Agents::settings()['enabled']) throw new \RuntimeException('The agents are switched off.');
        if (! in_array($item->status, ['review', 'flagged', 'approved'], true)) throw new \RuntimeException('Only a finished draft can have a reel.');
        if ($item->video_status === 'making') return;
        if (! in_array($mode, self::MODES, true)) $mode = 'voiceover';
        if ($mode === 'influencer' && trim((string) $item->reel_talk) === '') throw new \RuntimeException('This draft has no line for her to say — write one under "What she says to camera" first.');
        if ($why = self::timingProblem($item, $mode)) throw new \RuntimeException($why);
        $department = Str::lower((string) ($item->facts['department'] ?? ''));
        if (Str::contains($department, ['child', 'kid', 'girl', 'boy', 'baby'])) throw new \RuntimeException('Reels aren\'t made for children\'s pieces.');
        $picture = Media::asReference($item->image_url);
        if (! $picture) throw new \RuntimeException('This draft has no picture to make a reel from.');
        // More to work from than the opening frame (the model takes up to six): the product's own photo,
        // so the garment stays the garment as it moves, and the stylist's approved face.
        $refs = [$picture];
        if ($item->image_ai && $item->source_image_url && ($product = Media::asReference($item->source_image_url))) $refs[] = $product;
        $persona = Personas::of($item);
        if ($persona?->portrait_url && ($face = Media::asReference($persona->portrait_url))) $refs[] = $face;

        Agents::requireBudget(self::estimate($mode, $item) + 0.05);
        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        try {
            // The shot-by-shot plan first (one text call, and the day's trends), then the first part of the clip.
            $plan = self::plan($item, $mode);
            $item->reel_plan = $plan + ['stage' => 1];                         // the prompt reads the plan from the draft
            $job = (new GeminiService())->startVideo($refs, self::prompt($item, count($refs), $persona), $plan['first']);
            $item->reel_plan = $plan + ['stage' => 1, 'job_1' => $job];
            $item->cost = (float) $item->cost + (float) ($plan['cost'] ?? 0);   // the plan's text call (0 when the kept plan is reused)
        } finally {
            GeminiService::$usageContext = [];
        }
        if ($item->video_url) Media::delete($item->video_url);
        $item->forceFill(['video_job' => $job, 'video_status' => 'making', 'video_url' => null, 'video_error' => null])->save();
    }

    /**
     * The reel's plan: an idea, a music style, and shots with their seconds, written
     * from the piece's facts and today's Zimbabwe trends. Kept on the draft, so a
     * remake uses the same idea until a person asks for a new one. A reel longer
     * than 15 s is planned in two parts: `first` seconds, then `more` seconds.
     *
     * @return array{concept: string, music: string, shots: list<array{from:int,to:int,shot:string}>, seconds: int, first: int, more: int, trends: bool, cost: float}
     */
    public static function plan(ContentItem $item, string $mode = 'voiceover'): array
    {
        $seconds = Agents::settings()['reel_seconds'];
        if ($mode === 'influencer') {
            // The talking part is the continuation, as long as her line takes to say (4–10 s).
            $more = Speech::needs((string) $item->reel_talk, 4, 10);
            $first = max(6, min(15, $seconds - $more));
        } else {
            $first = min(15, $seconds);
            $more = $seconds > 15 ? max(3, min(10, $seconds - 15)) : 0;
        }
        $kept = (array) ($item->reel_plan ?? []);
        if (! empty($kept['shots']) && ($kept['seconds'] ?? 0) === $first + $more && ($kept['mode'] ?? 'voiceover') === $mode) return array_intersect_key($kept, array_flip(['concept', 'music', 'shots', 'seconds', 'first', 'more', 'trends', 'cost', 'mode'])) + ['cost' => 0.0];

        $trends = Trends::today();
        $facts = collect($item->facts)->only(['title', 'type', 'department', 'kind', 'description', 'delivery', 'sizes'])->all();
        $total = $first + $more;
        [$a, $cost] = Agents::ask(
            'You direct short vertical fashion videos for BLESSLUXE, a boutique in Zimbabwe. A video is ONE person wearing ONE real garment that customers will buy, so the garment must always be clearly visible and must never change. You write a shot-by-shot plan a video model will follow.',
            "THE PIECE: " . json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "
THE OPENING FRAME: a photograph of the person wearing it" . ($item->image_brief ? " — {$item->image_brief}" : '') . '. The video starts on that frame and stays in that setting.'
            . ($trends ? "
WHAT IS TRENDING IN ZIMBABWE THIS WEEK (use one or two that suit this piece; never name people, songs or brands):
- " . implode("
- ", $trends) : '')
            . "

Write a plan for a {$total}-second vertical video: 3 to 5 shots covering 0 to {$total} seconds with no gaps, each a try-on moment — a confident walk, a turn to show the side and back, a close look at the fabric and details, a final pose — in the style of what is trending, with the camera move for each. "
            . ($more ? "The first {$first} seconds are made first and the rest is added on, so make the shot at {$first}s a natural continuation. " : '')
            . 'Return JSON only: {"concept": "one sentence: the idea of the video", "music": "the music style in a few words (a genre and mood, never a song or artist)", "shots": [{"from": 0, "to": 4, "shot": "what happens and the camera move, one sentence"}]}',
            ['temperature' => 0.9, 'max_output_tokens' => 1200],
        );

        $shots = [];
        foreach ((array) ($a['shots'] ?? []) as $sh) {
            $from = max(0, min($total, (int) ($sh['from'] ?? 0)));
            $to = max($from + 1, min($total, (int) ($sh['to'] ?? 0)));
            $text = Str::limit(trim(strip_tags((string) ($sh['shot'] ?? ''))), 300, '…');
            if ($text !== '') $shots[] = ['from' => $from, 'to' => $to, 'shot' => $text];
        }

        return [
            'concept' => Str::limit(trim(strip_tags((string) ($a['concept'] ?? ''))), 300, '…'),
            'music' => Str::limit(trim(strip_tags((string) ($a['music'] ?? ''))), 120, '…') ?: 'soft, modern, upbeat instrumental',
            'shots' => array_slice($shots, 0, 6), 'seconds' => $total, 'first' => $first, 'more' => $more, 'trends' => (bool) $trends, 'cost' => $cost, 'mode' => $mode,
        ];
    }

    /**
     * Ask after a clip that is being made, and keep it when it is there. Safe to
     * call from two places at once: only one of them collects (and pays the
     * ledger entry) — the other just reads what is already saved.
     */
    public static function collect(ContentItem $item): ContentItem
    {
        if ($item->video_status !== 'making' || ! $item->video_job) return $item;

        $lock = Cache::lock('agents-reel-' . $item->id, 170);
        if (! $lock->get()) return $item->fresh();
        try {
            $item->refresh();
            if ($item->video_status !== 'making' || ! $item->video_job) return $item;

            GeminiService::$usageContext = ['surface' => Agents::SURFACE];
            $r = (new GeminiService())->videoStatus($item->video_job);
            $plan = (array) ($item->reel_plan ?? []);
            $wantsMore = ($plan['stage'] ?? 1) === 1 && (int) ($plan['more'] ?? 0) > 0;
            if ($r['status'] === 'ready' && $wantsMore) {
                // The first part is kept at once, so a failed longer part still leaves a reel.
                if ($item->video_url) Media::delete($item->video_url);
                $item->forceFill(['video_url' => Media::put(self::FOLDER, 'mp4', $r['bytes']), 'cost' => $item->cost + (float) $r['cost']]);
                try {
                    Agents::requireBudget(GeminiService::videoEstimate((int) $plan['more']) + 0.02);
                    $next = (new GeminiService())->extendVideo((string) $item->video_job, self::extensionPrompt($item), (int) $plan['more'], array_values(array_filter([Media::asReference($item->source_image_url)])));
                    $item->forceFill(['video_job' => $next, 'reel_plan' => ['stage' => 2, 'job_2' => $next] + $plan])->save();
                } catch (\Throwable $e) {
                    Log::info('[agents] the longer part of a reel was not made', ['item' => $item->id, 'why' => $e->getMessage()]);
                    $item->forceFill(['video_status' => 'ready', 'video_job' => null, 'reel_plan' => ['stage' => 2] + $plan,
                        'video_error' => 'The first ' . (int) ($plan['first'] ?? 15) . ' seconds were made; the longer part could not be: ' . Str::limit($e->getMessage(), 150)])->save();
                }
            } elseif ($r['status'] === 'ready') {
                // Google returns the whole, longer clip on the second part: it replaces the first.
                if ($item->video_url) Media::delete($item->video_url);
                $item->forceFill([
                    'video_url' => Media::put(self::FOLDER, 'mp4', $r['bytes']), 'video_status' => 'ready', 'video_job' => null,
                    'cost' => $item->cost + (float) $r['cost'], 'video_error' => null,
                ])->save();
            } elseif ($r['status'] === 'failed' && ($plan['stage'] ?? 1) === 2 && $item->video_url) {
                // The longer part failed, but the first part is there: keep it.
                $item->forceFill(['video_status' => 'ready', 'video_job' => null, 'video_error' => 'The longer part could not be made, so the reel is the first ' . (int) ($plan['first'] ?? 15) . ' seconds.'])->save();
            } elseif ($r['status'] === 'failed') {
                $item->forceFill(['video_status' => 'failed', 'video_job' => null, 'video_error' => Str::limit((string) ($r['error'] ?? 'The reel could not be made.'), 300)])->save();
            } elseif ($item->updated_at && $item->updated_at->lt(now()->subMinutes(15))) {
                // Google has had a quarter of an hour: it is not coming.
                $item->forceFill(['video_status' => 'failed', 'video_job' => null, 'video_error' => 'The reel took too long and was given up on. Try again.'])->save();
            }
        } catch (\Throwable $e) {
            Log::warning('[agents] could not collect a reel', ['item' => $item->id, 'error' => $e->getMessage()]);
        } finally {
            GeminiService::$usageContext = [];
            $lock->release();
        }

        return $item;
    }

    /** Throw the clip away (the draft was turned down, or it is being remade). */
    public static function discard(ContentItem $item): void
    {
        if ($item->video_url) Media::delete($item->video_url);
        $plan = (array) ($item->reel_plan ?? []);
        unset($plan['stage'], $plan['job_1'], $plan['job_2']);
        $item->forceFill(['video_url' => null, 'video_status' => null, 'video_job' => null, 'video_error' => null, 'reel_plan' => $plan ?: null])->save();
    }

    /**
     * A try-on clip: the person in the piece, moving so the garment can be judged
     * from more than one side, with music and — when switched on — a voice-over
     * speaking the draft's reel line (checked by the Guard like any other text).
     */
    public static function prompt(ContentItem $item, int $images = 1, ?\App\Models\Persona $persona = null): string
    {
        $scene = $item->image_brief ? "The setting stays the one in the opening frame: {$item->image_brief}" : 'The setting stays the one in the opening frame.';
        $plan = (array) ($item->reel_plan ?? []);
        $first = (int) ($plan['first'] ?? Agents::settings()['reel_seconds']);
        $shots = array_values(array_filter((array) ($plan['shots'] ?? []), fn ($sh) => ($sh['from'] ?? 0) < $first));
        $roles = 'The FIRST image is the opening frame of the video.';
        if ($images >= 2) $roles .= ' The SECOND image is the product photograph: it shows the exact garment, and the garment in the video must match it in every detail.';
        if ($images >= 3) $roles .= ' The THIRD image shows the same person: keep exactly that face, hair, skin tone and build throughout.';
        $voiceOf = $persona?->gender === 'man' ? 'male' : 'female';
        $line = trim((string) $item->reel_script);
        $music = trim((string) ($plan['music'] ?? '')) ?: 'soft, modern, upbeat instrumental';
        $influencer = ($plan['mode'] ?? 'voiceover') === 'influencer';
        $sound = ! $influencer && Agents::settings()['reel_voice'] && $line !== ''
            ? "SOUND: a warm, confident, natural-sounding {$voiceOf} voice-over with a soft Southern African English accent — a narrator, not the person on screen, whose lips do not move — says clearly, once: \"" . \App\Services\AI\AiConfig::spoken($line) . "\" " . Speech::pacing($line, $first) . ' ' . \App\Services\AI\AiConfig::SAY_NAME . " Under it, {$music} instrumental music at a low level. No other voices, no singing, no sound effects."
            : "SOUND: {$music} instrumental music only. No dialogue, no voice-over, no singing.";
        $action = $shots
            ? 'THE IDEA: ' . ($plan['concept'] ?? 'a confident try-on') . "\n\nTHE SHOTS (a real try-on, so the viewer can judge the cut, the fit and how the fabric moves):\n" . implode("\n", array_map(fn ($sh) => '[' . (int) $sh['from'] . '-' . min($first, (int) $sh['to']) . 's] ' . $sh['shot'], $shots))
            : 'THE ACTION: the person stands confidently, then walks two or three slow, graceful steps towards the camera, turns gently to show the garment from the side and the back, and turns back to face the camera with a warm, natural smile — a real try-on, so the viewer can judge the cut, the fit and how the fabric moves and falls. Natural, relaxed movement; real weight and balance; hands relaxed.';
        $continuity = $shots ? 'Smooth cuts between the shots are fine; the same person, garment and setting in every shot.' : 'In a single continuous shot, no scene cuts.';
        if ($influencer) $continuity .= " Filmed like a creator's own iPhone video: natural handheld feel, a mirror shot, the phone sometimes visible in her hand. Nobody speaks in this part.";

        return <<<TXT
A premium, 100% photorealistic fashion try-on video for a luxury boutique's social media, filmed like a high-end fashion campaign and the way Zimbabwean creators are posting right now — indistinguishable from real footage. Vertical 9:16. {$continuity}

{$roles}

{$action}

THE CAMERA: smooth, cinematic movement on a gimbal unless a shot says otherwise; shallow depth of field with the garment and the face in sharp focus; cinematic, soft natural light with a gentle rim light; true-to-life colour and skin tones; 24 frames per second motion, crisp detail.

{$scene}

THE GARMENT MUST STAY EXACTLY AS IN THE PICTURES for the whole video: the same cut and length, colour, fabric, sheen and pattern, every button, seam, pocket, lapel and trim, with natural drape and movement. Do not change, restyle or add to it. The same person throughout, the same face, an adult.

{$sound}

No on-screen text, captions, subtitles, logos or watermarks.
TXT;
    }

    /** The second part of a long reel: carry on from the last frame, following the rest of the plan. */
    private static function extensionPrompt(ContentItem $item): string
    {
        $plan = (array) ($item->reel_plan ?? []);
        $first = (int) ($plan['first'] ?? 15);
        $more = (int) ($plan['more'] ?? 5);
        $shots = array_values(array_filter((array) ($plan['shots'] ?? []), fn ($sh) => ($sh['to'] ?? 0) > $first));
        $lines = $shots ? implode("\n", array_map(fn ($sh) => '[' . max(0, (int) $sh['from'] - $first) . '-' . min($more, (int) $sh['to'] - $first) . 's] ' . $sh['shot'], $shots))
            : "[0-{$more}s] The person finishes the try-on: a last slow turn to show the back of the garment, then a confident final pose facing the camera with a warm smile.";
        $music = trim((string) ($plan['music'] ?? '')) ?: 'soft, modern, upbeat instrumental';

        // Influencer: she turns to her phone and TALKS — the one place the model makes on-camera speech.
        if (($plan['mode'] ?? '') === 'influencer') {
            $talk = trim((string) $item->reel_talk);
            $persona = Personas::of($item);
            $voice = $persona?->gender === 'man' ? 'his' : 'her';
            $sayName = \App\Services\AI\AiConfig::SAY_NAME;
            $pacing = Speech::pacing($talk, $more, 0.3);
            $spokenTalk = \App\Services\AI\AiConfig::spoken($talk);

            return <<<TXT
Continue this video seamlessly from its last frame, for {$more} more seconds: the same person, wearing the same garment, in the same place and light. The reference image is the product photograph — the garment must stay EXACTLY as it is.

[0-{$more}s] One shot, filmed as a selfie video on an iPhone's front camera held at arm's length: the person looks straight into the camera and talks to followers with natural, warm energy — smiling, small gestures, glancing down at the garment and back up. {$voice} lips move in perfect sync with the words. Photorealistic, natural skin, natural light.

SPEECH: the person on screen says, clearly and naturally, in a warm Southern African English accent, exactly: "{$spokenTalk}"
{$pacing}
{$sayName}
Under it, the same {$music} music, very low. No other voices.

No on-screen text, captions, subtitles, logos or watermarks.
TXT;
        }

        return <<<TXT
Continue this video seamlessly from its last frame, for {$more} more seconds — the same person, the same garment, the same setting and light. The reference image is the product photograph: the garment must stay EXACTLY as it is, every detail, with natural movement.

{$lines}

SOUND: the same {$music} instrumental music continues. No new voices, no dialogue, no singing.

No on-screen text, captions, subtitles, logos or watermarks.
TXT;
    }
}
