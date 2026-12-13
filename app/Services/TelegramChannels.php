<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reading a supplier's PUBLIC Telegram channel.
 *
 * Telegram publishes every public channel as an ordinary web page (t.me/s/<name>) — no
 * account, no bot, no key. That page is all this reads. What it cannot do, on purpose:
 *
 *  - a PRIVATE channel or group has no such page; the only ways in are a bot the channel's
 *    owner adds, or automating a personal Telegram login — which Telegram bans accounts for.
 *    For those, the owner forwards the post (or screenshots it into the Quick form).
 *  - it never joins, posts or messages anybody.
 *
 * The page is someone else's HTML and can change: every read is defensive, and a channel that
 * cannot be read says so in plain words rather than returning nothing.
 */
class TelegramChannels
{
    public const KEY = 'war_room.telegram';
    public const MAX_WATCHED = 12;

    /** Where Telegram serves a post's photos from. Nothing else is ever fetched as a "photo". */
    private const PHOTO_HOSTS = ['telegram.org', 'cdn-telegram.org', 'telesco.pe', 'telegram-cdn.org'];

    /** "@name", "t.me/name", "https://t.me/s/name/123" → "name"; null when it isn't a channel name. */
    public static function name(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if (preg_match('~t\.me/(?:s/)?([A-Za-z][A-Za-z0-9_]{3,31})~', $raw, $m)) return $m[1];
        $raw = ltrim($raw, '@');

        return preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $raw) ? $raw : null;
    }

    /**
     * The channel's newest posts, newest first.
     *
     * @return array{ok: bool, error?: string, title?: string, posts?: list<array{ref: string, id: int, at: ?string, text: string, photos: list<string>, video: bool}>}
     */
    public static function posts(string $channel, int $limit = 10, ?int $before = null): array
    {
        $channel = self::name($channel);
        if (! $channel) return ['ok' => false, 'error' => 'That is not a Telegram channel name. Give it as @name or its t.me link.'];
        try {
            $res = Http::timeout(10)->withoutRedirecting()->withHeaders(['Accept-Language' => 'en'])->get("https://t.me/s/{$channel}" . ($before ? "?before={$before}" : ''));
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Telegram could not be reached just now.'];
        }
        // A private channel, a group, or a name nobody has: Telegram sends the visitor away from the preview.
        if ($res->status() >= 300 && $res->status() < 400) return ['ok' => false, 'error' => "@{$channel} has no public page — it is private, a group, or does not exist. A private channel cannot be read from outside; forward its posts instead."];
        if (! $res->successful()) return ['ok' => false, 'error' => 'Telegram answered ' . $res->status() . ' for that channel.'];
        $html = $res->body();

        $posts = [];
        foreach (array_slice(preg_split('~<div class="tgme_widget_message_wrap~', $html), 1) as $block) {
            if (! preg_match('~data-post="' . preg_quote($channel, '~') . '/(\d+)"~i', $block, $id)) continue;
            $text = '';
            if (preg_match('~<div class="tgme_widget_message_text[^"]*"[^>]*>(.*?)</div>~s', $block, $t)) {
                $text = trim(html_entity_decode(strip_tags(preg_replace('~<br\s*/?>~i', "\n", $t[1])), ENT_QUOTES | ENT_HTML5));
            }
            preg_match_all('~tgme_widget_message_photo_wrap[^>]*background-image:url\(\'([^\']+)\'\)~', $block, $ph);
            preg_match('~<time[^>]*datetime="([^"]+)"~', $block, $at);
            $posts[] = [
                'ref' => $channel . '/' . $id[1], 'id' => (int) $id[1], 'at' => $at[1] ?? null, 'text' => Str::limit($text, 1500, '…'),
                'photos' => array_values(array_filter(array_unique($ph[1]), fn ($u) => self::isPhoto($u))),
                'video' => str_contains($block, 'tgme_widget_message_video'),
            ];
        }
        usort($posts, fn ($a, $b) => $b['id'] <=> $a['id']);
        preg_match('~<meta property="og:title" content="([^"]*)"~', $html, $title);

        return ['ok' => true, 'title' => html_entity_decode($title[1] ?? $channel, ENT_QUOTES | ENT_HTML5), 'posts' => array_slice($posts, 0, max(1, $limit))];
    }

    /** One post by its reference ("channel/123"), read again from Telegram. */
    /**
     * A public channel's own page: its title and description (where suppliers usually put their
     * WhatsApp number). Cached a day; empty when it has no public page.
     *
     * @return array{title: string, description: string}
     */
    public static function about(string $channel): array
    {
        $channel = self::name($channel);
        if (! $channel) return ['title' => '', 'description' => ''];

        return Cache::remember('telegram.about:' . strtolower($channel), 86400, function () use ($channel) {
            try {
                $res = Http::timeout(8)->withoutRedirecting()->withHeaders(['Accept-Language' => 'en'])->get("https://t.me/{$channel}");
            } catch (\Throwable $e) {
                return ['title' => '', 'description' => ''];
            }
            if (! $res->successful()) return ['title' => '', 'description' => ''];
            $html = $res->body();
            $desc = '';
            if (preg_match('~<div class="tgme_page_description[^"]*"[^>]*>(.*?)</div>~s', $html, $d)) {
                $desc = trim(html_entity_decode(strip_tags(preg_replace('~<br\s*/?>~i', "\n", preg_replace('~<a[^>]+href="([^"]+)"[^>]*>.*?</a>~s', ' $1 ', $d[1]))), ENT_QUOTES | ENT_HTML5));
            } elseif (preg_match('~<meta property="og:description" content="([^"]*)"~', $html, $d)) {
                $desc = html_entity_decode($d[1], ENT_QUOTES | ENT_HTML5);
            }
            preg_match('~<meta property="og:title" content="([^"]*)"~', $html, $t);

            return ['title' => html_entity_decode($t[1] ?? '', ENT_QUOTES | ENT_HTML5), 'description' => Str::limit($desc, 2000, '')];
        });
    }

    public static function post(string $ref): ?array
    {
        if (! preg_match('~^([A-Za-z][A-Za-z0-9_]{3,31})/(\d{1,12})$~', trim($ref), $m)) return null;
        $r = self::posts($m[1], 30, (int) $m[2] + 1);

        return collect($r['posts'] ?? [])->firstWhere('id', (int) $m[2]);
    }

    private static function isPhoto(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') return false;
        foreach (self::PHOTO_HOSTS as $ok) {
            if ($host === $ok || str_ends_with($host, '.' . $ok)) return true;
        }

        return false;
    }

    // ─── The channels the room keeps an eye on ─────────────────────────────

    /** @return array<string, int> channel => the newest post id already looked at */
    public static function watched(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);

        return is_array($saved) ? array_map('intval', $saved) : [];
    }

    private static function save(array $channels): void
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($channels), 'updated_at' => now()]);
    }

    /** Start watching a channel from where it is NOW — its old posts are not raised. Returns an error, or null. */
    public static function watch(string $channel): ?string
    {
        $channel = self::name($channel);
        if (! $channel) return 'That is not a Telegram channel name. Give it as @name or its t.me link.';
        $all = self::watched();
        if (isset($all[$channel])) return null;
        if (count($all) >= self::MAX_WATCHED) return 'The room watches at most ' . self::MAX_WATCHED . ' channels. Stop watching one first.';
        $r = self::posts($channel, 1);
        if (! $r['ok']) return $r['error'];
        $all[$channel] = (int) ($r['posts'][0]['id'] ?? 0);
        self::save($all);

        return null;
    }

    public static function unwatch(string $channel): void
    {
        $all = self::watched();
        unset($all[(string) self::name($channel)]);
        self::save($all);
    }

    /**
     * Posts WITH PHOTOS that appeared in the watched channels since the last look, oldest first;
     * the mark moves forward, so each post is handed out once.
     *
     * @return list<array> posts, each with `title` (the channel's name)
     */
    public static function fresh(int $perChannel = 4): array
    {
        $all = self::watched();
        $out = [];
        foreach ($all as $channel => $seen) {
            $r = self::posts($channel, 20);
            if (! $r['ok'] || ! $r['posts']) continue;
            $new = array_reverse(array_filter($r['posts'], fn ($p) => $p['id'] > $seen && $p['photos']));
            foreach (array_slice($new, 0, $perChannel) as $p) $out[] = $p + ['title' => $r['title']];
            $all[$channel] = max($seen, $r['posts'][0]['id']);
        }
        self::save($all);

        return $out;
    }
}
