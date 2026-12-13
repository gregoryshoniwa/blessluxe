<?php

namespace App\Services;

use App\Models\Affiliate;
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
 * Only a LINKED chat may draft: a staff account (link made on the admin page, `linkFor`) or an
 * active AFFILIATE while their own pieces are switched on (link made in My pieces,
 * `linkForAffiliate`) — linked by pressing Start on a one-time link, never by anything the chat
 * itself says. Anyone else's photos are ignored. An affiliate's draft is THEIR piece
 * (`QuickSeries::$seller`), with their own suppliers and markup, read at the same price as their
 * other AI helpers (free AI credit first, then store credit — given back if nothing comes of it),
 * and it waits in My pieces → Drafts.
 *
 * A post comes in pieces: each photo of an album is its own message, and the caption is often a
 * separate message after them. Everything a staff chat sends is gathered (`receive`) and drafted as
 * one post once it has photos AND words.
 */
class TelegramDrafts
{
    public const MAX_PHOTOS = 6;
    /** Seconds waited after a forwarded message for the rest of its post — the album's other photos, the caption (tests set 0). */
    public static int $quiet = 6;
    /** Minutes before photos nobody sent words for are drafted from the photos alone. */
    public const GIVE_UP = 3;
    public const PER_HOUR = 20;
    /** An affiliate's starting markup on a forwarded draft — the same as their quick form's default. */
    public const AFFILIATE_SUMS = ['margin' => 30, 'fixed' => 0];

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

    /** The address that links an AFFILIATE's Telegram, for drafts of their own pieces. */
    public static function linkForAffiliate(string $affiliateId): ?string
    {
        $bot = TelegramTell::bot();
        if (! $bot) return null;
        TelegramTell::ensureWebhook();
        $code = 'staff' . Str::random(32);
        Cache::put('telegram.staff:' . $code, ['affiliate' => $affiliateId], now()->addMinutes(30));

        return "https://t.me/{$bot}?start={$code}";
    }

    /** Is this affiliate allowed to draft right now? Null = yes, else why not. */
    private static function affiliateProblem(?Affiliate $a): ?string
    {
        if (! $a || $a->status !== 'active') return 'Your affiliate account is not active, so forwards no longer make drafts.';
        if (! AffiliateOwn::settings()['enabled']) return 'Adding your own pieces isn\'t open at the moment.';

        return null;
    }

