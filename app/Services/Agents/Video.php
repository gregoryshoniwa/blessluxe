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

    public static function estimate(): float
    {
        return GeminiService::videoEstimate(Agents::settings()['reel_seconds']);
    }

    /** Begin a clip for this draft. Throws with a reason a person can read. */
    public static function start(ContentItem $item): void
    {
        if (! Agents::settings()['enabled']) throw new \RuntimeException('The agents are switched off.');
        if (! in_array($item->status, ['review', 'flagged', 'approved'], true)) throw new \RuntimeException('Only a finished draft can have a reel.');
        if ($item->video_status === 'making') return;
        $department = Str::lower((string) ($item->facts['department'] ?? ''));
        if (Str::contains($department, ['child', 'kid', 'girl', 'boy', 'baby'])) throw new \RuntimeException('Reels aren\'t made for children\'s pieces.');
        $picture = Media::asReference($item->image_url);
        if (! $picture) throw new \RuntimeException('This draft has no picture to make a reel from.');

        Agents::requireBudget(self::estimate() + 0.05);
        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        try {
            $job = (new GeminiService())->startVideo([$picture], self::prompt($item), Agents::settings()['reel_seconds']);
        } finally {
            GeminiService::$usageContext = [];
        }
        if ($item->video_url) Media::delete($item->video_url);
        $item->forceFill(['video_job' => $job, 'video_status' => 'making', 'video_url' => null, 'video_error' => null])->save();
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
            if ($r['status'] === 'ready') {
                $item->forceFill([
                    'video_url' => Media::put(self::FOLDER, 'mp4', $r['bytes']), 'video_status' => 'ready', 'video_job' => null,
                    'cost' => $item->cost + (float) $r['cost'],
                ])->save();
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
        $item->forceFill(['video_url' => null, 'video_status' => null, 'video_job' => null, 'video_error' => null])->save();
    }

    private static function prompt(ContentItem $item): string
    {
        $scene = $item->image_brief ? " The setting stays as it is: {$item->image_brief}" : '';

        return <<<TXT
A short, calm fashion clip that opens on this exact photograph. The person turns a little and takes one or two unhurried steps so the garment moves and can be seen from the front and slightly from the side; the fabric moves naturally. The camera stays almost still, with a slow, slight push in.{$scene}

The garment must stay EXACTLY as it is in the photograph for the whole clip: the same cut and length, the same colour, fabric and pattern, every button, seam, pocket and trim. Do not change, restyle or add to it. The same person throughout, the same face.

No dialogue and no voice. Soft, natural ambient sound only. No text, captions, logos or watermarks on screen. No cuts.
TXT;
    }
}
