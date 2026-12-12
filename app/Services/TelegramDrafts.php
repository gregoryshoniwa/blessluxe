<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A supplier's post FORWARDED to the shop's bot becomes a DRAFT series (the owner asked, Dec 2026).
 *
 * A bot can never see what a person is subscribed to, and can't read a private channel — but a
 * forward arrives with its photos, its caption and the channel it came from, from ANY channel or
 * group. So staff forward what they like, and this reads it with the Quick form's reader and saves
 * `QuickSeries::create(... publish: false)` — never published from here; they check and publish at
 * /admin/quick?edit=.
 *
 * Only a chat linked to a STAFF account may draft: linked by pressing Start on a one-time link made
 * on the admin page (`linkFor`), never by anything the chat itself says. Anyone else's photos are
 * ignored, as before.
 *
 * Albums: Telegram sends each photo of an album as its own message with one `media_group_id` (the
 * caption rides on one of them). Each part is added to the group in the cache; the part that is
 * still the last after a short quiet drafts the whole album, once.
 */
class TelegramDrafts
{
    public const MAX_PHOTOS = 6;
    /** Seconds an album's parts are waited for after the last one arrived (tests set 0). */
    public static int $albumQuiet = 4;
    public const PER_HOUR = 20;

    /** The address that links THIS staff member's Telegram: pressing Start there is the proof. */
    public static function linkFor(int $userId): ?string
    {
        $bot = TelegramTell::bot();
        if (! $bot) return null;
        TelegramTell::ensureWebhook();
        $code = 'staff' . Str::random(32);
        Cache::put('telegram.staff:' . $code, $userId, now()->addMinutes(30));

        return "https://t.me/{$bot}?start={$code}";
    }

    /** "/start staff…" — true when it was a staff link (answered here), false when it is someone else's /start. */
    public static function start(string $chat, string $code, string $first): bool
    {
        if (! str_starts_with($code, 'staff')) return false;
        $userId = Cache::pull('telegram.staff:' . $code);
        $user = $userId ? User::find($userId) : null;
        if (! $user || ! ($user->is_active ?? true)) {
            TelegramPosts::direct($chat, null, 'That link has expired. Make a new one on the admin page: Quick process → Series → Link my Telegram.', null);

            return true;
        }
        DB::table('telegram_staff_chats')->updateOrInsert(['chat_id' => $chat], [
            'user_id' => $user->id, 'first_name' => $first ?: null, 'updated_at' => now(), 'created_at' => now(),
        ]);
        TelegramPosts::direct($chat, null, "Linked to " . e($user->name ?: $user->email) . " ✅\n\nForward me a supplier's post — photos with their caption, from any channel or group — and I'll save it as a <b>draft series</b> for you to check and publish. Nothing goes on sale from here.\n\nSend /unlink to stop.", null);

        return true;
    }

    public static function staffChat(string $chat): ?object
    {
        return DB::table('telegram_staff_chats')->where('chat_id', $chat)->first();
    }

    public static function unlink(string $chat): void
    {
        DB::table('telegram_staff_chats')->where('chat_id', $chat)->delete();
        TelegramPosts::direct($chat, null, 'Unlinked. Forwards here no longer make drafts.', null);
    }

    /** A message from a linked staff chat. Photos → a draft (an album is gathered first); anything else → how to use it. */
    public static function receive(object $staff, array $m): void
    {
        $chat = (string) $staff->chat_id;
        $photo = self::photoId($m);
        if (! $photo) {
            TelegramPosts::direct($chat, null, "Forward me a supplier's post WITH its photos and I'll draft a series from it. /unlink stops this.", null);

            return;
        }
        $part = ['photo' => $photo, 'text' => trim((string) ($m['caption'] ?? '')), 'origin' => self::origin($m)];
        $group = (string) ($m['media_group_id'] ?? '');
        if ($group === '') {
            self::draft($staff, [$part['photo']], $part['text'], $part['origin']);

            return;
        }

        // An album: add this part, wait for the rest, and let the part that is still last do the work.
        $key = 'telegram.album:' . $chat . ':' . $group;
        $mine = Cache::lock($key . ':lock', 10)->block(5, function () use ($key, $part) {
            $parts = Cache::get($key, []);
            $parts[] = $part;
            Cache::put($key, $parts, now()->addMinutes(10));

            return count($parts);
        });
        if (self::$albumQuiet > 0) sleep(self::$albumQuiet);
        $parts = Cache::get($key, []);
        if (count($parts) !== $mine || ! Cache::add($key . ':done', 1, now()->addMinutes(10))) return;
        Cache::forget($key);
        $text = collect($parts)->pluck('text')->filter()->first() ?? '';
        $origin = collect($parts)->pluck('origin')->filter()->first();
        self::draft($staff, array_column($parts, 'photo'), $text, $origin);
    }

    /** The largest size of a photo, or an image sent as a file. */
    private static function photoId(array $m): ?string
    {
        if (! empty($m['photo']) && is_array($m['photo'])) {
            $best = collect($m['photo'])->sortByDesc(fn ($p) => (int) ($p['width'] ?? 0) * (int) ($p['height'] ?? 0))->first();

            return $best['file_id'] ?? null;
        }
        $doc = $m['document'] ?? null;
        if (is_array($doc) && str_starts_with((string) ($doc['mime_type'] ?? ''), 'image/')) return $doc['file_id'] ?? null;

        return null;
    }

