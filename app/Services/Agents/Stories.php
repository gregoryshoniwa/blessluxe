<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\AI\GeminiService;
use App\Services\Media;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A STORY for a draft: its picture, full-screen, for Facebook and Instagram Stories
 * (gone after 24 hours) — as the picture itself (free), or as a short clip of the
 * picture gently moving WITH MUSIC.
 *
 * Why the music is a clip: Meta's API cannot add a song to a story (the music sticker
 * is only in its own apps), so a story "with music" has to be a video whose sound is
 * already in it. The video model makes its own instrumental — never a real song, never
 * a voice — so there is nothing to license.
 *
 *  - Never by surprise: a person presses "Make a story clip" (the price is on the
 *    button), or the owner ticks one for every daily draft (`settings.stories`).
 *  - Paid from the agents' budget like every other call, logged when collected.
 *  - No clips of children's pieces, as for reels.
 *  - Nothing checks the clip or its sound: the page says to watch it before posting.
 *  - A story has no caption and no link, so nothing is written for it; it is posted by
 *    Publisher::story, which checks the draft is still buyable.
 */
class Stories
{
    public const FOLDER = 'agents/stories';
    public const SECONDS = 6;

    /** The kinds of music a person can choose. Instrumental only; a genre, never an artist or a song. */
    public const MUSIC = [
        'afro'     => ['name' => 'Afro-pop', 'sound' => 'a warm, modern Afro-pop instrumental: bright guitar, soft log-drum bounce, light percussion'],
        'amapiano' => ['name' => 'Amapiano', 'sound' => 'a smooth amapiano instrumental: deep log-drum bass, airy keys, gentle shakers, unhurried'],
        'soft'     => ['name' => 'Soft & elegant', 'sound' => 'a soft, elegant instrumental: warm piano and light strings, slow and luxurious'],
        'upbeat'   => ['name' => 'Upbeat', 'sound' => 'an upbeat, feel-good pop instrumental: claps, bright synths, a confident fashion-show energy'],
    ];

    public static function estimate(): float
    {
        return GeminiService::videoEstimate(self::SECONDS);
    }

    /** Begin a story clip for this draft. Throws with a reason a person can read. */
    public static function start(ContentItem $item, string $music = 'afro'): void
    {
        if (! isset(self::MUSIC[$music])) $music = 'afro';
        if (! Agents::settings()['enabled']) throw new \RuntimeException('The agents are switched off.');
        if (! in_array($item->status, ['review', 'flagged', 'approved', 'posted'], true)) throw new \RuntimeException('Only a finished draft can have a story.');
        if ($item->story_status === 'making') return;
        $department = Str::lower((string) ($item->facts['department'] ?? ''));
        if (Str::contains($department, ['child', 'kid', 'girl', 'boy', 'baby'])) throw new \RuntimeException('Clips aren\'t made for children\'s pieces — post the picture as the story instead.');
        $picture = Media::asReference($item->image_url);
        if (! $picture) throw new \RuntimeException('This draft has no picture to make a story from.');
        $refs = [$picture];
        if ($item->image_ai && $item->source_image_url && ($product = Media::asReference($item->source_image_url))) $refs[] = $product;

        Agents::requireBudget(self::estimate() + 0.05);
        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        try {
            $job = (new GeminiService())->startVideo($refs, self::prompt($item, $music, count($refs) > 1), self::SECONDS);
        } finally {
            GeminiService::$usageContext = [];
        }
        if ($item->story_url) Media::delete($item->story_url);
        $item->forceFill(['story_job' => $job, 'story_status' => 'making', 'story_url' => null, 'story_music' => $music, 'story_error' => null])->save();
    }

    /** Is it there yet? Kept the moment it is, and paid for once (a lock: two polls can't collect twice). */
    public static function collect(ContentItem $item): ContentItem
    {
        if ($item->story_status !== 'making' || ! $item->story_job) return $item;
        $lock = Cache::lock('agents-story-' . $item->id, 120);
        if (! $lock->get()) return $item->fresh();
        try {
            $item->refresh();
            if ($item->story_status !== 'making' || ! $item->story_job) return $item;
            GeminiService::$usageContext = ['surface' => Agents::SURFACE];
            $r = (new GeminiService())->videoStatus($item->story_job);
            if ($r['status'] === 'ready') {
                $item->forceFill(['story_url' => Media::put(self::FOLDER, 'mp4', $r['bytes']), 'story_status' => 'ready', 'story_job' => null, 'cost' => $item->cost + (float) ($r['cost'] ?? 0)])->save();
            } elseif ($r['status'] === 'failed') {
                $item->forceFill(['story_status' => 'failed', 'story_job' => null, 'story_error' => Str::limit((string) ($r['error'] ?? 'The story clip could not be made.'), 300)])->save();
            } elseif ($item->updated_at && $item->updated_at->lt(now()->subMinutes(15))) {
                $item->forceFill(['story_status' => 'failed', 'story_job' => null, 'story_error' => 'The story clip took too long and was given up on. Try again.'])->save();
            }
        } catch (\Throwable $e) {
            Log::warning('[agents] could not collect a story clip', ['item' => $item->id, 'error' => $e->getMessage()]);
        } finally {
            GeminiService::$usageContext = [];
            $lock->release();
        }

        return $item;
    }

    /** Throw the clip away (the picture changed, the draft was turned down, or the picture is wanted instead). */
    public static function discard(ContentItem $item): void
    {
        if ($item->story_url) Media::delete($item->story_url);
        $item->forceFill(['story_url' => null, 'story_status' => null, 'story_job' => null, 'story_error' => null])->save();
    }

    public static function prompt(ContentItem $item, string $music, bool $hasProduct): string
    {
        $facts = (array) $item->facts;
        $garment = trim((string) ($facts['title'] ?? 'the garment'));
        $sound = self::MUSIC[$music]['sound'] ?? self::MUSIC['afro']['sound'];
        $product = $hasProduct ? "\nThe second reference image is the product photograph of {$garment}: the garment in the clip must match it in every detail." : '';
        $seconds = self::SECONDS;

        return <<<TXT
A {$seconds}-second vertical 9:16 STORY for a fashion shop's social media: the first reference image brought gently to life. It is the opening frame and the whole clip stays in that same place, light and framing.{$product}

MOTION — small, calm and real, like a living photograph: a slow, smooth push-in of the camera; the person breathes, shifts their weight slightly, turns a little toward the camera and gives a small natural smile; the fabric moves softly as they do. No walking away, no change of outfit, no new people, no cuts.

KEEP EXACTLY: the same person (face, hair, skin tone, body) and the same garment — its colour, print, cut and length do not change or get redesigned. 100% photorealistic.

SOUND: music only — {$sound}. Pleasant and polished from the first second, easing out at the end. NO voice, NO singing, NO speech, NO sound effects.

No text, captions, logos, stickers or watermarks anywhere in the picture.
TXT;
    }
}
