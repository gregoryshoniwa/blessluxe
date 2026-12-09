<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\Media;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Publishes an APPROVED draft to the shop's Facebook Page and Instagram
 * account, through Meta's Graph API.
 *
 * THE RULES:
 *
 *  - ONLY AFTER A PERSON. `publish()` refuses anything that isn't approved.
 *    "Post when I approve" (`settings.auto_post`) is still a person's approval;
 *    nothing here is reachable from Agents::produce().
 *  - ONCE. `content_posts` has one row per draft per platform, claimed before
 *    the call to Meta — a double-tapped button or a retried request can't post twice.
 *  - THE FACTS ARE CHECKED AGAIN AT THE DOOR. A draft approved on Monday and
 *    posted on Thursday is re-read against the live price and stock
 *    (Guard::rules); if they moved, it is not posted and says why.
 *
 * One token does both: a Meta system user's token with the Page assigned and
 * pages_manage_posts, pages_read_engagement, instagram_basic and
 * instagram_content_publish. The Instagram account is found from the Page —
 * it must be a professional account linked to it. Meta fetches Instagram
 * pictures itself, so they must be at a public address (true in production,
 * never on a laptop); Facebook is sent the bytes.
 */
class Publisher
{
    public const PLATFORMS = ['facebook', 'instagram'];

    /** Instagram's feed takes a picture between 4:5 and 1.91:1, JPEG only. */
    private const IG_MIN_RATIO = 0.8;
    private const IG_MAX_RATIO = 1.91;

    public static function configured(): bool
    {
        return filled(config('services.meta_social.token')) && filled(config('services.meta_social.page_id'));
    }

    /**
     * What the shop is connected to, in words for the settings panel. Never
     * holds a token: only names, and Meta's reason when something is missing.
     *
     * @return array{facebook: array, instagram: array}
     */
    public static function connections(bool $fresh = false): array
    {
        $off = fn (string $why) => ['connected' => false, 'name' => null, 'error' => $why];
        if (! self::configured()) {
            $why = 'Not connected: META_SOCIAL_TOKEN and FACEBOOK_PAGE_ID are not set on this server.';
            return ['facebook' => $off($why), 'instagram' => $off($why)];
        }
        if ($fresh) Cache::forget('agents.connections');

        return Cache::remember('agents.connections', 300, function () use ($off) {
            try {
                $r = self::api()->get(self::graph((string) config('services.meta_social.page_id')), ['fields' => 'name,instagram_business_account{id,username}']);
            } catch (\Throwable $e) {
                $why = 'Meta could not be reached: ' . self::scrub($e->getMessage());
                return ['facebook' => $off($why), 'instagram' => $off($why)];
            }
            if (! $r->successful()) {
                $why = 'Meta refused the token: ' . self::scrub((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()));
                return ['facebook' => $off($why), 'instagram' => $off($why)];
            }
            $ig = $r->json('instagram_business_account');

            return [
                'facebook' => ['connected' => true, 'name' => (string) $r->json('name'), 'error' => null],
                'instagram' => $ig
                    ? ['connected' => true, 'name' => '@' . ($ig['username'] ?? $ig['id']), 'id' => (string) $ig['id'], 'error' => null]
                    : $off('No Instagram account is linked to that Page. In Instagram, switch the account to Professional and connect it to the Facebook Page.'),
            ];
        });
    }

    /** Every platform's state for one draft, keyed by platform. */
    public static function posts(string $itemId): array
    {
        return DB::table('content_posts')->where('content_item_id', $itemId)->get()
            ->mapWithKeys(fn ($p) => [$p->platform => ['status' => $p->status, 'permalink' => $p->permalink, 'error' => $p->error, 'at' => $p->updated_at]])->all();
    }

