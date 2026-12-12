<?php

namespace App\Services\Agents;

use App\Services\Media;
use App\Services\ShopInfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Putting a finished tutorial video on the shop's channels: the Facebook Page, Instagram,
 * TikTok and YouTube.
 *
 * The drafts' rules, kept:
 *  - ONLY ON A PRESS, for that one video and that one platform. Nothing here is scheduled or
 *    automatic, and TikTok still gets its own posting screen (its rules need a person to make
 *    every choice for every post).
 *  - ONCE: `tutorial_posts` has one row per video per platform, claimed before anything leaves.
 *    A post a platform is still processing is carried on from, never sent again.
 *  - A refusal keeps the platform's own reason on the row; the same row is reused on a retry.
 *  - IT SAYS IT IS AI: TikTok's and YouTube's own labels are set, and the words posted to
 *    Facebook and Instagram end with a line saying so.
 *
 * A portrait video is a Reel / a TikTok / a YouTube Short; a landscape one is an ordinary video
 * on Facebook and YouTube (Instagram and TikTok take it, letterboxed by them).
 */
class TutorialPosts
{
    public const PLATFORMS = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'youtube' => 'YouTube'];
    public const AI_LINE = '🎬 Video made with AI.';

    /** What each channel is connected to, in words for the page. No token is ever in here. */
    public static function channels(bool $fresh = false): array
    {
        $meta = Publisher::connections($fresh);
        $tt = TikTok::connection();
        $yt = YouTube::connection();

        return [
            'facebook' => ['name' => 'Facebook', 'connected' => $meta['facebook']['connected'], 'account' => $meta['facebook']['name'], 'error' => $meta['facebook']['error']],
            'instagram' => ['name' => 'Instagram', 'connected' => $meta['instagram']['connected'], 'account' => $meta['instagram']['name'], 'error' => $meta['instagram']['error']],
            'tiktok' => ['name' => 'TikTok', 'connected' => $tt['connected'], 'account' => $tt['name'], 'error' => $tt['error'], 'configured' => $tt['configured']],
            'youtube' => ['name' => 'YouTube', 'connected' => $yt['connected'], 'account' => $yt['name'], 'error' => $yt['error'], 'configured' => $yt['configured'], 'redirect_uri' => $yt['redirect_uri'],
                'privacy' => YouTube::PRIVACY],
        ];
    }

    /** Where one video has gone, keyed by platform. */
    public static function posts(string $videoId): array
    {
        return DB::table('tutorial_posts')->where('tutorial_video_id', $videoId)->get()
            ->mapWithKeys(fn ($p) => [$p->platform => ['status' => $p->status, 'permalink' => $p->permalink, 'error' => $p->error, 'at' => \Illuminate\Support\Carbon::parse($p->updated_at)->toIso8601String()]])->all();
    }

    /** The words that go with a tutorial: its caption, with the shop's WhatsApp before the hashtags. */
    public static function caption(array $tutorial): string
    {
        $c = (string) ($tutorial['caption'] ?? '');
        $wa = ShopInfo::whatsappLink();
        if ($wa && ! str_contains($c, 'wa.me/')) {
            $at = preg_match('/\n\n(#\S+(?:\s+#\S+)*)\s*$/u', $c, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($c);
            $c = rtrim(substr($c, 0, $at)) . "\n\n💬 Questions? WhatsApp us: " . preg_replace('~^https://~', '', $wa) . substr($c, $at);
        }

        // The channel too, unless this tutorial is already about it.
        $tg = ShopInfo::telegramLine(true);
        if ($tg !== '' && ! str_contains($c, 't.me/')) {
            $at = preg_match('/\n\n(#\S+(?:\s+#\S+)*)\s*$/u', $c, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($c);
            $c = rtrim(substr($c, 0, $at)) . $tg . substr($c, $at);
        }

        return $c;
    }

    /**
     * Post one video to one platform.
     *
     * $choices: caption; youtube → title, privacy; tiktok → privacy, comment, duet, stitch, your_brand, branded, consent.
     *
     * @return array{status: string, permalink: ?string, error: ?string}
     */
    public static function post(string $videoId, string $platform, array $choices, ?string $adminId = null): array
    {
        $fail = fn (string $why) => ['status' => 'failed', 'permalink' => null, 'error' => $why];
        if (! isset(self::PLATFORMS[$platform])) return $fail('That is not a channel we post to.');
        $v = DB::table('tutorial_videos')->where('id', $videoId)->first();
        if (! $v || $v->status !== 'ready' || ! $v->url) return $fail('Only a finished video can be posted.');
        $tutorial = Tutorials::find((string) $v->tutorial_id);
        if (! $tutorial) return $fail('Its tutorial no longer exists.');
        $channel = self::channels()[$platform];
        if (! $channel['connected']) return $fail((string) ($channel['error'] ?: self::PLATFORMS[$platform] . ' is not connected.'));
        $caption = trim((string) ($choices['caption'] ?? '')) ?: self::caption($tutorial);
        if ($caption === '') return $fail('Write a caption first.');

        // Claim the pair before anything leaves.
        $existing = DB::table('tutorial_posts')->where('tutorial_video_id', $videoId)->where('platform', $platform)->first();
        if ($existing?->status === 'posted') return ['status' => 'posted', 'permalink' => $existing->permalink, 'error' => null];
        if ($existing?->status === 'posting' && $existing->external_id && $platform !== 'instagram') return self::check($videoId, $platform);   // already with them: ask, never send twice
        $carryOn = $existing?->status === 'posting' && $existing->external_id && $platform === 'instagram';
        if (! $carryOn && $existing?->status === 'posting' && now()->subMinutes(3)->lt($existing->updated_at)) return ['status' => 'posting', 'permalink' => null, 'error' => 'This is being posted right now.'];
        try {
            if ($carryOn) { /* the same container is carried on from below */ }
            elseif ($existing) DB::table('tutorial_posts')->where('id', $existing->id)->update(['status' => 'posting', 'error' => null, 'external_id' => null, 'caption' => $caption, 'admin_id' => $adminId, 'updated_at' => now()]);
            else DB::table('tutorial_posts')->insert(['tutorial_video_id' => $videoId, 'platform' => $platform, 'status' => 'posting', 'caption' => $caption, 'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return ['status' => 'posting', 'permalink' => null, 'error' => 'This is being posted right now.'];
        }
        $row = fn (array $patch) => DB::table('tutorial_posts')->where('tutorial_video_id', $videoId)->where('platform', $platform)->update($patch + ['updated_at' => now()]);
        $portrait = $v->format === 'portrait';
        // Facebook and Instagram have no AI switch of their own for us to set: the words say it.
        // A real presenter (there with their permission) is named as that, beside the AI label.
        $real = ! empty($v->presenter) ? \App\Models\Persona::where('name', $v->presenter)->where('real', true)->first() : null;
        $line = $real ? "🎬 {$real->name} appears with " . ($real->gender === 'man' ? 'his' : 'her') . ' permission — video made with AI.' : self::AI_LINE;
        $said = str_contains(mb_strtolower($caption), 'made with ai') ? $caption : rtrim($caption) . "\n\n" . $line;

        try {
            switch ($platform) {
                case 'facebook':
                    // Portrait is a Reel (full-screen); landscape is a feed video, which is the shape a feed shows whole.
                    [$id, $link] = $v->format === 'portrait' ? Publisher::reelToFacebookPage((string) $v->url, $said) : Publisher::videoToFacebook((string) $v->url, $said);
                    break;
                case 'instagram':
                    $meta = Publisher::connections();
                    [$id, $link] = Publisher::videoToInstagram((string) $v->url, $said, (string) $meta['instagram']['id'], $carryOn ? $existing->external_id : null, $row);
                    break;
                case 'youtube':
                    $bytes = Media::get((string) $v->url);
                    if (! $bytes) throw new \RuntimeException('The video could not be read.');
                    [$id, $link] = YouTube::upload($bytes, [
                        'title' => trim((string) ($choices['title'] ?? '')) ?: (string) $tutorial['title'],
                        // A vertical clip under three minutes is a Short by itself; the tag only helps it be found as one.
                        'description' => $caption . ($portrait && ! str_contains(mb_strtolower($caption), '#shorts') ? "\n\n#Shorts" : ''),
                        'privacy' => (string) ($choices['privacy'] ?? ''), 'portrait' => $portrait,
                    ]);
                    break;
                default:    // tiktok
                    $bytes = Media::get((string) $v->url);
                    if (! $bytes) throw new \RuntimeException('The video could not be read.');
                    $row(['external_id' => TikTok::sendVideo($bytes, $caption, $choices)]);
                    // TikTok is now processing it. Usually seconds; give it a few, then let the page ask.
                    for ($i = 0; $i < 4; $i++) {
                        usleep(app()->runningUnitTests() ? 0 : 2500000);
                        $r = self::check($videoId, $platform);
                        if ($r['status'] !== 'posting') return $r;
                    }

                    return $r;
            }
        } catch (StillProcessing $e) {
            return ['status' => 'posting', 'permalink' => null, 'error' => 'Instagram is still preparing the video — this page carries on by itself.'];
        } catch (\Throwable $e) {
            Log::warning('[tutorials] a post was refused', ['video' => $videoId, 'platform' => $platform, 'error' => $e->getMessage()]);
            $why = Str::limit($e->getMessage(), 400, '…');
            $row(['status' => 'failed', 'error' => $why, 'external_id' => null]);

            return $fail($why);
        }
        $row(['status' => 'posted', 'external_id' => $id, 'permalink' => $link ?: null, 'error' => null]);

        return ['status' => 'posted', 'permalink' => $link ?: null, 'error' => null];
    }

    /** How a post a platform is still processing went (the page asks every few seconds). */
    public static function check(string $videoId, string $platform): array
    {
        $post = DB::table('tutorial_posts')->where('tutorial_video_id', $videoId)->where('platform', $platform)->first();
        if (! $post) return ['status' => 'none', 'permalink' => null, 'error' => null];
        if ($post->status !== 'posting' || ! $post->external_id) return ['status' => $post->status, 'permalink' => $post->permalink, 'error' => $post->error];
        // Instagram: the same container, carried on from.
        if ($platform === 'instagram') return self::post($videoId, $platform, ['caption' => (string) $post->caption], $post->admin_id);
        if ($platform !== 'tiktok') return ['status' => 'posting', 'permalink' => null, 'error' => null];

        $r = TikTok::publishState((string) $post->external_id);
        if ($r['status'] === 'posted') DB::table('tutorial_posts')->where('id', $post->id)->update(['status' => 'posted', 'permalink' => $r['permalink'], 'error' => null, 'updated_at' => now()]);
        if ($r['status'] === 'failed') DB::table('tutorial_posts')->where('id', $post->id)->update(['status' => 'failed', 'error' => $r['error'], 'external_id' => null, 'updated_at' => now()]);

        return $r;
    }
}
