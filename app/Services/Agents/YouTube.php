<?php

namespace App\Services\Agents;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The shop's own YouTube channel: connecting it, and uploading a video to it
 * (YouTube Data API v3, `videos.insert`, the resumable upload).
 *
 * A PERSON SIGNS IN (Google OAuth, like TikTok): the access token lasts an hour and is renewed
 * from the refresh token, which Google gives ONCE — on a sign-in with `prompt=consent` and
 * `access_type=offline` — and which stays the same afterwards. Both are kept encrypted in
 * `settings`. Nothing is uploaded without a person pressing Post for that one video.
 *
 * A SHORT is not a separate kind of upload: YouTube makes a vertical (or square) clip of up
 * to three minutes a Short by itself. Our portrait tutorials and reels are 9:16 and well under
 * that, so they land on the Shorts shelf; a landscape one is an ordinary video.
 *
 * EVERY upload says what it is: `containsSyntheticMedia` (the video is made by AI — YouTube
 * shows its "altered or synthetic content" label) and `selfDeclaredMadeForKids: false`.
 *
 * The OAuth client is the Google Cloud project's (YOUTUBE_CLIENT_ID/SECRET, falling back to
 * the sign-in client's GOOGLE_CLIENT_ID/SECRET), with the YouTube Data API v3 enabled and the
 * redirect address below registered on it. Each upload costs 1 unit of the project's upload
 * quota (100 a day by default).
 */
class YouTube
{
    public const PLATFORM = 'youtube';
    public const KEY = 'agents.youtube';
    public const SCOPES = ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly'];
    /** Who may see an upload, in YouTube's words and ours. */
    public const PRIVACY = ['public' => 'Everyone', 'unlisted' => 'Anyone with the link', 'private' => 'Only me'];

    private const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const API = 'https://www.googleapis.com/youtube/v3';
    private const UPLOAD = 'https://www.googleapis.com/upload/youtube/v3/videos';

    public static function configured(): bool
    {
        return filled(config('services.youtube.client_id')) && filled(config('services.youtube.client_secret'));
    }

    /** Must be, to the letter, an "Authorised redirect URI" on the OAuth client. */
    public static function redirectUri(): string
    {
        return (string) (config('services.youtube.redirect') ?: rtrim((string) config('app.url'), '/') . '/api/admin/agents/youtube/callback');
    }

    /** `prompt=consent` + `access_type=offline` is what makes Google hand over a refresh token. */
    public static function authorizeUrl(string $state): string
    {
        return self::AUTH . '?' . http_build_query([
            'client_id' => config('services.youtube.client_id'), 'redirect_uri' => self::redirectUri(), 'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES), 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
        ]);
    }

    /** Trade the code for tokens and remember which channel it is. */
    public static function connect(string $code, ?string $by = null): array
    {
        $t = self::tokens(['code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => self::redirectUri()]);
        if (empty($t['refresh_token'])) throw new \RuntimeException('Google did not give a lasting connection. Remove BLESSLUXE under myaccount.google.com → Security → Third-party access, then connect again.');
        if (! str_contains((string) $t['scope'], 'youtube.upload')) throw new \RuntimeException('The Google account did not allow uploading. Connect again and tick every box it shows.');

        $r = Http::withToken($t['access_token'])->acceptJson()->connectTimeout(5)->timeout(15)->get(self::API . '/channels', ['part' => 'snippet', 'mine' => 'true']);
        $ch = $r->json('items.0');
        if (! $ch) throw new \RuntimeException('That Google account has no YouTube channel. Create the channel on youtube.com first (or choose the brand account that owns it), then connect again.');

        self::save($t + ['channel_id' => (string) $ch['id'], 'channel' => (string) ($ch['snippet']['title'] ?? 'the YouTube channel'),
            'avatar' => $ch['snippet']['thumbnails']['default']['url'] ?? null, 'handle' => $ch['snippet']['customUrl'] ?? null,
            'connected_at' => now()->toIso8601String(), 'connected_by' => $by]);

        return self::connection();
    }

    public static function disconnect(): void
    {
        $s = self::stored();
        DB::table('settings')->where('key', self::KEY)->delete();
        if ($s) {
            try { Http::asForm()->connectTimeout(5)->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $s['refresh_token']]); } catch (\Throwable) { /* forgetting never waits on Google */ }
        }
    }

    /**
     * For the page. Never holds a token: a name, or the reason there isn't one.
     *
     * @return array{configured: bool, connected: bool, name: ?string, avatar: ?string, error: ?string, redirect_uri: string}
     */
    public static function connection(): array
    {
        $base = ['configured' => self::configured(), 'connected' => false, 'name' => null, 'avatar' => null, 'error' => null, 'redirect_uri' => self::redirectUri()];
        if (! $base['configured']) return ['error' => 'YOUTUBE_CLIENT_ID and YOUTUBE_CLIENT_SECRET are not set on this server.'] + $base;
        $s = self::stored();
        if (! $s) return ['error' => 'No YouTube channel is connected yet.'] + $base;

        return ['connected' => true, 'name' => $s['channel'] . (! empty($s['handle']) ? ' · ' . $s['handle'] : ''), 'avatar' => $s['avatar'] ?? null] + $base;
    }

