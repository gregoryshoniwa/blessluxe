<?php

namespace App\Services;

use App\Models\PackCampaign;
use App\Models\PackSlot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A series' news on Telegram, to ONE person — the same five moments WhatsApp gets
 * (your size is held · another size was taken · time to pay · a reminder · it closed),
 * as the channel's own post: the photo, the size board, a button. The owner asked for
 * it the day the WhatsApp tick shipped (12 Dec 2026).
 *
 * Telegram's rule is the opposite of WhatsApp's: a bot may write to anyone who pressed
 * START on it, for free, with no template — and to nobody else. So:
 *
 *   - Someone holding a size presses "Tell me on Telegram". We make a one-time code
 *     (cache, 30 minutes) that says whose sizes it is for, and send them to
 *     t.me/<bot>?start=<code>. Pressing Start there sends us "/start <code>" — that
 *     message is the proof, and the only way a chat is ever linked. The browser never
 *     names a chat, and a chat can't claim someone else's sizes without their code.
 *   - Telegram calls /api/store/telegram/webhook; it is trusted only by the secret
 *     header we gave Telegram when registering the address (derived from APP_KEY —
 *     nothing new to configure). The address is registered by itself the first time
 *     a link is made, or by `php artisan telegram:sync --webhook`.
 *   - "/stop" in the bot's chat ends it; so does the switch on the series page.
 *   - Every message is once (`telegram_tells.idem_key`, claimed before Telegram is
 *     called) and written by code from the live records — no model is asked.
 *   - We keep the chat's id and the first name Telegram shows. Nothing is bought there.
 */
class TelegramTell
{
    public static function on(): bool
    {
        return (bool) config('services.telegram.posts', true) && trim((string) config('services.telegram.bot_token')) !== '';
    }

    /** The header Telegram must send back with every update. */
    public static function secret(): string
    {
        return substr(hash_hmac('sha256', 'telegram-webhook', (string) config('app.key')), 0, 48);
    }

    /** Tell Telegram where to send what people write to the bot. Once is enough; it is remembered. */
    public static function ensureWebhook(bool $force = false): bool
    {
        if (! self::on()) return false;
        $url = rtrim((string) config('app.url'), '/') . '/api/store/telegram/webhook';
        if (! str_starts_with($url, 'https://')) return false;      // Telegram only calls https — never from a laptop
        if (! $force && Cache::get('telegram.webhook') === $url) return true;
        $r = TelegramPosts::api('setWebhook', ['url' => $url, 'secret_token' => self::secret(), 'allowed_updates' => json_encode(['message'])]);
        if ($r['ok']) Cache::forever('telegram.webhook', $url);
        else Log::warning('[telegram] the webhook could not be set', ['error' => $r['error']]);

        return $r['ok'];
    }

    /** The bot's @name (asked once a day). */
    public static function bot(): ?string
    {
        if (! self::on()) return null;
        $name = Cache::remember('telegram.bot_name', 86400, fn () => (string) (TelegramPosts::api('getMe', [])['result']['username'] ?? ''));
        if ($name === '') Cache::forget('telegram.bot_name');

        return $name !== '' ? $name : null;
    }

    /**
     * The address that links this person's Telegram to their sizes: pressing Start there is the proof.
     * Null when the bot can't be used here.
     */
    public static function linkFor(?string $customerId, ?string $holderToken, string $campaignId): ?string
    {
        $bot = self::bot();
        if (! $bot || (! $customerId && ! $holderToken) || ! self::ensureWebhook()) return null;
        $code = Str::random(40);
        Cache::put('telegram.link:' . $code, ['customer_id' => $customerId, 'holder_token' => $holderToken, 'campaign_id' => $campaignId], 1800);

        return 'https://t.me/' . $bot . '?start=' . $code;
    }

    /** The chat that hears about this size, if its holder linked one and hasn't stopped it. */
    public static function contactFor(PackSlot|\stdClass $slot): ?object
    {
        if (! self::on() || (! $slot->customer_id && ! $slot->holder_token)) return null;

        return DB::table('telegram_contacts')->whereNull('stopped_at')->where(function ($q) use ($slot) {
            if ($slot->customer_id) $q->orWhere('customer_id', $slot->customer_id);
            if ($slot->holder_token) $q->orWhere('holder_token', $slot->holder_token);
        })->orderByDesc('id')->first();
    }

    /** For the page: true | false, or null when Telegram can't be offered (no bot here, or none of these sizes is theirs). */
    public static function has(iterable $mine): ?bool
    {
        if (! self::on()) return null;
        $any = false;
        foreach ($mine as $s) {
            $any = true;
            if (self::contactFor($s)) return true;
        }

        return $any ? false : null;
    }