    /**
     * Publish one approved draft to one platform.
     *
     * @return array{status: string, permalink: ?string, error: ?string}
     */
    public static function publish(ContentItem $item, string $platform, ?string $adminId = null): array
    {
        if (! in_array($platform, self::PLATFORMS, true)) return self::result('failed', null, 'Unknown platform.');
        if (! in_array($item->status, ['approved', 'posted'], true)) return self::result('failed', null, 'Only an approved draft can be posted.');
        $text = trim((string) (($item->variants ?? [])[$platform] ?? ''));
        if ($item->video_status === 'making') return self::result('failed', null, 'Its reel is still being made. Wait for it, or remove the reel to post the picture.');
        if ($text === '' || ! $item->image_url) return self::result('failed', null, 'This draft has no ' . ($text === '' ? "text for {$platform}" : 'picture') . '.');
        $connection = self::connections()[$platform];
        if (! $connection['connected']) return self::result('failed', null, (string) $connection['error']);

        // Claim the pair before anything leaves. Posted already = hand back that post.
        $existing = DB::table('content_posts')->where('content_item_id', $item->id)->where('platform', $platform)->first();
        if ($existing?->status === 'posted') return self::result('posted', $existing->permalink, null);
        // A reel Instagram is still preparing has its container id on the row: pressing again picks it up.
        $container = $existing?->status === 'posting' ? ($existing->external_id ?: null) : null;
        if ($existing?->status === 'posting' && ! $container && now()->subMinutes(3)->lt($existing->updated_at)) return self::result('posting', null, 'This is being posted right now.');
        try {
            $existing
                ? DB::table('content_posts')->where('id', $existing->id)->update(['status' => 'posting', 'error' => null, 'admin_id' => $adminId, 'updated_at' => now()])
                : DB::table('content_posts')->insert(['content_item_id' => $item->id, 'platform' => $platform, 'status' => 'posting', 'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return self::result('posting', null, 'This is being posted right now.');
        }
        $row = fn (array $patch) => DB::table('content_posts')->where('content_item_id', $item->id)->where('platform', $platform)->update($patch + ['updated_at' => now()]);

        // The price or the stock may have moved since it was approved.
        $moved = array_values(array_filter(Guard::rules($item), fn ($i) => ! str_contains($i, 'version has lost its link')));
        if ($moved) {
            $row(['status' => 'failed', 'error' => 'Not posted — ' . $moved[0]]);
            return self::result('failed', null, 'Not posted — ' . $moved[0]);
        }

        try {
            set_time_limit(120);
            // A draft with a finished reel is posted as the reel; otherwise as its picture.
            $reel = $item->video_status === 'ready' && $item->video_url;
            [$id, $permalink] = match (true) {
                $reel && $platform === 'facebook' => self::reelToFacebook($item, $text),
                $reel                             => self::reelToInstagram($item, $text, (string) $connection['id'], $container, $row),
                $platform === 'facebook'          => self::toFacebook($item, $text),
                default                           => self::toInstagram($item, $text, (string) $connection['id']),
            };
            $row(['status' => 'posted', 'external_id' => $id, 'permalink' => $permalink, 'error' => null]);
            self::settle($item);

            return self::result('posted', $permalink, null);
        } catch (StillProcessing $e) {
            // Not a failure: Instagram is still working on the video. The row stays "posting".
            return self::result('posting', null, $e->getMessage());
        } catch (\Throwable $e) {
            $error = Str::limit(self::scrub($e->getMessage()), 400, '…');
            Log::warning('[agents] could not publish', ['item' => $item->id, 'platform' => $platform, 'error' => $error]);
            $row(['status' => 'failed', 'error' => $error]);

            return self::result('failed', null, $error);
        }
    }

    /**
     * Where the owner chose to post "the moment I approve", for this draft.
     *
     * Only the LIST: the approval itself answers at once and the page then posts
     * to each platform in its own request. Posting inside the approve request
     * meant one request uploading a reel to Facebook and then waiting on
     * Instagram to prepare it — over a minute, past the host's time limit, so
     * the owner saw "Could not do that" while the posts went up behind it.
     *
     * @return string[]
     */
    public static function dueOnApproval(ContentItem $item): array
    {
        return array_values(array_filter(
            array_intersect(self::PLATFORMS, (array) (Agents::settings()['auto_post'] ?? [])),
            fn ($platform) => isset(($item->variants ?? [])[$platform]),
        ));
    }

    /** The draft is "posted" once it is up everywhere it could be posted from here. */
    private static function settle(ContentItem $item): void
    {
        $done = DB::table('content_posts')->where('content_item_id', $item->id)->where('status', 'posted')->pluck('platform')->all();
        $due = array_filter(self::PLATFORMS, fn ($p) => isset(($item->variants ?? [])[$p]) && self::connections()[$p]['connected']);
        if ($item->status === 'approved' && ! array_diff($due, $done)) {
            $item->forceFill(['status' => 'posted', 'posted_at' => now()])->save();
        }
    }

    // ─── Facebook ──────────────────────────────────────────────────

    /** A photo post on the Page: the bytes are uploaded, so it works from anywhere. */
    private static function toFacebook(ContentItem $item, string $text): array
    {
        $page = (string) config('services.meta_social.page_id');
        // A Page is posted to as the Page: its own token, fetched with ours each time and never stored.
        $pageToken = self::api()->get(self::graph($page), ['fields' => 'access_token'])->json('access_token');
        if (! $pageToken) throw new \RuntimeException('The token cannot post to this Page. It needs the Page assigned to it and the pages_manage_posts permission.');

        $bytes = Media::get($item->image_url);
        if (! $bytes) throw new \RuntimeException('The picture could not be read.');
        $r = Http::timeout(60)->connectTimeout(5)->acceptJson()
            ->attach('source', $bytes, 'post.' . (str_contains((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '', 'png') ? 'png' : 'jpg'))
            ->post(self::graph($page, 'photos'), ['message' => $text, 'access_token' => $pageToken]);
        if (! $r->successful() || ! $r->json('id')) throw new \RuntimeException('Facebook refused it: ' . ($r->json('error.message') ?: 'HTTP ' . $r->status()));

        $postId = (string) ($r->json('post_id') ?: $r->json('id'));
        $permalink = Http::timeout(15)->acceptJson()->get(self::graph($postId), ['fields' => 'permalink_url', 'access_token' => $pageToken])->json('permalink_url');

        return [$postId, $permalink ?: 'https://www.facebook.com/' . $postId];
    }

    // ─── Instagram ─────────────────────────────────────────────────

    /** Two steps, as Instagram requires: make a container from a public picture, then publish it. */
    private static function toInstagram(ContentItem $item, string $text, string $igId): array
    {
        $picture = self::instagramPicture($item);
        $made = self::api()->timeout(60)->post(self::graph($igId, 'media'), ['image_url' => $picture, 'caption' => Str::limit($text, 2200, '')]);
        $container = $made->json('id');
        if (! $made->successful() || ! $container) throw new \RuntimeException('Instagram refused the picture or the caption: ' . ($made->json('error.error_user_msg') ?: $made->json('error.message') ?: 'HTTP ' . $made->status()));

        // A picture is usually ready at once; give it a few seconds when it isn't.
        for ($i = 0; $i < 6; $i++) {
            $state = (string) self::api()->get(self::graph($container), ['fields' => 'status_code'])->json('status_code');
            if ($state === 'FINISHED' || $state === '') break;
            if ($state === 'ERROR' || $state === 'EXPIRED') throw new \RuntimeException('Instagram could not process the picture.');
            usleep(app()->runningUnitTests() ? 0 : 1500000);
        }

        $published = self::api()->timeout(60)->post(self::graph($igId, 'media_publish'), ['creation_id' => $container]);
        $id = $published->json('id');
        if (! $published->successful() || ! $id) throw new \RuntimeException('Instagram did not publish it: ' . ($published->json('error.error_user_msg') ?: $published->json('error.message') ?: 'HTTP ' . $published->status()));

        return [(string) $id, self::api()->get(self::graph((string) $id), ['fields' => 'permalink'])->json('permalink')];
    }

    // ─── Reels ─────────────────────────────────────────────────────

    /** The clip uploaded to the Page as a video, with the caption as its description. */
    private static function reelToFacebook(ContentItem $item, string $text): array
    {
        return self::videoToFacebook((string) $item->video_url, $text);
    }

    /** Any clip of ours (a draft's reel, a tutorial) onto the Page, as bytes. @return array{0: string, 1: string} */
    public static function videoToFacebook(string $videoUrl, string $text): array
    {
        $page = (string) config('services.meta_social.page_id');
        $pageToken = self::api()->get(self::graph($page), ['fields' => 'access_token'])->json('access_token');
        if (! $pageToken) throw new \RuntimeException('The token cannot post to this Page. It needs the Page assigned to it and the pages_manage_posts permission.');
        $bytes = Media::get($videoUrl);
        if (! $bytes) throw new \RuntimeException('The video could not be read.');

        // Video uploads go to Facebook's video host; the path is the same.
        $r = Http::timeout(110)->connectTimeout(5)->acceptJson()->attach('source', $bytes, 'reel.mp4')
            ->post(str_replace('://graph.', '://graph-video.', self::graph($page, 'videos')), ['description' => $text, 'access_token' => $pageToken]);
        $id = (string) $r->json('id');
        if (! $r->successful() || $id === '') throw new \RuntimeException('Facebook refused the video: ' . ($r->json('error.message') ?: 'HTTP ' . $r->status()));

        $link = (string) Http::timeout(15)->acceptJson()->get(self::graph($id), ['fields' => 'permalink_url', 'access_token' => $pageToken])->json('permalink_url');

        return [$id, $link === '' ? 'https://www.facebook.com/' . $id : (str_starts_with($link, '/') ? 'https://www.facebook.com' . $link : $link)];
    }

    /**
     * An Instagram Reel. Instagram fetches the clip itself and then spends up to
     * a minute or two preparing it, so this may hand back before it is up: the
     * container id is kept on the row and the next press carries on from there.
     */
    private static function reelToInstagram(ContentItem $item, string $text, string $igId, ?string $container, \Closure $row): array
    {
        return self::videoToInstagram((string) $item->video_url, $text, $igId, $container, $row);
    }

    /** Any clip of ours as an Instagram Reel; throws StillProcessing while Instagram prepares it (the container id is on the row). */
    public static function videoToInstagram(string $videoUrl, string $text, string $igId, ?string $container, \Closure $row): array
    {
        if (! $container) {
            $made = self::api()->timeout(60)->post(self::graph($igId, 'media'), [
                'media_type' => 'REELS', 'video_url' => self::publicUrl($videoUrl), 'caption' => Str::limit($text, 2200, ''), 'share_to_feed' => true,
            ]);
            $container = (string) $made->json('id');
            if (! $made->successful() || $container === '') throw new \RuntimeException('Instagram refused the reel or its caption: ' . ($made->json('error.error_user_msg') ?: $made->json('error.message') ?: 'HTTP ' . $made->status()));
            $row(['external_id' => $container]);
        }

        // About 35 seconds at most in one request (the host cuts a long one off); the page presses again by itself.
        for ($i = 0; $i < 7; $i++) {
            $state = (string) self::api()->get(self::graph($container), ['fields' => 'status_code'])->json('status_code');
            if ($state === 'FINISHED') {
                $published = self::api()->timeout(60)->post(self::graph($igId, 'media_publish'), ['creation_id' => $container]);
                $id = (string) $published->json('id');
                if (! $published->successful() || $id === '') throw new \RuntimeException('Instagram did not publish the reel: ' . ($published->json('error.error_user_msg') ?: $published->json('error.message') ?: 'HTTP ' . $published->status()));

                return [$id, self::api()->get(self::graph($id), ['fields' => 'permalink'])->json('permalink')];
            }
            if ($state === 'ERROR' || $state === 'EXPIRED') {
                $row(['external_id' => null]);
                throw new \RuntimeException('Instagram could not process the video. Try again.');
            }
            usleep(app()->runningUnitTests() ? 0 : 5000000);
        }

        throw new StillProcessing('Instagram is still preparing the video. It carries on from here — press "Post" again in a minute if this page has not finished it.');
    }

    /** Meta fetches Instagram media itself, so the address has to be one it can reach. */
    private static function publicUrl(string $url): string
    {
        if (str_starts_with($url, '/')) $url = rtrim((string) config('app.url'), '/') . $url;
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (! str_starts_with($url, 'https://') || in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.local')) {
            throw new \RuntimeException('Instagram fetches the file itself, so it has to be on the public site. This works on blessluxe.com, not on this computer.');
        }

        return $url;
    }

    /**
     * A public JPEG in a shape Instagram accepts. A picture already like that is
     * used as it is; anything else is put WHOLE on a cream canvas of the nearest
     * allowed shape — never cropped (the shop's photos are shown whole).
     */
    private static function instagramPicture(ContentItem $item): string
    {
        $bytes = Media::get($item->image_url);
        $img = $bytes ? @imagecreatefromstring($bytes) : false;
        if (! $img) throw new \RuntimeException('The picture could not be read.');
        [$w, $h] = [imagesx($img), imagesy($img)];
        $ratio = $w / max(1, $h);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';

        $url = (string) $item->image_url;
        if ($mime !== 'image/jpeg' || $ratio < self::IG_MIN_RATIO || $ratio > self::IG_MAX_RATIO || $w > 1440) {
            [$cw, $ch] = $ratio < self::IG_MIN_RATIO ? [(int) ceil($h * self::IG_MIN_RATIO), $h] : ($ratio > self::IG_MAX_RATIO ? [$w, (int) ceil($w / self::IG_MAX_RATIO)] : [$w, $h]);
            $scale = min(1, 1440 / $cw);
            $canvas = imagecreatetruecolor((int) round($cw * $scale), (int) round($ch * $scale));
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 0xFD, 0xF8, 0xF3));     // --color-cream
            imagecopyresampled($canvas, $img, (int) round(($cw - $w) / 2 * $scale), (int) round(($ch - $h) / 2 * $scale), 0, 0, (int) round($w * $scale), (int) round($h * $scale), $w, $h);
            ob_start();
            imagejpeg($canvas, null, 90);
            $url = Media::put('agents/instagram', 'jpg', (string) ob_get_clean());
        }

        // Stored host-less when the files are on the app's own disk.
        if (str_starts_with($url, '/')) $url = rtrim((string) config('app.url'), '/') . $url;
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (! str_starts_with($url, 'https://') || in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.local')) {
            throw new \RuntimeException('Instagram fetches the picture itself, so it has to be on the public site. This works on blessluxe.com, not on this computer.');
        }

        return $url;
    }

    // ─── Plumbing ──────────────────────────────────────────────────

    private static function result(string $status, ?string $permalink, ?string $error): array
    {
        return ['status' => $status, 'permalink' => $permalink, 'error' => $error];
    }

    private static function api(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken((string) config('services.meta_social.token'))->acceptJson()->connectTimeout(5)->timeout(20);
    }

    private static function graph(string $id, string $path = ''): string
    {
        return rtrim('https://graph.facebook.com/' . config('services.meta_social.graph_version', 'v25.0') . '/' . $id . '/' . $path, '/');
    }

    /** No token ever reaches a log line or a stored error. */
    private static function scrub(string $s): string
    {
        $token = (string) config('services.meta_social.token');
        $s = preg_replace('/access_token=[^&\s"]+/', 'access_token=<token>', $s);

        return $token !== '' ? str_replace($token, '<token>', $s) : $s;
    }
}