    /**
     * Where a forward came from: a channel (title, @name, its post number), a group, or a person.
     * Telegram's newer `forward_origin`, with the older `forward_from_chat` as a fallback.
     *
     * @return array{name: string, username: ?string, ref: ?string}|null
     */
    private static function origin(array $m): ?array
    {
        $o = $m['forward_origin'] ?? null;
        $chat = is_array($o) ? ($o['chat'] ?? $o['sender_chat'] ?? null) : ($m['forward_from_chat'] ?? null);
        $postId = is_array($o) ? ($o['message_id'] ?? null) : ($m['forward_from_message_id'] ?? null);
        if (is_array($chat)) {
            $username = isset($chat['username']) ? (string) $chat['username'] : null;

            return [
                'name' => Str::limit(trim((string) ($chat['title'] ?? ($username ? '@' . $username : 'Telegram'))), 120, ''),
                'username' => $username,
                'ref' => $postId ? ($username ?: (string) ($chat['id'] ?? '')) . ':' . $postId : null,
            ];
        }
        $name = is_array($o) ? ($o['sender_user_name'] ?? trim(($o['sender_user']['first_name'] ?? '') . ' ' . ($o['sender_user']['last_name'] ?? ''))) : null;

        return $name ? ['name' => Str::limit(trim($name), 120, ''), 'username' => null, 'ref' => null] : null;
    }

    /** Download the photos, read them, save the draft, and answer in the chat. */
    private static function draft(object $staff, array $fileIds, string $text, ?array $origin): void
    {
        $chat = (string) $staff->chat_id;
        $site = rtrim((string) config('app.url'), '/');

        // The same post forwarded twice opens the first draft.
        if ($origin['ref'] ?? null) {
            $had = Product::withoutGlobalScopes()->where('metadata->telegram_post', $origin['ref'])->value('id');
            if ($had) {
                TelegramPosts::direct($chat, null, 'That post is already a draft.', ['text' => 'Open it', 'url' => "{$site}/admin/quick?edit={$had}"]);

                return;
            }
        }
        if (self::bump($chat) > self::PER_HOUR) {
            TelegramPosts::direct($chat, null, 'That is ' . self::PER_HOUR . ' drafts this hour — wait a little and forward it again.', null);

            return;
        }

        TelegramPosts::api('sendChatAction', ['chat_id' => $chat, 'action' => 'typing']);
        $images = [];
        foreach (array_slice(array_values(array_unique($fileIds)), 0, self::MAX_PHOTOS) as $id) {
            $bytes = TelegramPosts::file($id);
            if ($bytes !== null) $images[] = $bytes;
        }
        if (! $images) {
            TelegramPosts::direct($chat, null, 'I could not download those photos from Telegram. Forward the post again, or screenshot it into Quick process → Series.', null);

            return;
        }

        $supplier = ['name' => $origin['name'] ?? '', 'link' => ($origin['username'] ?? null) ? 'https://t.me/' . $origin['username'] : null];
        $r = self::fromPhotos($images, $text, $supplier, array_filter([
            'telegram_post' => $origin['ref'] ?? null,
            'telegram_forward' => ['by' => (int) $staff->user_id, 'at' => now()->toIso8601String(), 'from' => $origin['name'] ?? null],
        ]));
        DB::table('telegram_staff_chats')->where('chat_id', $chat)->update(['last_draft_at' => now(), 'updated_at' => now()]);
        if (! $r['ok']) {
            TelegramPosts::direct($chat, null, e($r['error']), null);

            return;
        }
        TelegramPosts::direct($chat, null,
            "📝 <b>Draft saved — not on sale</b>\n\n<b>" . e($r['title']) . "</b>\nCost $" . number_format($r['cost'], 2) . " → price $" . number_format($r['price'] / 100, 2)
            . "\nSizes " . e(implode(' · ', array_map(fn ($run) => $run[0] . '–' . end($run), $r['runs'])))
            . ($r['supplier'] ? "\nSupplier " . e($r['supplier']) : '')
            . ($r['note'] ? "\n\n<i>The reader was unsure: " . e($r['note']) . '</i>' : '')
            . "\n\nCheck it, then publish.",
            ['text' => 'Check and publish', 'url' => "{$site}/admin/quick?edit={$r['product_id']}"]);
    }

    private static function bump(string $chat): int
    {
        $k = 'telegram.draft-n:' . $chat . ':' . now()->format('YmdH');
        Cache::add($k, 0, now()->addHour());

        return (int) Cache::increment($k);
    }