    /**
     * Upload one video. Returns [YouTube's id, its address].
     *
     * @param  array{title: string, description: string, privacy: string, portrait?: bool, tags?: list<string>}  $meta
     * @return array{0: string, 1: string}
     */
    public static function upload(string $bytes, array $meta): array
    {
        $privacy = (string) ($meta['privacy'] ?? '');
        if (! isset(self::PRIVACY[$privacy])) throw new \RuntimeException('Choose who can see the video on YouTube.');
        // YouTube refuses < and > in either, a title over 100 characters and a description over 5,000.
        $clean = fn (string $s) => trim(str_replace(['<', '>'], '', $s));
        $title = Str::limit($clean((string) $meta['title']), 97, '…');
        if ($title === '') throw new \RuntimeException('Give the video a title.');
        $body = [
            'snippet' => ['title' => $title, 'description' => Str::limit($clean((string) $meta['description']), 4900, '…'), 'categoryId' => '26',       // Howto & Style
                'tags' => array_values(array_slice($meta['tags'] ?? ['BLESSLUXE', 'fashion', 'Zimbabwe'], 0, 12))],
            'status' => ['privacyStatus' => $privacy, 'selfDeclaredMadeForKids' => false, 'containsSyntheticMedia' => true],
        ];
        $size = strlen($bytes);

        set_time_limit(120);
        $start = Http::withToken(self::token())->withHeaders(['X-Upload-Content-Length' => (string) $size, 'X-Upload-Content-Type' => 'video/mp4'])
            ->acceptJson()->connectTimeout(5)->timeout(30)->post(self::UPLOAD . '?uploadType=resumable&part=snippet,status', $body);
        $session = (string) $start->header('Location');
        if (! $start->successful() || $session === '') throw new \RuntimeException(self::reason($start));

        $up = Http::withToken(self::token())->connectTimeout(5)->timeout(100)->withBody($bytes, 'video/mp4')->put($session);
        $id = (string) $up->json('id');
        if (! in_array($up->status(), [200, 201], true) || $id === '') throw new \RuntimeException(self::reason($up));

        return [$id, ! empty($meta['portrait']) ? 'https://www.youtube.com/shorts/' . $id : 'https://www.youtube.com/watch?v=' . $id];
    }