    /** "/start staff…" — true when it was a drafting link (answered here), false when it is someone else's /start. */
    public static function start(string $chat, string $code, string $first): bool
    {
        if (! str_starts_with($code, 'staff')) return false;
        $who = Cache::pull('telegram.staff:' . $code);
        if (is_array($who) && isset($who['affiliate'])) {
            $a = Affiliate::find($who['affiliate']);
            if ($why = self::affiliateProblem($a)) { TelegramPosts::direct($chat, null, e($why), null); return true; }
            DB::table('telegram_staff_chats')->updateOrInsert(['chat_id' => $chat], [
                'user_id' => null, 'affiliate_id' => $a->id, 'first_name' => $first ?: null, 'updated_at' => now(), 'created_at' => now(),
            ]);
            TelegramPosts::direct($chat, null, "Linked to your BLESSLUXE shop <b>" . e($a->name ?: $a->code) . "</b> ✅\n\nForward me a supplier's post — its photos and its caption (they can come as separate messages) — and I'll save it as a <b>draft</b> of your own piece, in My pieces → Drafts. Nothing goes on sale until you publish it.\n\nEach post read costs " . AffiliateOwn::money(AffiliateOwn::settings()['ai_cents']) . " from your AI credit, like the form's AI helpers. Send /unlink to stop.", null);

            return true;
        }
        $userId = is_array($who) ? ($who['user'] ?? null) : $who;
        $user = $userId ? User::find($userId) : null;
        if (! $user || ! ($user->is_active ?? true)) {
            TelegramPosts::direct($chat, null, 'That link has expired. Make a new one on the admin page: Quick process → Series → Link my Telegram.', null);

            return true;
        }
        DB::table('telegram_staff_chats')->updateOrInsert(['chat_id' => $chat], [
            'user_id' => $user->id, 'affiliate_id' => null, 'first_name' => $first ?: null, 'updated_at' => now(), 'created_at' => now(),
        ]);
        TelegramPosts::direct($chat, null, "Linked to " . e($user->name ?: $user->email) . " ✅\n\nForward me a supplier's post — its photos and its caption (they can come as separate messages), from any channel or group — and I'll save it as a <b>draft series</b> for you to check and publish. Nothing goes on sale from here.\n\nSend /unlink to stop.", null);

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

    /**
     * A message from a linked staff chat. A forwarded post rarely comes as one message — the photos
     * (one message each in an album) and the caption arrive separately, sometimes seconds apart — so
     * EVERYTHING the chat sends is gathered into one batch (`telegram_staff_chats.batch`). The message
     * still the last after `$quiet` seconds decides: photos AND words → drafted as one; only one of
     * the two → it asks for the other and waits. `/draft` drafts what is there now, `/cancel` throws
     * it away, and `sweep()` (every five minutes) drafts photos nobody sent words for after `GIVE_UP`.
     */
    public static function receive(object $staff, array $m): void
    {
        $chat = (string) $staff->chat_id;
        $text = trim((string) ($m['caption'] ?? $m['text'] ?? ''));
        if (preg_match('~^/draft\b~i', $text)) { self::flush($chat, true); return; }
        if (preg_match('~^/cancel\b~i', $text)) {
            DB::table('telegram_staff_chats')->where('chat_id', $chat)->update(['batch' => null, 'batch_at' => null, 'updated_at' => now()]);
            TelegramPosts::direct($chat, null, 'Cleared. Forward the next post when you are ready.', null);

            return;
        }
        $photo = self::photoId($m);
        if (! $photo && $text === '') return;            // a video, a sticker: nothing to read (the album's photos still count)

        $part = array_filter(['photo' => $photo, 'text' => $text !== '' ? Str::limit($text, 2000, '') : null, 'origin' => self::origin($m)]);
        $mine = Cache::lock('telegram.batch:' . $chat, 10)->block(5, function () use ($chat, $part) {
            $row = self::staffChat($chat);
            $batch = $row?->batch ? (json_decode($row->batch, true) ?: []) : [];
            $batch['parts'][] = $part;
            $seq = (int) ($row->batch_seq ?? 0) + 1;
            DB::table('telegram_staff_chats')->where('chat_id', $chat)->update(['batch' => json_encode($batch), 'batch_seq' => $seq, 'batch_at' => now(), 'updated_at' => now()]);

            return $seq;
        });
        if (self::$quiet > 0) sleep(self::$quiet);
        if ((int) DB::table('telegram_staff_chats')->where('chat_id', $chat)->value('batch_seq') !== $mine) return;     // a later message decides
        self::flush($chat, false);
    }

    /**
     * Draft the batch when it is a whole post (or `$now`, when staff said so); otherwise ask, once,
     * for what is missing.
     */
    public static function flush(string $chat, bool $now): void
    {
        $take = Cache::lock('telegram.batch:' . $chat, 10)->block(5, function () use ($chat, $now) {
            $row = self::staffChat($chat);
            $batch = $row?->batch ? (json_decode($row->batch, true) ?: []) : [];
            $parts = $batch['parts'] ?? [];
            $photos = array_values(array_unique(array_filter(array_column($parts, 'photo'))));
            $texts = array_values(array_unique(array_filter(array_column($parts, 'text'))));
            if (! $parts) return $now ? ['say' => 'There is nothing waiting. Forward a supplier\'s post — its photos and its caption.'] : null;
            if ($photos && ($texts || $now)) {
                DB::table('telegram_staff_chats')->where('chat_id', $chat)->update(['batch' => null, 'batch_at' => null, 'updated_at' => now()]);

                return ['draft' => [$photos, implode("\n", $texts), collect($parts)->pluck('origin')->filter()->first()]];
            }
            $ask = $photos ? 'photos' : 'words';
            if (($batch['asked'] ?? null) === $ask && ! $now) return null;
            $batch['asked'] = $ask;
            DB::table('telegram_staff_chats')->where('chat_id', $chat)->update(['batch' => json_encode($batch), 'updated_at' => now()]);

            return ['say' => $photos
                ? 'Got ' . count($photos) . ' photo' . (count($photos) === 1 ? '' : 's') . ". Now forward the caption with the price and sizes — or just type them, e.g. <i>Seri \$53, 44-50</i>.\n\nSend /draft to read the photos alone, /cancel to start again."
                : 'Got the words. Now forward the post\'s photos. /cancel starts again.'];
        });
        if (! $take) return;
        if (isset($take['say'])) { TelegramPosts::direct($chat, null, $take['say'], null); return; }
        $staff = self::staffChat($chat);
        if ($staff) self::draft($staff, ...$take['draft']);
    }

    /** Photos nobody sent words for are drafted from the photos alone after `GIVE_UP` minutes; words without photos are dropped after an hour. */
    public static function sweep(): int
    {
        $n = 0;
        foreach (DB::table('telegram_staff_chats')->whereNotNull('batch')->where('batch_at', '<', now()->subMinutes(self::GIVE_UP))->get() as $row) {
            $parts = (json_decode($row->batch, true) ?: [])['parts'] ?? [];
            if (array_filter(array_column($parts, 'photo'))) { self::flush((string) $row->chat_id, true); $n++; }
            elseif (\Illuminate\Support\Carbon::parse($row->batch_at)->lt(now()->subHour())) {
                DB::table('telegram_staff_chats')->where('id', $row->id)->update(['batch' => null, 'batch_at' => null]);
            }
        }

        return $n;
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

    /**
     * A supplier's phone / WhatsApp number in some words (a caption, a channel's description), as
     * "+<digits>", or null. Only what clearly IS a number: a wa.me link, an international number
     * (+90… / 0090…), a number right after "WhatsApp" / "tel" / 📞, or a Turkish mobile (05xx…) —
     * never a size run ("44-46-48-50") or a product code.
     */
    public static function phoneIn(string $text): ?string
    {
        if ($text === '') return null;
        $digits = fn (string $n) => preg_replace('~\D~', '', $n);
        $ok = fn (string $d) => strlen($d) >= 9 && strlen($d) <= 15;
        if (preg_match('~(?:wa\.me/|whatsapp\.com/send\?phone=)\+?(\d{8,15})~i', $text, $m)) return '+' . $m[1];
        if (preg_match('~(?:whats\s?app|wh?ats?app|\bwp\b|\bwa\b|\btel\b|phone|call|iletişim|numara|📞|☎️?|📱|📲)[^\d+]{0,25}(\+?\d[\d\s().-]{7,18}\d)~iu', $text, $m) && $ok($d = $digits($m[1]))) {
            return '+' . self::international($d);
        }
        if (preg_match('~(?<![\d])(?:\+|00)\d[\d\s().-]{7,18}\d~', $text, $m) && $ok($d = $digits($m[0]))) return '+' . self::international($d);
        if (preg_match('~(?<![\d])0?5\d{2}[\s.-]?\d{3}[\s.-]?\d{2}[\s.-]?\d{2}(?![\d])~', $text, $m)) return '+90' . ltrim($digits($m[0]), '0');

        return null;
    }

    private static function international(string $d): string
    {
        if (str_starts_with($d, '00')) return substr($d, 2);
        if (preg_match('~^05\d{9}$~', $d)) return '90' . substr($d, 1);      // a Turkish mobile written the local way

        return $d;
    }

    /** Download the photos, read them, save the draft, and answer in the chat. */
    private static function draft(object $staff, array $fileIds, string $text, ?array $origin): void
    {
        $chat = (string) $staff->chat_id;
        $site = rtrim((string) config('app.url'), '/');
        $affiliate = ($staff->affiliate_id ?? null) ? Affiliate::find($staff->affiliate_id) : null;
        if (($staff->affiliate_id ?? null) && ($why = self::affiliateProblem($affiliate))) { TelegramPosts::direct($chat, null, e($why), null); return; }
        $open = fn (string $id) => $affiliate ? "{$site}/affiliate/{$affiliate->code}/dashboard?tab=own&drafts=1" : "{$site}/admin/quick?edit={$id}";

        // The same post forwarded twice opens the first draft (each shop's own).
        if ($origin['ref'] ?? null) {
            $had = Product::withoutGlobalScopes()->where('metadata->telegram_post', $origin['ref'])
                ->when($affiliate, fn ($q) => $q->where('owner_affiliate_id', $affiliate->id), fn ($q) => $q->whereNull('owner_affiliate_id'))->value('id');
            if ($had) {
                TelegramPosts::direct($chat, null, 'That post is already a draft.', ['text' => 'Open it', 'url' => $open($had)]);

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

        // An affiliate pays for the read as for any AI helper; given back below if nothing comes of it.
        $charge = null;
        if ($affiliate) {
            try {
                $charge = AffiliateOwn::chargeAi($affiliate, 'telegram');
            } catch (NotEnoughCredit $e) {
                TelegramPosts::direct($chat, null, e($e->getMessage()), ['text' => 'My pieces', 'url' => "{$site}/affiliate/{$affiliate->code}/dashboard?tab=own"]);

                return;
            }
        }

        // Their number: the caption, else the channel's own description (where suppliers put their WhatsApp).
        $phone = self::phoneIn($text) ?? (($origin['username'] ?? null) ? self::phoneIn(TelegramChannels::about($origin['username'])['description']) : null);
        $supplier = ['name' => $origin['name'] ?? '', 'link' => ($origin['username'] ?? null) ? 'https://t.me/' . $origin['username'] : null, 'phone' => $phone];
        if ($affiliate) {
            QuickSeries::$seller = ['affiliate_id' => $affiliate->id, 'courier_id' => null];
            if (trim((string) $supplier['name']) === '') $supplier['name'] = 'Telegram supplier';
        }
        try {
            $r = self::fromPhotos($images, $text, $supplier, array_filter([
                'telegram_post' => $origin['ref'] ?? null,
                'telegram_forward' => array_filter(['by' => $staff->user_id ? (int) $staff->user_id : null, 'affiliate' => $affiliate?->id, 'at' => now()->toIso8601String(), 'from' => $origin['name'] ?? null]),
            ]), $affiliate ? self::AFFILIATE_SUMS : null);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => 'That could not be drafted just now. Try again in a minute.'];
        } finally {
            QuickSeries::$seller = null;
        }
        DB::table('telegram_staff_chats')->where('chat_id', $chat)->update(['last_draft_at' => now(), 'updated_at' => now()]);
        if (! $r['ok']) {
            if ($charge) AffiliateOwn::refundAi($affiliate, $charge);
            TelegramPosts::direct($chat, null, e($r['error']) . ($charge ? "\n\nNothing was charged for it." : ''), null);

            return;
        }
        TelegramPosts::direct($chat, null,
            "📝 <b>Draft saved — not on sale</b>\n\n<b>" . e($r['title']) . "</b>\nCost $" . number_format($r['cost'], 2) . " → price $" . number_format($r['price'] / 100, 2)
            . "\nSizes " . e(implode(' · ', array_map(fn ($run) => $run[0] . '–' . end($run), $r['runs'])))
            . ($r['supplier'] ? "\nSupplier " . e($r['supplier']) . ($r['phone'] ? ' · ' . e($r['phone']) : ' · no number found — add it in the draft') : '')
            . ($r['note'] ? "\n\n<i>The reader was unsure: " . e($r['note']) . '</i>' : '')
            . ($affiliate ? "\nYour markup " . self::AFFILIATE_SUMS['margin'] . "% — change it in the draft." : '')
            . "\n\nCheck it, then publish.",
            ['text' => 'Check and publish', 'url' => $open($r['product_id'])]);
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
     * @param array{name?: string, link?: ?string, phone?: ?string} $supplier  where it came from, used when the reader finds no supplier
     * @return array{ok: true, product_id: string, title: string, cost: float, price: int, runs: array, supplier: ?string, note: ?string}|array{ok: false, error: string}
     */
    public static function fromPhotos(array $photos, string $text, array $supplier = [], array $meta = [], ?array $sums = null): array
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
            // The supplier's own WORDS are the authority on the price and the sizes; the pictures on what the piece is.
            if ($text !== '') {
                $more = self::readCaption($text);
                if ($more['cost'] !== null) $read['cost'] = $more['cost'];
                if ($runs = QuickSeries::cleanRuns($more['size_runs'], 1)) $read['size_runs'] = $runs;
                if ($more['single_price'] !== null) $read['single_price'] = $more['single_price'];
                if ($read['title'] === '' && $more['title'] !== '') $read['title'] = $more['title'];
            }
            $runs = QuickSeries::cleanRuns($read['size_runs']);
            if ($read['title'] === '' || ! $read['cost'] || ! $runs) {
                return ['ok' => false, 'error' => 'The post could not be read well enough to draft it (' . implode(', ', array_filter([$read['title'] === '' ? 'no name' : null, ! $read['cost'] ? 'no price' : null, ! $runs ? 'no size run' : null])) . '). Screenshot it into Quick process → Series instead, or forward a post whose caption says the price and sizes.'];
            }
            $defaults = array_merge(QuickSeries::settings(), $sums ?? []);
            $supplierName = $read['supplier']['name'] ?: ($supplier['name'] ?? '') ?: null;
            $r = QuickSeries::create([
                'title' => $read['title'], 'description' => $read['description'], 'cost' => $read['cost'], 'margin' => $defaults['margin'], 'fixed' => $defaults['fixed'],
                'weight' => $read['weight'], 'ship_rate' => $defaults['ship_rate'], 'single_price' => $read['single_price'], 'single_too' => false,
                'reference' => $read['reference'], 'ai_cost' => $read['ai_cost'], 'origin' => $read['origin'],
                'supplier' => ['id' => $read['supplier']['id'], 'name' => $supplierName, 'phone' => $read['supplier']['phone'] ?: (self::phoneIn($text) ?? ($supplier['phone'] ?? null)), 'link' => $supplier['link'] ?? null],
                'size_runs' => $runs, 'catalogue_ids' => $read['catalogue_ids'], 'publish' => false,
            ], $files);
            if ($meta) {
                $p = Product::withoutGlobalScopes()->find($r['product_id']);
                $p?->update(['metadata' => array_merge((array) $p->metadata, $meta)]);
            }

            return ['ok' => true, 'product_id' => $r['product_id'], 'title' => $read['title'], 'cost' => (float) $read['cost'], 'price' => (int) $r['price'],
                'runs' => $runs, 'supplier' => $supplierName, 'phone' => \App\Models\Supplier::whereKey(Product::withoutGlobalScopes()->whereKey($r['product_id'])->value('supplier_id'))->value('phone'), 'note' => $read['note'] ?: null];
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
                'You read a clothing wholesaler\'s Telegram caption (often Turkish-English, with emoji inside words: "Z💎PRİCE" is PRICE, "İ💎SİZE" is SIZE). '
                . 'COST: "Seri"/"serie"/"series price"/"PRICE"/"fiyat" = the price PER PIECE when buying the whole size run — that is the cost. "One piece"/"tek"/"single" = the single price. A number with $ or "usd" next to it is dollars; "12$" is 12. '
                . 'SIZES: list every size of each run. "44-46-48-50" is one run [44,46,48,50]. "38-44" with no count is the even sizes [38,40,42,44]. "S-XL" is [S,M,L,XL]. '
                . 'Children\'s ages: "4-14 years 6 pieces" is six ages evenly spread from 4 to 14 → ["4Y","6Y","8Y","10Y","12Y","14Y"]; "2-8 yaş 4 adet" → ["2Y","4Y","6Y","8Y"]. If a piece count is given, the run has exactly that many sizes. '
                . 'A code like "CODE = 9196" is the supplier\'s reference, not a price. Give the garment a short shop name in English (e.g. "Pleated Evening Dress", "Boys\' Cargo Set"), or "" if the caption does not say what it is. '
                . 'Reply with JSON only: {"title": string, "cost": number|null, "single_price": number|null, "size_runs": [[string]]}',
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
