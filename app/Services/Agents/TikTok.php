<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\Media;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The shop's own TikTok account: connecting it, and putting an APPROVED draft
 * on it (TikTok's Login Kit + Content Posting API, "Direct Post").
 *
 * It is NOT one of Publisher::PLATFORMS, on purpose. TikTok's rules for an app
 * that posts (its "content sharing guidelines", which its reviewers check)
 * require a person to choose, for EVERY post and with nothing pre-chosen: who
 * can see it, whether comments / duets / stitches are allowed, whether it is
 * commercial content, and to agree to TikTok's music terms. So there is no
 * "post the moment I approve" here and never can be: `post()` refuses without
 * those choices, and the admin page is the only caller.
 *
 * What it shares with the Publisher:
 *  - ONLY AFTER A PERSON, and only an approved draft.
 *  - ONCE: the same `content_posts` row per draft per platform, claimed first.
 *  - THE FACTS ARE CHECKED AGAIN AT THE DOOR (Guard::rules) — after the caption
 *    staff typed on the posting screen has been saved, so that is what is checked.
 *
 * What is different about TikTok:
 *  - A PERSON SIGNS IN (OAuth); there is no permanent token. The access token
 *    lasts hours and the refresh token CHANGES every time it is used, so both
 *    are kept — encrypted — in `settings` and replaced together under a lock.
 *    A refresh token used twice is dead and the account must be connected again.
 *  - A reel is sent as BYTES (works from anywhere). A picture can only be
 *    FETCHED by TikTok, from a domain verified in its developer portal, with no
 *    redirect — the bucket's address is neither ours nor verifiable, so the
 *    picture is served from blessluxe.com by `pictureBytes()` behind a signed path.
 *  - Posting is not instant: TikTok takes the file, then processes it. The row
 *    stays `posting` with TikTok's publish id and `check()` asks how it went.
 *  - Until TikTok has reviewed the app, it only accepts posts visible to "Only
 *    me" on a PRIVATE account. That is TikTok's rule; its refusal is passed on
 *    in plain words.
 */
class TikTok
{
    public const PLATFORM = 'tiktok';
    public const KEY = 'agents.tiktok';
    public const SCOPES = ['user.info.basic', 'video.publish'];

    private const AUTH = 'https://www.tiktok.com/v2/auth/authorize/';
    private const API = 'https://open.tiktokapis.com/v2';

    /** Who may see a post, in TikTok's words and ours. */
    public const PRIVACY = [
        'PUBLIC_TO_EVERYONE'    => 'Everyone',
        'MUTUAL_FOLLOW_FRIENDS' => 'Friends',
        'FOLLOWER_OF_CREATOR'   => 'Followers',
        'SELF_ONLY'             => 'Only me',
    ];

    /** TikTok's refusals, said the way staff would want to hear them. */
    private const REASONS = [
        'unaudited_client_can_only_post_to_private_accounts' => 'TikTok has not reviewed the app yet. Until it has, a post must be set to "Only me" and the TikTok account itself must be private (TikTok app → Settings → Privacy → Private account).',
        'privacy_level_option_mismatch'       => 'That visibility is not one this TikTok account allows. Choose again.',
        'url_ownership_unverified'            => 'TikTok will not fetch the picture: blessluxe.com has to be verified under the app\'s Content Posting API → Verify domains.',
        'spam_risk_too_many_posts'            => 'TikTok says this account has posted too much today. Try tomorrow, or post from the TikTok app.',
        'spam_risk_too_many_pending_share'    => 'TikTok has too many unfinished posts from this account. Finish or discard them in the TikTok app first.',
        'spam_risk_user_banned_from_posting'  => 'TikTok has stopped this account from posting.',
        'reached_active_user_cap'             => 'TikTok\'s daily limit for this app has been reached. Try tomorrow.',
        'access_token_invalid'                => 'TikTok no longer accepts the connection. Connect the account again.',
        'scope_not_authorized'                => 'The TikTok account did not allow posting. Connect it again and allow everything it asks for.',
        'rate_limit_exceeded'                 => 'TikTok is asking us to slow down. Wait a minute and try again.',
        'file_format_check_failed'            => 'TikTok could not use that file\'s format.',
        'duration_check_failed'               => 'TikTok refused the clip\'s length.',
        'frame_rate_check_failed'             => 'TikTok refused the clip\'s frame rate.',
        'picture_size_check_failed'           => 'TikTok refused the picture\'s size.',
        'video_pull_failed'                   => 'TikTok could not fetch the video.',
        'photo_pull_failed'                   => 'TikTok could not fetch the picture from blessluxe.com.',
        'auth_removed'                        => 'The TikTok account removed this app\'s access. Connect it again.',
        'spam_risk_text'                      => 'TikTok refused the caption as spam.',
        'spam_risk'                           => 'TikTok refused the post as spam.',
        'internal'                            => 'TikTok had a problem of its own. Try again.',
    ];

    // ─── Connection ────────────────────────────────────────────────

    public static function configured(): bool
    {
        return filled(config('services.tiktok.client_key')) && filled(config('services.tiktok.client_secret'));
    }

    /** Must be, to the letter, a redirect URI registered under the app's Login Kit. */
    public static function redirectUri(): string
    {
        return (string) (config('services.tiktok.redirect') ?: rtrim((string) config('app.url'), '/') . '/api/admin/agents/tiktok/callback');
    }

    /** Where staff are sent to sign in. `disable_auto_auth` makes TikTok always show which account it is. */
    public static function authorizeUrl(string $state): string
    {
        return self::AUTH . '?' . http_build_query([
            'client_key' => config('services.tiktok.client_key'), 'scope' => implode(',', self::SCOPES), 'response_type' => 'code',
            'redirect_uri' => self::redirectUri(), 'state' => $state, 'disable_auto_auth' => 1,
        ]);
    }

    /** Trade the code TikTok sent back for the account's tokens, and remember whose account it is. */
    public static function connect(string $code, ?string $by = null): array
    {
        $t = self::tokens(['code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => self::redirectUri()]);
        if (! str_contains((string) ($t['scope'] ?? ''), 'video.publish')) {
            throw new \RuntimeException('The TikTok account did not allow posting. Connect again and allow everything it asks for.');
        }

        $me = [];
        try {
            $me = (array) Http::withToken($t['access_token'])->acceptJson()->connectTimeout(5)->timeout(15)
                ->get(self::API . '/user/info/', ['fields' => 'open_id,display_name,avatar_url'])->json('data.user');
        } catch (\Throwable) { /* the name is a nicety; the posting screen asks TikTok again anyway */ }

        self::save($t + ['display_name' => $me['display_name'] ?? null, 'avatar_url' => $me['avatar_url'] ?? null, 'connected_at' => now()->toIso8601String(), 'connected_by' => $by]);
        Cache::forget('agents.tiktok.creator');

        return self::connection();
    }

    /** Forget the account. TikTok is told too, but forgetting never waits on it. */
    public static function disconnect(): void
    {
        $s = self::stored();
        DB::table('settings')->where('key', self::KEY)->delete();
        Cache::forget('agents.tiktok.creator');
        if ($s && self::configured()) {
            try {
                Http::asForm()->connectTimeout(5)->timeout(10)->post(self::API . '/oauth/revoke/', [
                    'client_key' => config('services.tiktok.client_key'), 'client_secret' => config('services.tiktok.client_secret'), 'token' => $s['access_token'],
                ]);
            } catch (\Throwable) { /* it expires by itself */ }
        }
    }

    /**
     * For the settings panel. Never holds a token: a name, or the reason there isn't one.
     *
     * @return array{configured: bool, connected: bool, name: ?string, avatar: ?string, error: ?string, redirect_uri: string}
     */
    public static function connection(): array
    {
        $base = ['configured' => self::configured(), 'connected' => false, 'name' => null, 'avatar' => null, 'error' => null, 'redirect_uri' => self::redirectUri()];
        if (! $base['configured']) return ['error' => 'TIKTOK_CLIENT_KEY and TIKTOK_CLIENT_SECRET are not set on this server.'] + $base;
        $s = self::stored();
        if (! $s) return ['error' => 'No TikTok account is connected yet.'] + $base;
        if (now()->gte($s['refresh_expires_at'])) return ['error' => 'The TikTok connection has run out. Connect the account again.'] + $base;

        return ['connected' => true, 'name' => $s['display_name'] ?: 'the TikTok account', 'avatar' => $s['avatar_url'] ?? null] + $base;
    }

    /**
     * What TikTok says about the account RIGHT NOW: its name, who may see a post,
     * what the account has switched off. TikTok requires the posting screen to
     * be drawn from this, so it is asked for each time (30 seconds' memory only).
     */
    public static function creator(bool $fresh = false): array
    {
        if ($fresh) Cache::forget('agents.tiktok.creator');

        return Cache::remember('agents.tiktok.creator', 30, function () {
            $d = self::call('post', '/post/publish/creator_info/query/');
            $options = array_values(array_intersect((array) ($d['privacy_level_options'] ?? []), array_keys(self::PRIVACY)));

            return [
                'nickname' => (string) ($d['creator_nickname'] ?? ''), 'username' => (string) ($d['creator_username'] ?? ''),
                'avatar' => $d['creator_avatar_url'] ?? null,
                'privacy' => array_map(fn ($p) => ['value' => $p, 'label' => self::PRIVACY[$p]], $options),
                'comment_off' => (bool) ($d['comment_disabled'] ?? false), 'duet_off' => (bool) ($d['duet_disabled'] ?? false), 'stitch_off' => (bool) ($d['stitch_disabled'] ?? false),
                'max_seconds' => (int) ($d['max_video_post_duration_sec'] ?? 0),
            ];
        });
    }

    // ─── Posting ───────────────────────────────────────────────────

    /**
     * Put one approved draft on TikTok with the choices a person just made.
     *
     * $choices: caption, privacy, comment, duet, stitch (allow = true), your_brand, branded, consent.
     *
     * @return array{status: string, permalink: ?string, error: ?string}
     */
    public static function post(ContentItem $item, array $choices, ?string $adminId = null): array
    {
        $fail = fn (string $why) => ['status' => 'failed', 'permalink' => null, 'error' => $why];
        if (! in_array($item->status, ['approved', 'posted'], true)) return $fail('Only an approved draft can be posted.');
        if ($item->video_status === 'making') return $fail('Its reel is still being made. Wait for it, or remove the reel to post the picture.');
        if (! $item->image_url) return $fail('This draft has no picture.');
        $connection = self::connection();
        if (! $connection['connected']) return $fail((string) $connection['error']);

        $caption = trim((string) ($choices['caption'] ?? ''));
        if ($caption === '') return $fail('Write a caption first.');
        if (empty($choices['consent'])) return $fail('Agree to TikTok\'s terms under the caption before posting.');
        $reel = $item->video_status === 'ready' && $item->video_url;

        // The account as it is this minute — not as it was when the page opened.
        try {
            $creator = self::creator(true);
        } catch (\Throwable $e) {
            return $fail(self::words($e));
        }
        $privacy = (string) ($choices['privacy'] ?? '');
        if (! in_array($privacy, array_column($creator['privacy'], 'value'), true)) return $fail('Choose who can see the post.');
        // TikTok: branded content (a paid partnership) can never be private.
        if (! empty($choices['branded']) && $privacy === 'SELF_ONLY') return $fail('Branded content visibility cannot be set to private.');

        // Claim the pair before anything leaves — the same row the other platforms use.
        $existing = DB::table('content_posts')->where('content_item_id', $item->id)->where('platform', self::PLATFORM)->first();
        if ($existing?->status === 'posted') return ['status' => 'posted', 'permalink' => $existing->permalink, 'error' => null];
        if ($existing?->status === 'posting' && $existing->external_id) return self::check($item);      // already with TikTok: ask, never send twice
        if ($existing?->status === 'posting' && now()->subMinutes(3)->lt($existing->updated_at)) return ['status' => 'posting', 'permalink' => null, 'error' => 'This is being posted right now.'];
        try {
            $existing
                ? DB::table('content_posts')->where('id', $existing->id)->update(['status' => 'posting', 'error' => null, 'external_id' => null, 'admin_id' => $adminId, 'updated_at' => now()])
                : DB::table('content_posts')->insert(['content_item_id' => $item->id, 'platform' => self::PLATFORM, 'status' => 'posting', 'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return ['status' => 'posting', 'permalink' => null, 'error' => 'This is being posted right now.'];
        }
        $row = fn (array $patch) => DB::table('content_posts')->where('content_item_id', $item->id)->where('platform', self::PLATFORM)->update($patch + ['updated_at' => now()]);
        $refuse = function (string $why) use ($row, $fail) {
            $row(['status' => 'failed', 'error' => $why]);

            return $fail($why);
        };

        // What staff typed here IS the TikTok text from now on, and it is what the Guard reads.
        $item->variants = ['tiktok' => $caption] + (array) $item->variants;
        $item->save();
        $moved = array_values(array_filter(Guard::rules($item), fn ($i) => ! str_contains($i, 'version has lost its link')));
        if ($moved) return $refuse('Not posted — ' . $moved[0]);

        $info = [
            'privacy_level' => $privacy,
            'disable_comment' => empty($choices['comment']) || $creator['comment_off'],
            'brand_organic_toggle' => ! empty($choices['your_brand']),      // "Your brand": promotes the shop itself
            'brand_content_toggle' => ! empty($choices['branded']),         // "Branded content": a paid partnership
        ];
        // A reel is always made by AI here; a picture is when the Studio made it. TikTok's own label says so.
        $ai = $reel || (bool) $item->image_ai;

        try {
            set_time_limit(120);
            if ($reel) {
                $bytes = Media::get($item->video_url);
                if (! $bytes) throw new \RuntimeException('The reel could not be read.');
                $size = strlen($bytes);
                $d = self::call('post', '/post/publish/video/init/', [
                    'post_info' => $info + ['title' => Str::limit($caption, 2200, ''), 'disable_duet' => empty($choices['duet']) || $creator['duet_off'],
                        'disable_stitch' => empty($choices['stitch']) || $creator['stitch_off'], 'is_aigc' => $ai],
                    // Our clips are a few megabytes: one piece. (TikTok takes up to 64 MB in one.)
                    'source_info' => ['source' => 'FILE_UPLOAD', 'video_size' => $size, 'chunk_size' => $size, 'total_chunk_count' => 1],
                ]);
                if (empty($d['publish_id']) || empty($d['upload_url'])) throw new \RuntimeException('TikTok did not say where to send the video.');
                $row(['external_id' => $d['publish_id']]);
                $up = Http::connectTimeout(5)->timeout(100)->withHeaders(['Content-Range' => 'bytes 0-' . ($size - 1) . '/' . $size])
                    ->withBody($bytes, 'video/mp4')->put($d['upload_url']);
                if (! in_array($up->status(), [200, 201], true)) throw new \RuntimeException('TikTok did not take the video file (HTTP ' . $up->status() . ').');
            } else {
                $d = self::call('post', '/post/publish/content/init/', [
                    'media_type' => 'PHOTO', 'post_mode' => 'DIRECT_POST', 'is_aigc' => $ai,
                    'post_info' => $info + ['title' => Str::limit((string) $item->title, 90, ''), 'description' => Str::limit($caption, 4000, ''), 'auto_add_music' => true],
                    'source_info' => ['source' => 'PULL_FROM_URL', 'photo_images' => [self::pictureUrl($item)], 'photo_cover_index' => 0],
                ]);
                if (empty($d['publish_id'])) throw new \RuntimeException('TikTok did not accept the picture.');
                $row(['external_id' => $d['publish_id']]);
            }
        } catch (\Throwable $e) {
            Log::warning('[agents] tiktok would not take a post', ['item' => $item->id, 'error' => $e->getMessage()]);

            return $refuse(self::words($e));
        }

        // TikTok is now processing it. Usually seconds; give it a few, then let the page ask.
        for ($i = 0; $i < 4; $i++) {
            usleep(app()->runningUnitTests() ? 0 : 2500000);
            $r = self::check($item);
            if ($r['status'] !== 'posting') return $r;
        }

        return $r;
    }

    /**
     * Send a clip that is not a draft's (a tutorial video) with the choices a person just made on the
     * posting screen. The same rules as `post()`; the caller keeps its own row. Returns TikTok's publish id.
     */
    public static function sendVideo(string $bytes, string $caption, array $choices): string
    {
        $connection = self::connection();
        if (! $connection['connected']) throw new \RuntimeException((string) $connection['error']);
        if (trim($caption) === '') throw new \RuntimeException('Write a caption first.');
        if (empty($choices['consent'])) throw new \RuntimeException('Agree to TikTok\'s terms under the caption before posting.');
        try {
            $creator = self::creator(true);
            $privacy = (string) ($choices['privacy'] ?? '');
            if (! in_array($privacy, array_column($creator['privacy'], 'value'), true)) throw new \RuntimeException('Choose who can see the post.');
            if (! empty($choices['branded']) && $privacy === 'SELF_ONLY') throw new \RuntimeException('Branded content visibility cannot be set to private.');
            set_time_limit(120);
            $size = strlen($bytes);
            $d = self::call('post', '/post/publish/video/init/', [
                'post_info' => ['privacy_level' => $privacy, 'title' => Str::limit($caption, 2200, ''),
                    'disable_comment' => empty($choices['comment']) || $creator['comment_off'], 'disable_duet' => empty($choices['duet']) || $creator['duet_off'],
                    'disable_stitch' => empty($choices['stitch']) || $creator['stitch_off'],
                    'brand_organic_toggle' => ! empty($choices['your_brand']), 'brand_content_toggle' => ! empty($choices['branded']), 'is_aigc' => true],
                'source_info' => ['source' => 'FILE_UPLOAD', 'video_size' => $size, 'chunk_size' => $size, 'total_chunk_count' => 1],
            ]);
            if (empty($d['publish_id']) || empty($d['upload_url'])) throw new \RuntimeException('TikTok did not say where to send the video.');
            $up = Http::connectTimeout(5)->timeout(100)->withHeaders(['Content-Range' => 'bytes 0-' . ($size - 1) . '/' . $size])->withBody($bytes, 'video/mp4')->put($d['upload_url']);
            if (! in_array($up->status(), [200, 201], true)) throw new \RuntimeException('TikTok did not take the video file (HTTP ' . $up->status() . ').');

            return (string) $d['publish_id'];
        } catch (\Throwable $e) {
            throw new \RuntimeException(self::words($e));
        }
    }

    /**
     * How a clip sent with `sendVideo()` went. Not knowing is not failing.
     *
     * @return array{status: string, permalink: ?string, error: ?string}
     */
    public static function publishState(string $publishId): array
    {
        try {
            $d = self::call('post', '/post/publish/status/fetch/', ['publish_id' => $publishId]);
        } catch (\Throwable $e) {
            return ['status' => 'posting', 'permalink' => null, 'error' => 'TikTok has it, but could not be asked how it went: ' . self::words($e)];
        }
        $status = (string) ($d['status'] ?? '');
        if ($status === 'FAILED') {
            return ['status' => 'failed', 'permalink' => null, 'error' => self::REASONS[$d['fail_reason'] ?? ''] ?? ('TikTok could not post it' . (! empty($d['fail_reason']) ? ' (' . $d['fail_reason'] . ').' : '.'))];
        }
        if ($status !== 'PUBLISH_COMPLETE') return ['status' => 'posting', 'permalink' => null, 'error' => null];
        $username = '';
        try { $username = self::creator()['username']; } catch (\Throwable) { /* the profile link still works without it */ }
        $id = (string) (((array) ($d['publicaly_available_post_id'] ?? $d['publicly_available_post_id'] ?? []))[0] ?? '');
        $profile = $username !== '' ? 'https://www.tiktok.com/@' . $username : 'https://www.tiktok.com/';

        return ['status' => 'posted', 'permalink' => $id !== '' && $username !== '' ? $profile . '/video/' . $id : $profile, 'error' => null];
    }

    /** Ask TikTok how a post it is processing went, and write the answer down. */
    public static function check(ContentItem $item): array
    {
        $post = DB::table('content_posts')->where('content_item_id', $item->id)->where('platform', self::PLATFORM)->first();
        if (! $post) return ['status' => 'none', 'permalink' => null, 'error' => null];
        if ($post->status !== 'posting' || ! $post->external_id) return ['status' => $post->status, 'permalink' => $post->permalink, 'error' => $post->error];
        $row = fn (array $patch) => DB::table('content_posts')->where('id', $post->id)->update($patch + ['updated_at' => now()]);

        try {
            $d = self::call('post', '/post/publish/status/fetch/', ['publish_id' => $post->external_id]);
        } catch (\Throwable $e) {
            // Not knowing is not failing: the post may well be up. Say so and ask again later.
            return ['status' => 'posting', 'permalink' => null, 'error' => 'TikTok has it, but could not be asked how it went: ' . self::words($e)];
        }

        $status = (string) ($d['status'] ?? '');
        if ($status === 'FAILED') {
            $why = self::REASONS[$d['fail_reason'] ?? ''] ?? ('TikTok could not post it' . (! empty($d['fail_reason']) ? ' (' . $d['fail_reason'] . ').' : '.'));
            $row(['status' => 'failed', 'error' => $why, 'external_id' => null]);

            return ['status' => 'failed', 'permalink' => null, 'error' => $why];
        }
        if ($status === 'PUBLISH_COMPLETE') {
            // TikTok names the post only once it is public and through moderation; a private one has no address to give.
            $username = '';
            try { $username = self::creator()['username']; } catch (\Throwable) { /* the profile link below still works without it */ }
            $id = (string) (((array) ($d['publicaly_available_post_id'] ?? $d['publicly_available_post_id'] ?? []))[0] ?? '');
            $profile = $username !== '' ? 'https://www.tiktok.com/@' . $username : 'https://www.tiktok.com/';
            $permalink = $id !== '' && $username !== '' ? $profile . ($item->video_status === 'ready' ? '/video/' : '/photo/') . $id : $profile;
            $row(['status' => 'posted', 'permalink' => $permalink, 'error' => null]);
            if ($item->status === 'approved') self::settleIfAlone($item);

            return ['status' => 'posted', 'permalink' => $permalink, 'error' => null];
        }

        return ['status' => 'posting', 'permalink' => null, 'error' => null];
    }

    /**
     * A draft posted on TikTok moves to "Posted" only when nothing else is still
     * owed: every connected Meta platform it has text for is up too.
     */
    private static function settleIfAlone(ContentItem $item): void
    {
        $done = DB::table('content_posts')->where('content_item_id', $item->id)->where('status', 'posted')->pluck('platform')->all();
        $meta = Publisher::connections();
        $due = array_filter(Publisher::PLATFORMS, fn ($p) => isset(($item->variants ?? [])[$p]) && $meta[$p]['connected']);
        if (! array_diff($due, $done)) $item->forceFill(['status' => 'posted', 'posted_at' => now()])->save();
    }

    // ─── The picture TikTok fetches ────────────────────────────────

    /**
     * The address TikTok is given for a draft's picture: on OUR domain (the only
     * one that can be verified with TikTok), answering with the bytes themselves
     * — TikTok does not follow a redirect.
     */
    public static function pictureUrl(ContentItem $item): string
    {
        $base = rtrim((string) config('app.url'), '/');
        $host = (string) parse_url($base, PHP_URL_HOST);
        if (! str_starts_with($base, 'https://') || in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.local')) {
            throw new \RuntimeException('TikTok fetches the picture itself, so it has to be on the public site. This works on blessluxe.com, not on this computer.');
        }

        return $base . '/api/store/agents/tiktok-picture/' . $item->id . '/' . self::pictureKey((string) $item->id) . '.jpg';
    }

    public static function pictureKey(string $itemId): string
    {
        return substr(hash_hmac('sha256', 'tiktok-picture:' . $itemId, (string) config('app.key')), 0, 32);
    }

    /** The draft's picture as TikTok takes it: a JPEG no larger than 1080 × 1920, whole — scaled, never cropped. */
    public static function pictureBytes(ContentItem $item): ?string
    {
        $bytes = Media::get($item->image_url);
        $img = $bytes ? @imagecreatefromstring($bytes) : false;
        if (! $img) return null;
        [$w, $h] = [imagesx($img), imagesy($img)];
        $scale = min(1, 1080 / $w, 1920 / $h);
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($out, 0, 0, imagecolorallocate($out, 0xFD, 0xF8, 0xF3));     // behind any transparency: cream
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagejpeg($out, null, 90);

        return (string) ob_get_clean();
    }

    // ─── Plumbing ──────────────────────────────────────────────────

    /** The saved account, decrypted; null when none or when it can't be read (a changed APP_KEY). */
    private static function stored(): ?array
    {
        $raw = DB::table('settings')->where('key', self::KEY)->value('value');
        if (! $raw) return null;
        try {
            $s = json_decode(Crypt::decryptString((string) json_decode((string) $raw, true)), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($s) && ! empty($s['access_token']) && ! empty($s['refresh_token']) ? $s : null;
    }

    private static function save(array $s): void
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode(Crypt::encryptString(json_encode($s))), 'updated_at' => now()]);
    }

    /** Ask TikTok's token desk. Its lifetimes are read from the answer, never assumed. */
    private static function tokens(array $grant): array
    {
        $r = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(20)->post(self::API . '/oauth/token/', $grant + [
            'client_key' => config('services.tiktok.client_key'), 'client_secret' => config('services.tiktok.client_secret'),
        ]);
        $j = (array) $r->json();
        if (! $r->successful() || empty($j['access_token']) || empty($j['refresh_token'])) {
            throw new \RuntimeException('TikTok would not connect the account: ' . self::scrub((string) ($j['error_description'] ?? $j['error'] ?? 'HTTP ' . $r->status())));
        }

        return [
            'access_token' => (string) $j['access_token'], 'refresh_token' => (string) $j['refresh_token'], 'open_id' => $j['open_id'] ?? null, 'scope' => (string) ($j['scope'] ?? ''),
            'access_expires_at' => now()->addSeconds(max(60, (int) ($j['expires_in'] ?? 3600)))->toIso8601String(),
            'refresh_expires_at' => now()->addSeconds(max(3600, (int) ($j['refresh_expires_in'] ?? 86400)))->toIso8601String(),
        ];
    }

    /**
     * A token that works now. Renewing swaps BOTH tokens, and the old refresh
     * token dies when it is used — so two requests must never renew at once.
     */
    private static function token(): string
    {
        $s = self::stored();
        if (! $s) throw new \RuntimeException('No TikTok account is connected.');
        if (now()->addMinutes(5)->lt($s['access_expires_at'])) return $s['access_token'];

        return Cache::lock('agents.tiktok.refresh', 30)->block(10, function () {
            $s = self::stored();                                   // someone else may just have renewed it
            if (! $s) throw new \RuntimeException('No TikTok account is connected.');
            if (now()->addMinutes(5)->lt($s['access_expires_at'])) return $s['access_token'];
            $t = self::tokens(['grant_type' => 'refresh_token', 'refresh_token' => $s['refresh_token']]);
            self::save($t + $s);

            return $t['access_token'];
        });
    }

    /** One call to the posting API. Returns its `data`; throws TikTok's own error code as the message. */
    private static function call(string $method, string $path, array $body = []): array
    {
        $r = Http::withToken(self::token())->withHeaders(['Content-Type' => 'application/json; charset=UTF-8'])->acceptJson()->connectTimeout(5)->timeout(30)
            ->{$method}(self::API . $path, $body ?: new \stdClass());
        $code = (string) ($r->json('error.code') ?? '');
        if (! $r->successful() || ($code !== '' && $code !== 'ok')) {
            throw new \RuntimeException($code !== '' && $code !== 'ok' ? $code . '|' . (string) $r->json('error.message') : 'http_' . $r->status() . '|');
        }

        return (array) $r->json('data');
    }

    /** An error as staff should read it: our words for a code we know, TikTok's own otherwise. */
    private static function words(\Throwable $e): string
    {
        $m = self::scrub($e->getMessage());
        if (! str_contains($m, '|')) return Str::limit($m, 300, '…');
        [$code, $said] = explode('|', $m, 2);

        return self::REASONS[$code] ?? Str::limit('TikTok refused it' . ($said !== '' ? ': ' . $said : '') . " ({$code}).", 300, '…');
    }

    /** No token or secret ever reaches a log line or a stored error. */
    private static function scrub(string $s): string
    {
        foreach (array_filter([(string) config('services.tiktok.client_secret'), self::stored()['access_token'] ?? '', self::stored()['refresh_token'] ?? '']) as $secret) {
            $s = str_replace($secret, '<secret>', $s);
        }

        return $s;
    }
}