    /**
     * Put an approved draft's REEL on the channel as a Short. Like TikTok, it is not one of
     * Publisher::PLATFORMS and is never automatic: a person presses it for that draft and chooses
     * who can see it. Once per draft (the drafts' own `content_posts` row), and the facts are
     * checked again at the door (Guard::rules), as everywhere else.
     *
     * @return array{status: string, permalink: ?string, error: ?string}
     */
    public static function postReel(\App\Models\ContentItem $item, string $title, string $privacy, ?string $adminId = null): array
    {
        $fail = fn (string $why) => ['status' => 'failed', 'permalink' => null, 'error' => $why];
        if (! in_array($item->status, ['approved', 'posted'], true)) return $fail('Only an approved draft can be posted.');
        if ($item->video_status !== 'ready' || ! $item->video_url) return $fail('YouTube takes videos: make this draft\'s reel first.');
        $c = self::connection();
        if (! $c['connected']) return $fail((string) $c['error']);

        $existing = DB::table('content_posts')->where('content_item_id', $item->id)->where('platform', self::PLATFORM)->first();
        if ($existing?->status === 'posted') return ['status' => 'posted', 'permalink' => $existing->permalink, 'error' => null];
        if ($existing?->status === 'posting' && now()->subMinutes(3)->lt($existing->updated_at)) return ['status' => 'posting', 'permalink' => null, 'error' => 'This is being posted right now.'];
        try {
            $existing
                ? DB::table('content_posts')->where('id', $existing->id)->update(['status' => 'posting', 'error' => null, 'external_id' => null, 'admin_id' => $adminId, 'updated_at' => now()])
                : DB::table('content_posts')->insert(['content_item_id' => $item->id, 'platform' => self::PLATFORM, 'status' => 'posting', 'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return ['status' => 'posting', 'permalink' => null, 'error' => 'This is being posted right now.'];
        }
        $row = fn (array $patch) => DB::table('content_posts')->where('content_item_id', $item->id)->where('platform', self::PLATFORM)->update($patch + ['updated_at' => now()]);

        try {
            $moved = array_values(array_filter(Guard::rules($item), fn ($i) => ! str_contains($i, 'version has lost its link')));
            if ($moved) throw new \RuntimeException('Not posted — ' . $moved[0]);
            $bytes = \App\Services\Media::get($item->video_url);
            if (! $bytes) throw new \RuntimeException('The reel could not be read.');
            // A description can carry a link, so it gets the Facebook words (which have the tracked one).
            $words = (string) (($item->variants ?? [])['facebook'] ?? ($item->variants ?? [])['instagram'] ?? $item->title);
            [$id, $link] = self::upload($bytes, ['title' => $title !== '' ? $title : (string) $item->title, 'description' => $words . (str_contains(mb_strtolower($words), '#shorts') ? '' : "\n\n#Shorts"), 'privacy' => $privacy, 'portrait' => true]);
        } catch (\Throwable $e) {
            $why = Str::limit($e->getMessage(), 400, '…');
            $row(['status' => 'failed', 'error' => $why]);

            return $fail($why);
        }
        $row(['status' => 'posted', 'external_id' => $id, 'permalink' => $link, 'error' => null]);

        return ['status' => 'posted', 'permalink' => $link, 'error' => null];
    }

    /** Google's refusal, in words staff can act on. */
    private static function reason(\Illuminate\Http\Client\Response $r): string
    {
        $code = (string) ($r->json('error.errors.0.reason') ?? '');
        $said = self::scrub((string) ($r->json('error.message') ?? ''));

        return match (true) {
            $code === 'youtubeSignupRequired' => 'That Google account has no YouTube channel. Create it on youtube.com, then connect again.',
            $code === 'uploadLimitExceeded' => 'YouTube says this channel has uploaded too many videos for now. Try again tomorrow.',
            $code === 'quotaExceeded' || $code === 'dailyLimitExceeded' => 'The Google project\'s YouTube quota for today is used up. It resets at midnight Pacific time.',
            $code === 'accessNotConfigured' || str_contains($said, 'has not been used in project') => 'The YouTube Data API v3 is not switched on for the Google project. Enable it under APIs & Services → Library, wait a minute, and try again.',
            $code === 'insufficientPermissions' || $r->status() === 401 => 'YouTube no longer accepts the connection. Connect the channel again.',
            $code === 'invalidTitle' => 'YouTube refused the title. Shorten it or remove unusual characters.',
            $code === 'invalidDescription' => 'YouTube refused the description. Shorten it or remove unusual characters.',
            default => 'YouTube refused the upload' . ($said !== '' ? ': ' . Str::limit($said, 220, '…') : ' (HTTP ' . $r->status() . ').'),
        };
    }

    // ─── Tokens ────────────────────────────────────────────────────

    private static function stored(): ?array
    {
        $raw = DB::table('settings')->where('key', self::KEY)->value('value');
        if (! $raw) return null;
        try {
            $s = json_decode(Crypt::decryptString((string) json_decode((string) $raw, true)), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($s) && ! empty($s['refresh_token']) ? $s : null;
    }

    private static function save(array $s): void
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode(Crypt::encryptString(json_encode($s))), 'updated_at' => now()]);
    }

    private static function tokens(array $grant): array
    {
        $r = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(20)->post(self::TOKEN, $grant + [
            'client_id' => config('services.youtube.client_id'), 'client_secret' => config('services.youtube.client_secret'),
        ]);
        $j = (array) $r->json();
        if (! $r->successful() || empty($j['access_token'])) {
            $why = (string) ($j['error_description'] ?? $j['error'] ?? 'HTTP ' . $r->status());
            throw new \RuntimeException(($j['error'] ?? '') === 'invalid_grant'
                ? 'Google no longer accepts the connection. Connect the channel again.'
                : 'Google would not connect the account: ' . self::scrub($why));
        }

        return array_filter(['access_token' => (string) $j['access_token'], 'refresh_token' => $j['refresh_token'] ?? null, 'scope' => (string) ($j['scope'] ?? '')])
            + ['access_expires_at' => now()->addSeconds(max(60, (int) ($j['expires_in'] ?? 3600)))->toIso8601String()];
    }

    /** A token that works now. The refresh token stays the same; only the access token is renewed. */
    private static function token(): string
    {
        $s = self::stored();
        if (! $s) throw new \RuntimeException('No YouTube channel is connected.');
        if (! empty($s['access_token']) && now()->addMinutes(5)->lt($s['access_expires_at'])) return $s['access_token'];

        return Cache::lock('agents.youtube.refresh', 30)->block(10, function () {
            $s = self::stored();
            if (! $s) throw new \RuntimeException('No YouTube channel is connected.');
            if (! empty($s['access_token']) && now()->addMinutes(5)->lt($s['access_expires_at'])) return $s['access_token'];
            $t = self::tokens(['grant_type' => 'refresh_token', 'refresh_token' => $s['refresh_token']]);
            self::save($t + $s);

            return $t['access_token'];
        });
    }

    /** No token or secret ever reaches a log line or a stored error. */
    private static function scrub(string $s): string
    {
        $st = self::stored();
        foreach (array_filter([(string) config('services.youtube.client_secret'), $st['access_token'] ?? '', $st['refresh_token'] ?? '']) as $secret) $s = str_replace($secret, '<secret>', $s);

        return $s;
    }
}