    /**
     * Photos (bytes) + a caption → a DRAFT series, read by the Quick form's reader. Shared by the
     * War Room's "draft from a watched channel" and by forwards to the bot.
     *
     * @param list<string> $photos
     * @param array{name?: string, link?: ?string} $supplier  where it came from, used when the reader finds no supplier
     * @return array{ok: true, product_id: string, title: string, cost: float, price: int, runs: array, supplier: ?string, note: ?string}|array{ok: false, error: string}
     */
    public static function fromPhotos(array $photos, string $text, array $supplier = [], array $meta = []): array
    {
        $files = [];
        $temp = [];
        $images = [];
        try {
            foreach (array_slice($photos, 0, self::MAX_PHOTOS) as $bytes) {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
                if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) continue;
                $path = tempnam(sys_get_temp_dir(), 'tg');
                file_put_contents($path, $bytes);
                $temp[] = $path;
                $files[] = new UploadedFile($path, 'telegram.' . (['image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? 'jpg'), $mime, null, true);
                if (count($images) < 3) $images[] = ['base64' => base64_encode($bytes), 'mime' => $mime];
            }
            if (! $files) return ['ok' => false, 'error' => 'None of the photos could be read as a picture.'];

            // The reader is shown the pictures; the caption is read too, for what a picture cannot say.
            try {
                $read = QuickSeries::read($images);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'The AI reader could not read it just now (' . Str::limit($e->getMessage(), 160) . '). Try again in a minute, or screenshot it into Quick process → Series.'];
            }
            if ($text !== '' && ($read['cost'] === null || ! $read['size_runs'] || $read['title'] === '')) {
                $more = self::readCaption($text);
                $read['cost'] ??= $more['cost'];
                if (! $read['size_runs']) $read['size_runs'] = QuickSeries::cleanRuns($more['size_runs'], 1);
                $read['single_price'] ??= $more['single_price'];
                if ($read['title'] === '' && $more['title'] !== '') $read['title'] = $more['title'];
            }
            $runs = QuickSeries::cleanRuns($read['size_runs']);
            if ($read['title'] === '' || ! $read['cost'] || ! $runs) {
                return ['ok' => false, 'error' => 'The post could not be read well enough to draft it (' . implode(', ', array_filter([$read['title'] === '' ? 'no name' : null, ! $read['cost'] ? 'no price' : null, ! $runs ? 'no size run' : null])) . '). Screenshot it into Quick process → Series instead, or forward a post whose caption says the price and sizes.'];
            }
            $defaults = QuickSeries::settings();
            $supplierName = $read['supplier']['name'] ?: ($supplier['name'] ?? '') ?: null;
            $r = QuickSeries::create([
                'title' => $read['title'], 'description' => $read['description'], 'cost' => $read['cost'], 'margin' => $defaults['margin'], 'fixed' => $defaults['fixed'],
                'weight' => $read['weight'], 'ship_rate' => $defaults['ship_rate'], 'single_price' => $read['single_price'], 'single_too' => false,
                'reference' => $read['reference'], 'ai_cost' => $read['ai_cost'], 'origin' => $read['origin'],
                'supplier' => ['id' => $read['supplier']['id'], 'name' => $supplierName, 'phone' => $read['supplier']['phone'], 'link' => $supplier['link'] ?? null],
                'size_runs' => $runs, 'catalogue_ids' => $read['catalogue_ids'], 'publish' => false,
            ], $files);
            if ($meta) {
                $p = Product::withoutGlobalScopes()->find($r['product_id']);
                $p?->update(['metadata' => array_merge((array) $p->metadata, $meta)]);
            }

            return ['ok' => true, 'product_id' => $r['product_id'], 'title' => $read['title'], 'cost' => (float) $read['cost'], 'price' => (int) $r['price'],
                'runs' => $runs, 'supplier' => $supplierName, 'note' => $read['note'] ?: null];
        } finally {
            foreach ($temp as $t) @unlink($t);
        }
    }

    /** The post's words, for what the pictures did not show: the name, the run price and the sizes. Words only, a fraction of a cent. */
    private static function readCaption(string $text): array
    {
        try {
            AI\GeminiService::$usageContext = ['surface' => QuickSeries::surface()];
            $raw = app(AI\GeminiService::class)->generateText(
                'You read a clothing wholesaler\'s Telegram caption. "Seri"/"series price" = the price PER PIECE for the whole size run (the cost). "One piece"/"tek" = the single price. List each size run as a list of sizes. Give the garment a short shop name in English (e.g. "Linen Two-Piece Suit"), or "" if the caption does not say what it is. Reply with JSON only: {"title": string, "cost": number|null, "single_price": number|null, "size_runs": [[string]]}',
                Str::limit($text, 2000), ['json_mode' => true, 'temperature' => 0.1, 'max_output_tokens' => 400]);
            $d = json_decode(preg_replace('~^```(?:json)?|```$~m', '', trim($raw)), true) ?: [];
        } catch (\Throwable $e) {
            $d = [];
        } finally {
            AI\GeminiService::$usageContext = [];
        }

        return [
            'title' => Str::limit(trim((string) ($d['title'] ?? '')), 120, ''),
            'cost' => is_numeric($d['cost'] ?? null) ? round((float) $d['cost'], 2) : null,
            'single_price' => is_numeric($d['single_price'] ?? null) ? round((float) $d['single_price'], 2) : null,
            'size_runs' => (array) ($d['size_runs'] ?? []),
        ];
    }
}