    /** The switch on the series page, turned off. */
    public static function stop(iterable $mine): void
    {
        foreach ($mine as $s) {
            if ($c = self::contactFor($s)) DB::table('telegram_contacts')->where('id', $c->id)->update(['stopped_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * One piece of news to whoever holds this size: `$lead` in bold, then the series as the channel shows it
     * (photo, price, the size board), and a button. Once per `$idem` per chat.
     */
    public static function tell(PackSlot|\stdClass $slot, PackCampaign $campaign, string $kind, string $lead, string $button, string $url, string $idem): bool
    {
        $contact = self::contactFor($slot);
        if (! $contact) return false;
        $key = 'tg-' . $idem . '-' . $contact->chat_id;
        try {
            DB::table('telegram_tells')->insert(['idem_key' => $key, 'chat_id' => $contact->chat_id, 'kind' => $kind, 'created_at' => now()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return false;   // already said
        }

        $post = TelegramPosts::compose($campaign, true);
        $head = '<b>' . htmlspecialchars($lead, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b>';
        $caption = $post && $post['open'] ? $head . "\n\n" . $post['caption'] : $head;
        if (mb_strlen(strip_tags($caption)) > 1000) $caption = $head;      // a photo's caption has a limit: the news matters most
        $r = TelegramPosts::direct($contact->chat_id, $post['photo'] ?? null, $caption, ['text' => $button, 'url' => $url]);
        DB::table('telegram_tells')->where('idem_key', $key)->update(['ok' => $r['ok'], 'error' => $r['ok'] ? null : Str::limit($r['error'], 280)]);
        // They blocked the bot or deleted the chat: stop trying.
        if (! $r['ok'] && preg_match('/blocked|deactivated|chat not found/i', $r['error'])) {
            DB::table('telegram_contacts')->where('id', $contact->id)->update(['stopped_at' => now(), 'updated_at' => now()]);
        }

        return $r['ok'];
    }

    /**
     * A plain message — no series post — to the chat an account (or a guest's browser) linked: "your order is
     * ready to collect". Once per `$idem` per chat. Only reaches someone who pressed Start on the bot.
     */
    public static function note(?string $customerId, ?string $holderToken, string $kind, string $html, string $button, string $url, string $idem): bool
    {
        $contact = self::contactFor((object) ['customer_id' => $customerId, 'holder_token' => $holderToken]);
        if (! $contact) return false;
        $key = 'tg-' . $idem . '-' . $contact->chat_id;
        try {
            DB::table('telegram_tells')->insert(['idem_key' => $key, 'chat_id' => $contact->chat_id, 'kind' => $kind, 'created_at' => now()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return false;
        }
        $r = TelegramPosts::direct($contact->chat_id, null, $html, ['text' => $button, 'url' => $url]);
        DB::table('telegram_tells')->where('idem_key', $key)->update(['ok' => $r['ok'], 'error' => $r['ok'] ? null : Str::limit($r['error'], 280)]);
        if (! $r['ok'] && preg_match('/blocked|deactivated|chat not found/i', $r['error'])) {
            DB::table('telegram_contacts')->where('id', $contact->id)->update(['stopped_at' => now(), 'updated_at' => now()]);
        }

        return $r['ok'];
    }

    /** What someone wrote to the bot (Telegram's update). Only /start <code> and /stop mean anything. */
    public static function receive(array $update): void
    {
        $m = $update['message'] ?? null;
        $chat = (string) ($m['chat']['id'] ?? '');
        if (! is_array($m) || $chat === '' || ($m['chat']['type'] ?? '') !== 'private') return;
        $text = trim((string) ($m['text'] ?? ''));
        $first = Str::limit(trim((string) ($m['from']['first_name'] ?? '')), 80, '');
        $site = rtrim((string) config('app.url'), '/');

        // Staff: a supplier's post forwarded here becomes a draft series (TelegramDrafts).
        if (preg_match('~^/start\s+(staff[A-Za-z0-9]{20,60})~', $text, $s) && TelegramDrafts::start($chat, $s[1], $first)) return;
        if ($staff = TelegramDrafts::staffChat($chat)) {
            if (preg_match('~^/unlink\b~i', $text)) { TelegramDrafts::unlink($chat); return; }
            if (! str_starts_with($text, '/') || preg_match('~^/(draft|cancel)\b~i', $text)) { TelegramDrafts::receive($staff, $m); return; }
        }

        if (preg_match('~^/stop\b~i', $text)) {
            DB::table('telegram_contacts')->where('chat_id', $chat)->update(['stopped_at' => now(), 'updated_at' => now()]);
            TelegramPosts::direct($chat, null, 'Done — no more series news here. You can switch it back on from any series you hold a size in.', null);

            return;
        }
        if (preg_match('~^/start(?:\s+([A-Za-z0-9_-]{20,64}))?~', $text, $x)) {
            $link = isset($x[1]) ? Cache::pull('telegram.link:' . $x[1]) : null;
            if (! is_array($link)) {
                TelegramPosts::direct($chat, null, "Hello" . ($first !== '' ? ' ' . htmlspecialchars($first, ENT_QUOTES, 'UTF-8') : '') . " 👋 This is BLESSLUXE's series assistant.\n\nTo get news about a size you are holding, open that series on our site and press <b>Tell me on Telegram</b> — it brings you back here.", ['text' => 'See the open series', 'url' => $site . '/shop/series']);

                return;
            }
            DB::table('telegram_contacts')->updateOrInsert(['chat_id' => $chat], [
                'customer_id' => $link['customer_id'] ?: null, 'holder_token' => $link['holder_token'] ?: null,
                'first_name' => $first ?: null, 'stopped_at' => null, 'updated_at' => now(), 'created_at' => now(),
            ]);
            TelegramPosts::direct($chat, null, "You're in ✅ We'll tell you here when another size is taken, when it's time to pay, and if anything changes. Send /stop at any time to end it.", null);
            // …and straight away, where their own sizes stand.
            $mine = PackSlot::where('pack_campaign_id', $link['campaign_id'])->where('status', 'reserved')
                ->where(function ($q) use ($link) {
                    if ($link['customer_id']) $q->orWhere('customer_id', $link['customer_id']);
                    if ($link['holder_token']) $q->orWhere('holder_token', $link['holder_token']);
                })->get();
            foreach ($mine as $slot) SeriesHolds::tellHeld($slot->id);
        }
    }
}
