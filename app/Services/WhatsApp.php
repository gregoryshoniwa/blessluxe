<?php

namespace App\Services;

use App\Models\Order;
use App\Services\AI\AgentContext;
use App\Services\AI\ShoppingAgent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * WhatsApp Business Platform (Meta's Cloud API) — the one place it is wired.
 *
 * Meta's two rules shape everything here:
 *
 *  1. A REPLY IS FREE, A FIRST WORD IS NOT. For 24 hours after someone messages
 *     the number we may answer with ordinary text at no charge (`windowOpen`).
 *     Outside that window a message must be an approved TEMPLATE, is billed per
 *     delivery, and may only go to someone who asked for it (`opted_in_at`).
 *     `tell()` makes that choice so no caller has to.
 *
 *  2. STOP MEANS STOP. `opted_out_at` beats everything, including an open window.
 *
 * Nothing here may break a sale: every send is short-timed, logged and
 * swallowed. With no credentials in .env the whole service is a no-op.
 *
 * No queue worker runs in production, so the webhook answers Meta at once and
 * LUXE's reply is worked out after the response has gone (`defer()` in the
 * controller). Meta redelivers a webhook it thinks was missed — the unique
 * `wa_message_id` is what keeps LUXE from answering twice.
 */
class WhatsApp
{
    public const WINDOW_HOURS = 24;

    /** LUXE replies per number per hour. Every reply is a paid model call. */
    public const LUXE_REPLIES_PER_HOUR = 30;

    /** How far back a WhatsApp chat is replayed to LUXE as context. */
    public const HISTORY_HOURS = 12;

    private const STOP_WORDS  = ['stop', 'unsubscribe', 'opt out', 'optout', 'stop updates'];
    private const START_WORDS = ['start', 'subscribe', 'opt in', 'optin'];

    /**
     * What LUXE may do from WhatsApp. There is no browser session here, so
     * anything that needs a bag, a wishlist or a signed-in account is left out —
     * she sends the link and the shopper finishes on the site.
     */
    public const LUXE_TOOLS = ['search_products', 'view_product', 'check_inventory', 'get_recommendations', 'browse_website', 'check_order_status', 'set_reminder', 'ask_for_person', 'remember_customer', 'search_web', 'send_tutorial'];

    /** After a person replies from the inbox LUXE stays out of that chat this long (or until handed back). */
    public const LUXE_PAUSE_HOURS = 12;

    /** What WhatsApp accepts as a picture, and how big. */
    public const IMAGE_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
    public const IMAGE_MAX_KB = 5120;

    public static function configured(): bool
    {
        return filled(config('services.whatsapp.token')) && filled(config('services.whatsapp.phone_number_id'));
    }

    /**
     * A phone number as WhatsApp wants it: digits only, international.
     * "077 123 4567" and "+263 77 123 4567" are the same Zimbabwean number.
     * Null for anything that can't be one.
     */
    public static function phone(?string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $raw);
        if (str_starts_with($d, '00')) $d = substr($d, 2);
        if (strlen($d) === 10 && $d[0] === '0') $d = '263' . substr($d, 1);      // 0771234567
        elseif (strlen($d) === 9 && $d[0] === '7') $d = '263' . $d;              // 771234567
        return (strlen($d) >= 9 && strlen($d) <= 15 && $d[0] !== '0') ? $d : null;
    }

    public static function contact(string $phone): ?object
    {
        return DB::table('whatsapp_contacts')->where('phone', $phone)->first();
    }

    /** They asked for updates on this number (the checkout tick box, or sending START). */
    public static function optIn(?string $rawPhone, ?string $customerId = null, ?string $name = null): ?string
    {
        $phone = self::phone($rawPhone);
        if (! $phone) return null;
        $existing = self::contact($phone);
        DB::table('whatsapp_contacts')->updateOrInsert(['phone' => $phone], array_filter([
            'name'        => $existing?->name ?: ($name ? Str::limit(trim($name), 120, '') : null),
            'customer_id' => $customerId ?: $existing?->customer_id,
            'created_at'  => $existing ? null : now(),
        ]) + ['opted_in_at' => now(), 'opted_out_at' => null, 'updated_at' => now()]);

        return $phone;
    }

    public static function optOut(string $phone): void
    {
        DB::table('whatsapp_contacts')->where('phone', $phone)->update(['opted_out_at' => now(), 'opted_in_at' => null, 'updated_at' => now()]);
    }

    /** They wrote to us in the last 24 hours: a plain reply is allowed, and free. */
    public static function windowOpen(?object $contact): bool
    {
        return $contact && $contact->last_inbound_at
            && now()->subHours(self::WINDOW_HOURS)->lt($contact->last_inbound_at);
    }

    /**
     * Tell someone something that happened (paid, series full). Says it as plain
     * text when their window is open, as the approved template when they opted
     * in, and not at all otherwise. `$idem` makes it once, whatever calls twice.
     *
     * @param list<string> $params the template's {{1}}, {{2}}… in order
     */
    public static function tell(?string $rawPhone, string $templateKey, array $params, string $plain, string $idem, ?array $card = null): bool
    {
        if (! self::configured()) return false;
        $phone = self::phone($rawPhone);
        if (! $phone) return false;
        $contact = self::contact($phone);
        if (! $contact || $contact->opted_out_at) return false;

        try {
            if (self::windowOpen($contact)) return self::text($phone, $plain, $idem);
            if ($contact->opted_in_at) {
                // The same news as a CARD — a photo on top, a button underneath — when its template exists and is approved.
                $rich = $card ? self::cardTemplate($templateKey) : null;
                if ($rich) {
                    return self::templateNamed($phone, $rich['name'], $rich['language'], $card['params'], $idem, $plain, null,
                        ['image' => $rich['image'] ? ($card['image'] ?? null) : null, 'button' => $rich['dynamic'] ? ($card['button'] ?? null) : null]);
                }

                return self::template($phone, $templateKey, $params, $idem, $plain);
            }
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] could not tell ' . $templateKey, ['error' => $e->getMessage()]);
        }

        return false;
    }

    /**
     * A message's CARD template, if the owner made one: the same name with `_card` on the end
     * (`series_held` → `series_held_card`), created in WhatsApp Manager with an IMAGE header and a
     * "Visit website" button, and APPROVED. Asked of Meta at most every ten minutes; anything wrong
     * (no list, not approved yet) is simply "no card" and the plain template goes instead.
     *
     * @return array{name: string, language: string, image: bool, dynamic: bool}|null
     */
    public static function cardTemplate(string $key): ?array
    {
        $want = (config("services.whatsapp.templates.$key") ?: $key) . '_card';
        $cards = Cache::remember('whatsapp.card_templates', 600, function () {
            $list = self::templates();

            return collect($list['templates'] ?? [])->filter(fn ($t) => $t['status'] === 'APPROVED' && str_contains($t['name'], '_card'))
                ->mapWithKeys(fn ($t) => [$t['name'] => ['name' => $t['name'], 'language' => $t['language'], 'image' => $t['header_format'] === 'IMAGE', 'dynamic' => $t['url_dynamic']]])->all();
        });

        // A deleted template's name is blocked at Meta for weeks, so a remade card is the same name with
        // anything after it ("series_held_card_2"): the last by name is the one used.
        $mine = collect($cards)->filter(fn ($c, $name) => $name === $want || str_starts_with($name, $want . '_'))->sortKeys(SORT_NATURAL);

        return $mine->last();
    }

    /** Free-form text. Meta only delivers it inside the 24-hour window. */
    public static function text(string $phone, string $body, ?string $idem = null, ?string $adminId = null): bool
    {
        $body = Str::limit(trim($body), 4000, '…');
        if ($body === '') return false;

        return self::send($phone, ['type' => 'text', 'text' => ['body' => $body, 'preview_url' => true]], ['kind' => 'text', 'body' => $body, 'admin_id' => $adminId], $idem);
    }

    /** An approved template, by its key in config('services.whatsapp.templates'). */
    public static function template(string $phone, string $key, array $params, ?string $idem = null, ?string $logBody = null): bool
    {
        return self::templateNamed($phone, config("services.whatsapp.templates.$key") ?: $key, (string) config('services.whatsapp.template_lang', 'en'), $params, $idem, $logBody);
    }

    /** Any approved template, by the name and language Meta knows it by. */
    public static function templateNamed(string $phone, string $name, string $lang, array $params, ?string $idem = null, ?string $logBody = null, ?string $adminId = null, array $extra = []): bool
    {
        // Meta refuses a parameter with a line break, a tab or a run of spaces.
        $clean = fn ($v) => Str::limit(trim(preg_replace('/\s+/', ' ', (string) $v)) ?: '-', 500, '…');
        $components = $params ? [['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => $clean($v)], array_values($params))]] : [];
        // A card: the photo Meta fetches for the header, and what goes on the end of the button's address.
        if (! empty($extra['image'])) array_unshift($components, ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => (string) $extra['image']]]]]);
        if (! empty($extra['button'])) $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => (string) $extra['button']]]];

        return self::send($phone, ['type' => 'template', 'template' => [
            'name' => $name, 'language' => ['code' => $lang], 'components' => $components,
        ]], ['kind' => 'template', 'template' => $name, 'body' => $logBody, 'admin_id' => $adminId], $idem);
    }

    /** A picture with an optional caption. The file goes to Meta, and a copy to our own storage for the inbox. */
    public static function image(string $phone, \Illuminate\Http\UploadedFile $file, string $caption = '', ?string $adminId = null): bool
    {
        if (! self::configured()) return false;
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if (! isset(self::IMAGE_MIMES[$mime])) return false;
        try {
            $r = self::api()->timeout(30)->attach('file', file_get_contents($file->getRealPath()), 'photo.' . self::IMAGE_MIMES[$mime], ['Content-Type' => $mime])
                ->post(self::url('media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);
            $mediaId = $r->json('id');
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] could not upload a picture', ['error' => self::scrub($e->getMessage())]);
            return false;
        }
        if (! $mediaId) {
            Log::warning('[whatsapp] Meta refused a picture', ['error' => self::scrub((string) $r->json('error.message'))]);
            return false;
        }
        $caption = Str::limit(trim($caption), 1000, '…');

        return self::send($phone, ['type' => 'image', 'image' => array_filter(['id' => $mediaId, 'caption' => $caption])], [
            'kind' => 'image', 'body' => $caption !== '' ? $caption : null, 'media_url' => Media::upload($file, 'whatsapp/out'), 'media_mime' => $mime, 'admin_id' => $adminId,
        ], null);
    }

    /**
     * A video by its public address (Meta fetches it): an MP4, H.264 + AAC, at most 16 MB. Used for
     * the tutorial library — always a reply inside the 24-hour window, never sent first.
     */
    public static function video(string $phone, string $url, string $caption = '', ?string $idem = null): bool
    {
        if (! str_starts_with($url, 'https://')) {
            Log::info('[whatsapp] a video needs a public https address — not sent', ['url' => Str::limit($url, 120)]);
            return false;
        }
        $caption = Str::limit(trim($caption), 1000, '…');

        return self::send($phone, ['type' => 'video', 'video' => array_filter(['link' => $url, 'caption' => $caption])], [
            'kind' => 'video', 'body' => $caption !== '' ? $caption : null, 'media_url' => $url, 'media_mime' => 'video/mp4',
        ], $idem);
    }

    /** A question with up to three answers to tap. Their tap comes back as an ordinary message. */
    public static function buttons(string $phone, string $body, array $titles, ?string $adminId = null): bool
    {
        $titles = array_slice(array_values(array_filter(array_map(fn ($t) => Str::limit(trim((string) $t), 20, ''), $titles))), 0, 3);
        $body = Str::limit(trim($body), 1000, '…');
        if ($body === '' || ! $titles) return false;

        return self::send($phone, ['type' => 'interactive', 'interactive' => [
            'type' => 'button', 'body' => ['text' => $body],
            'action' => ['buttons' => array_map(fn ($t, $i) => ['type' => 'reply', 'reply' => ['id' => 'b' . $i, 'title' => $t]], $titles, array_keys($titles))],
        ]], ['kind' => 'buttons', 'body' => $body, 'meta' => json_encode(['buttons' => $titles]), 'admin_id' => $adminId], null);
    }

    // ─── Product cards (the catalogue) ─────────────────────────────────────

    public const MAX_CARDS = 5;
    private const CARDS_OFF = 'whatsapp.cards_off';

    /**
     * The Meta catalogue the number shows (Commerce Manager → the catalogue's id). Cards are
     * only tried when it is set — and stop for half an hour after Meta refuses one, so a
     * catalogue that isn't connected costs one failed message, not one per reply.
     */
    public static function cardsOn(): bool
    {
        return self::configured() && (string) config('services.whatsapp.catalog_id') !== '' && ! Cache::has(self::CARDS_OFF);
    }

    /** Why cards are resting, in Meta's words — or null. */
    public static function cardsRefused(): ?string
    {
        return Cache::get(self::CARDS_OFF);
    }

    /**
     * Pieces as WhatsApp product cards: one piece is a single card, several are one list.
     * `$ids` are catalogue ids (MetaCatalog). What a card SHOWS — picture, name, price — is
     * Meta's copy of our feed; what we log is read from our own records. Only inside the
     * 24-hour window (an interactive message is never a template), which a reply always is.
     */
    public static function cards(string $phone, array $ids): bool
    {
        $items = [];
        foreach (array_slice(array_values(array_unique($ids)), 0, self::MAX_CARDS) as $id) {
            if ($item = MetaCatalog::find($id)) $items[$id] = $item;
        }
        if (! $items || ! self::cardsOn()) return false;

        $catalog = (string) config('services.whatsapp.catalog_id');
        $interactive = count($items) === 1
            ? ['type' => 'product', 'action' => ['catalog_id' => $catalog, 'product_retailer_id' => array_key_first($items)]]
            : [
                'type'   => 'product_list',
                'header' => ['type' => 'text', 'text' => 'From BLESSLUXE'],
                'body'   => ['text' => 'Tap a piece to see its pictures, price and sizes.'],
                'action' => ['catalog_id' => $catalog, 'sections' => [[
                    'title' => 'For you',
                    'product_items' => array_map(fn ($id) => ['product_retailer_id' => $id], array_keys($items)),
                ]]],
            ];
        $body = implode("\n", array_map(fn ($i) => '🛍 ' . $i['title'] . ' — $' . number_format($i['price_cents'] / 100, 2) . "\n" . self::link($i['path']), $items));

        $ok = self::send($phone, ['type' => 'interactive', 'interactive' => $interactive], ['kind' => 'products', 'body' => Str::limit($body, 4000, '')], null);
        if (! $ok) {
            $why = DB::table('whatsapp_messages')->where('phone', $phone)->where('direction', 'out')->where('kind', 'products')->where('status', 'failed')->orderByDesc('id')->value('error');
            // "None of the products provided could be sent" (131009) means Meta's catalogue does not hold these
            // items for this number — a set-up matter that half an hour will not mend, so rest for six hours.
            Cache::put(self::CARDS_OFF, (string) ($why ?: 'Meta refused the product card.'), str_contains((string) $why, '131009') ? 21600 : 1800);
        }

        return $ok;
    }

    /**
     * Which pieces a reply should show as cards: the ones LUXE's own words link to; or, when
     * she linked none, the first few she found — the same rule reply() keeps for links.
     */
    public static function cardIds(string $text, array $products = []): array
    {
        $ids = [];
        preg_match_all('~/shop/series/[\w-]+|/shop/(?!series\b)[\w-]+~', $text, $m);
        foreach (array_unique($m[0]) as $path) {
            if ($id = MetaCatalog::idForPath($path)) $ids[] = $id;
        }
        if (! $m[0]) {
            foreach (array_slice($products, 0, 3) as $p) {
                if (! empty($p['handle']) && ($id = MetaCatalog::idForPath('/shop/' . $p['handle']))) $ids[] = $id;
            }
        }

        return array_slice(array_values(array_unique($ids)), 0, self::MAX_CARDS);
    }

    // ─── Series cards (photo, the size board, a button) ────────────────────

    public const MAX_SERIES_CARDS = 2;
    private const SERIES_CARDS_OFF = 'whatsapp.series_cards_off';

    /**
     * A series as the Telegram channel shows it — photo, price, shipping, the size board, and a button
     * to its page — sent into a chat. An interactive message, so only inside the 24-hour window (free),
     * which a reply always is; never a template, never sent first. The words are `TelegramPosts::forWhatsApp`
     * (the live records, no model). It can't be edited afterwards, so it says what is true NOW; the button
     * opens the page, which is always current. Meta fetches the photo itself from our public JPEG address.
     */
    public static function seriesCard(string $phone, string $code): bool
    {
        if (! self::configured() || Cache::has(self::SERIES_CARDS_OFF)) return false;
        $campaign = \App\Models\PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->whereNull('owner_affiliate_id')->first();
        $card = $campaign && $campaign->status === 'open' ? TelegramPosts::forWhatsApp($campaign) : null;
        if (! $card || ! $card['open']) return false;

        $photo = rtrim((string) config('app.url'), '/') . '/api/store/series/' . $campaign->public_code . '/card.jpg';
        $body = Str::limit($card['text'], 1000, '…');
        $ok = self::send($phone, ['type' => 'interactive', 'interactive' => [
            'type'   => 'cta_url',
            'header' => ['type' => 'image', 'image' => ['link' => $photo]],
            'body'   => ['text' => $body],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => Str::limit($card['button'], 20, ''), 'url' => $card['url']]],
        ]], ['kind' => 'series', 'body' => $body . "\n" . $card['url']], null);
        if (! $ok) Cache::put(self::SERIES_CARDS_OFF, true, 1800);   // refused once: rest, don't fail on every reply

        return $ok;
    }

    /** The series a reply's own words link to, each as a card after it. The links stay in her text, so a refused card costs nothing. */
    public static function seriesCards(string $phone, string $text): int
    {
        preg_match_all('~/shop/series/([A-Za-z0-9-]{3,40})~', $text, $m);
        $sent = 0;
        foreach (array_slice(array_values(array_unique(array_map('strtoupper', $m[1]))), 0, self::MAX_SERIES_CARDS) as $code) {
            if (self::seriesCard($phone, $code)) $sent++;
        }

        return $sent;
    }

    /** What they pointed at in the catalogue: "they asked about THIS piece", in words LUXE and the team can read. */
    public static function aboutProduct(?string $retailerId): string
    {
        $item = MetaCatalog::find($retailerId);

        return $item ? $item['title'] . ' — $' . number_format($item['price_cents'] / 100, 2) . ' — ' . self::link($item['path']) : '';
    }

    /** A basket sent from the catalogue (Meta's `order` message) as a sentence. Nothing is bought yet: it is finished on the site. */
    public static function basket(mixed $order): string
    {
        $lines = [];
        foreach (array_slice((array) (is_array($order) ? ($order['product_items'] ?? []) : []), 0, 10) as $row) {
            $item = MetaCatalog::find($row['product_retailer_id'] ?? null);
            if (! $item) continue;
            $lines[] = max(1, min(99, (int) ($row['quantity'] ?? 1))) . ' × ' . $item['title'] . ' ($' . number_format($item['price_cents'] / 100, 2) . ') ' . self::link($item['path']);
        }

        return $lines ? "I'd like to order from your catalogue:\n" . implode("\n", $lines) : '';
    }

    /** The one call to Meta. The row is written FIRST so an idem key is claimed before any money moves. */
    private static function send(string $phone, array $message, array $log, ?string $idem): bool
    {
        if (! self::configured()) return false;
        $id = (string) Str::ulid();
        try {
            DB::table('whatsapp_messages')->insert($log + [
                'id' => $id, 'phone' => $phone, 'direction' => 'out', 'idem_key' => $idem, 'status' => 'sending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return false;   // already said
        }

        try {
            $r = self::api()->post(self::url('messages'), ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $phone] + $message);
            if ($r->successful() && ($waId = $r->json('messages.0.id'))) {
                DB::table('whatsapp_messages')->where('id', $id)->update(['wa_message_id' => $waId, 'status' => 'sent', 'updated_at' => now()]);
                self::touch($phone, self::preview($log), false);
                return true;
            }
            // Meta's headline ("Parameter value is not valid") says nothing; the reason is in the details.
            $error = trim(($r->json('error.message') ?: ('HTTP ' . $r->status())) . ' — ' . (string) $r->json('error.error_data.details'), ' —');
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        DB::table('whatsapp_messages')->where('id', $id)->update(['status' => 'failed', 'error' => Str::limit(self::scrub($error), 500), 'updated_at' => now()]);
        Log::warning('[whatsapp] send failed', ['kind' => $log['kind'], 'template' => $log['template'] ?? null, 'error' => self::scrub($error)]);

        return false;
    }

    /** The inbox list is drawn from the contact row: keep its last line and unread count true. */
    private static function touch(string $phone, string $preview, bool $inbound, ?string $name = null): void
    {
        $existing = self::contact($phone);
        DB::table('whatsapp_contacts')->updateOrInsert(['phone' => $phone], array_filter([
            'name'            => $name ?: null,
            'created_at'      => $existing ? null : now(),
            'last_inbound_at' => $inbound ? now() : null,
        ]) + [
            'last_message_at' => now(), 'last_message' => Str::limit(($inbound ? '' : 'You: ') . $preview, 190, '…'),
            'unread' => $inbound ? ((int) ($existing->unread ?? 0)) + 1 : (int) ($existing->unread ?? 0), 'updated_at' => now(),
        ]);
    }

    private static function preview(array $log): string
    {
        return match ($log['kind'] ?? 'text') {
            'image'    => '📷 ' . ($log['body'] ?? 'Photo'),
            'video'    => '🎬 ' . ($log['body'] ?? 'Video'),
            'template' => (string) ($log['body'] ?? ('Template: ' . ($log['template'] ?? ''))),
            default    => (string) ($log['body'] ?? ''),
        };
    }

    /** A person answered from the inbox: LUXE steps back, and the "needs a person" flag is settled. */
    public static function staffReplied(string $phone): void
    {
        DB::table('whatsapp_contacts')->where('phone', $phone)->update(['luxe_paused_until' => now()->addHours(self::LUXE_PAUSE_HOURS), 'needs_human_at' => null, 'updated_at' => now()]);
    }

    public static function luxePaused(?object $contact): bool
    {
        return $contact && ($contact->needs_human_at || ($contact->luxe_paused_until && now()->lt($contact->luxe_paused_until)));
    }

    // ─── What the shop says ────────────────────────────────────────

    /** An order was paid. Records the checkout's permission first, then says thank you. */
    public static function orderPaid(Order $order): void
    {
        if (! self::configured()) return;
        $contact = (array) (($order->metadata ?? [])['contact'] ?? []);
        $raw = $contact['phone'] ?? null;
        if (! $raw) return;
        $name = trim((string) ($contact['name'] ?? ''));
        if (! empty($contact['whatsapp'])) self::optIn($raw, $order->customer_id, $name);

        $first = self::firstName($name);
        $total = '$' . number_format(((int) $order->total) / 100, 2);
        $link = self::link('/track');
        self::tell($raw, 'order_paid', [$first, (string) $order->order_number, $total, $link],
            "Hi {$first}, thank you — we've received your payment for order {$order->order_number} ({$total}).\n\nFollow it here: {$link}\n\nReply to this message if you need anything.",
            'order-paid-' . $order->id);
    }

    /** Every size in a series is paid — the message a group chat never sends. One per order. */
    public static function seriesFilled(string $title, string $code, object $order): void
    {
        if (! self::configured()) return;
        $contact = (array) (json_decode((string) ($order->metadata ?? ''), true)['contact'] ?? []);
        $raw = $contact['phone'] ?? null;
        if (! $raw) return;
        $first = self::firstName((string) ($contact['name'] ?? ''));
        $link = self::link('/shop/series/' . $code);
        self::tell($raw, 'series_filled', [$first, $title, (string) $order->order_number, $link],
            "Hi {$first}, good news: {$title} is full. Every size is paid, so the series is being ordered now.\n\nYour order is {$order->order_number}. See it here: {$link}",
            'series-filled-' . $code . '-' . $order->id);
    }

    // ─── What comes in ─────────────────────────────────────────────

    /** Meta signs the raw body with the app secret. Unsigned or wrong = not Meta. */
    public static function verify(string $rawBody, ?string $header): bool
    {
        $secret = (string) config('services.whatsapp.app_secret');
        if ($secret === '' || ! $header) return false;

        return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), $header);
    }

    /**
     * Take a webhook in: store new messages, move the ticks on ours.
     *
     * @return list<array{id: string, phone: string, type: string, text: string}> messages not seen before
     */
    public static function receive(array $payload): array
    {
        $fresh = [];
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                // One Meta app can carry several numbers; only ours is ours.
                if ((string) ($value['metadata']['phone_number_id'] ?? '') !== (string) config('services.whatsapp.phone_number_id')) continue;

                $names = [];
                foreach ($value['contacts'] ?? [] as $c) $names[(string) ($c['wa_id'] ?? '')] = (string) ($c['profile']['name'] ?? '');

                foreach ($value['messages'] ?? [] as $m) {
                    $phone = self::phone($m['from'] ?? null);
                    $waId = (string) ($m['id'] ?? '');
                    if (! $phone || $waId === '') continue;
                    $type = (string) ($m['type'] ?? 'other');
                    $text = trim((string) match ($type) {
                        'text'        => $m['text']['body'] ?? '',
                        'button'      => $m['button']['text'] ?? '',
                        'interactive' => $m['interactive']['button_reply']['title'] ?? ($m['interactive']['list_reply']['title'] ?? ''),
                        'image', 'video', 'document' => $m[$type]['caption'] ?? '',
                        // A basket sent from the catalogue: said as a sentence, with the links to finish it on the site.
                        'order'       => trim(self::basket($m['order'] ?? null) . "\n" . ($m['order']['text'] ?? '')),
                        default       => '',
                    });
                    // A file they sent: Meta gives a handle, the bytes are fetched afterwards (see handle()).
                    $mediaId = in_array($type, ['image', 'video', 'document', 'audio', 'sticker'], true) ? (string) ($m[$type]['id'] ?? '') : '';
                    $kind = $type === 'image' ? 'image' : ($text !== '' ? 'text' : 'other');
                    // They tapped one of our adverts: Meta says which. Kept with the message, so the team
                    // and LUXE both know what "more info on this" is about — now and later in the chat.
                    $ad = self::advert($m['referral'] ?? null);
                    $kept = $text !== '' && $ad !== '' ? $text . "\n\n[Came from our advert: “{$ad}”]" : $text;
                    // They pressed "Message business" on a piece in our catalogue: Meta says which one.
                    $about = self::aboutProduct($m['context']['referred_product']['product_retailer_id'] ?? null);
                    if ($kept !== '' && $about !== '') $kept .= "\n\n[About this piece in our catalogue: {$about}]";
                    $inserted = DB::table('whatsapp_messages')->insertOrIgnore([
                        'id' => (string) Str::ulid(), 'phone' => $phone, 'direction' => 'in', 'wa_message_id' => $waId,
                        'kind' => $kind, 'body' => $kept !== '' ? Str::limit($kept, 4000, '') : ($kind === 'image' ? null : "[$type]"),
                        'media_id' => $mediaId ?: null, 'media_mime' => $mediaId ? Str::limit((string) ($m[$type]['mime_type'] ?? ''), 80, '') : null,
                        'status' => 'received', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    if (! $inserted) continue;   // Meta sent it again

                    self::touch($phone, $kind === 'image' ? '📷 ' . ($text ?: 'Photo') : ($text ?: "[$type]"), true, Str::limit($names[$m['from']] ?? '', 120, ''));

                    $fresh[] = ['id' => $waId, 'phone' => $phone, 'type' => $type, 'text' => $text, 'media_id' => $kind === 'image' ? $mediaId : '', 'ad' => $ad, 'about' => $about];
                }

                // sent → delivered → read, never backwards; "failed" carries Meta's reason.
                $rank = ['sending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
                foreach ($value['statuses'] ?? [] as $s) {
                    $row = DB::table('whatsapp_messages')->where('wa_message_id', (string) ($s['id'] ?? ''))->first(['id', 'status']);
                    $to = (string) ($s['status'] ?? '');
                    if (! $row) continue;
                    if ($to === 'failed') {
                        DB::table('whatsapp_messages')->where('id', $row->id)->update(['status' => 'failed', 'error' => Str::limit((string) ($s['errors'][0]['title'] ?? 'failed'), 500), 'updated_at' => now()]);
                    } elseif (isset($rank[$to]) && $rank[$to] > ($rank[$row->status] ?? 0)) {
                        DB::table('whatsapp_messages')->where('id', $row->id)->update(['status' => $to, 'updated_at' => now()]);
                    }
                }
            }
        }

        return $fresh;
    }

    /** Answer one new message: STOP/START are ours, everything else is LUXE's. */
    public static function handle(array $m): void
    {
        $phone = $m['phone'];
        if (! empty($m['media_id'])) self::keepPicture($m['id'], $m['media_id']);
        $word = Str::lower(trim($m['text'], " \t\n\r.!"));

        if (in_array($word, self::STOP_WORDS, true)) {
            self::optOut($phone);
            self::text($phone, "Done — you won't get updates from BLESSLUXE on WhatsApp any more. Send START if you change your mind.");
            return;
        }
        if (in_array($word, self::START_WORDS, true)) {
            self::optIn($phone);
            self::text($phone, 'You\'re in — we\'ll send your order and series updates here. Send STOP at any time to end them.');
            return;
        }
        // A linked staff number forwarding a supplier's post: its photos and words become a draft series.
        if (WhatsAppDrafts::take($m)) return;
        // A supplier's number (one on record, or a lead a person started) is the buying team's, never LUXE's:
        // she sells to shoppers, and would try to sell a supplier a dress.
        if (Sourcing::owns($phone)) {
            Sourcing::handle($m);

            return;
        }
        if (! config('services.whatsapp.luxe')) return;
        // A person has this chat (they replied from the inbox, or were asked for).
        if (self::luxePaused(self::contact($phone))) return;

        if ($m['text'] === '') {
            if (! empty($m['media_id'])) return;   // a photo on its own is for the team to look at, not for LUXE to refuse
            self::text($phone, 'I can only read text here for now — tell me what you\'re looking for and I\'ll find it. You can also browse at ' . self::link('/shop'));
            return;
        }
        if (RateLimiter::tooManyAttempts('wa-luxe:' . $phone, self::LUXE_REPLIES_PER_HOUR)) return;
        RateLimiter::hit('wa-luxe:' . $phone, 3600);

        self::seen($m['id']);
        self::catchName($phone, $m['text']);
        try {
            $context = new AgentContext(sessionId: 'wa_' . $phone, extra: [
                'channel'        => 'whatsapp',
                'whatsapp_phone' => $phone,
                'tools'          => self::LUXE_TOOLS,
                'history'        => self::history($phone, $m['id']),
                'note'           => self::luxeNote() . TutorialLibrary::noteFor($phone),
            ]);
            // The advert's words go in with the message: "more info on this" means the advert.
            $said = empty($m['ad']) ? $m['text'] : self::fromAdvert($m['ad'], $m['text']);
            // …and so does the piece they pressed in the catalogue: "is this available?" means that one.
            if (! empty($m['about'])) $said .= "\n\n[They are asking about this piece in our WhatsApp catalogue: {$m['about']}]";
            $result = app(ShoppingAgent::class)->processInput($said, $context);
            $found = $result['products'] ?? [];
            $plain = self::reply((string) $result['text']);
            $ids = self::cardsOn() ? self::cardIds($plain, $found) : [];
            if (! $ids) {
                self::text($phone, $all = self::reply((string) $result['text'], $found));
                // A series she pointed to also arrives as its card: photo, the size board, a button.
                self::seriesCards($phone, $all);
            } else {
                // Her words first, then the pieces as cards. If Meta refuses the card, the links she
                // would have had are sent instead — a refused card never costs the shopper the piece.
                self::text($phone, $plain);
                $withLinks = self::reply((string) $result['text'], $found);
                if (! self::cards($phone, $ids) && $withLinks !== $plain) self::text($phone, trim(Str::after($withLinks, $plain)));
            }
            // A how-to video she chose (send_tutorial) follows her words, never comes before them.
            TutorialLibrary::sendQueued($phone);
        } catch (\Throwable $e) {
            TutorialLibrary::clear($phone);
            Log::warning('[whatsapp] LUXE could not answer', ['error' => self::scrub($e->getMessage())]);
            self::text($phone, 'Sorry — I couldn\'t answer that just now. Please try again in a moment, or browse at ' . self::link('/shop'));
        }
    }

    /** What an advert they tapped said (Meta's `referral`): its headline and words, as plain text. */
    public static function advert(mixed $referral): string
    {
        if (! is_array($referral)) return '';
        // Messenger keeps an advert's title one level down.
        $referral += ['headline' => $referral['ads_context_data']['ad_title'] ?? ''];
        $parts = array_filter(array_map(fn ($k) => trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($referral[$k] ?? '')))), ['headline', 'body']));

        return Str::limit(str_replace(['“', '”', '[', ']'], ['"', '"', '(', ')'], implode(' — ', array_unique($parts))), 500, '…');
    }

    /** What an advert they tapped said, wrapped around their message for LUXE. Shared with Messenger. */
    public static function fromAdvert(string $ad, string $text): string
    {
        return "[They tapped one of BLESSLUXE's adverts on Facebook or Instagram, and the app wrote this first message for them. The advert said: “{$ad}”. \"This\" is what the advert is about — answer about it.]\n" . $text;
    }

    /**
     * How LUXE treats someone who has just arrived in a chat (WhatsApp and Messenger):
     * real addresses only, never "which piece?" alone, and one invitation to an
     * account or the affiliate application.
     */
    public static function newcomerNote(): string
    {
        $base = self::link('');
        $sell = \App\Services\SiteLinks::shows('affiliate');
        $what = 'BLESSLUXE sells fashion online in Zimbabwe — single pieces, and series (group buys: one size each at the group\'s price — a size is HELD without paying, and paid for only once every size is taken and we have confirmed the run with the supplier)'
            . ($sell ? '; and anyone who wants to sell can apply for their own BLESSLUXE shop as an affiliate' : '');
        $invite = "a free account at {$base}/account/signup if they are here to shop"
            . ($sell ? ", or the affiliate application at {$base}/affiliate/apply if they want to sell" : '');

        return "- Every address in HOW BLESSLUXE WORKS is a path on this site: write it as {$base} followed by the path EXACTLY as given there — {$base}/account/signup, {$base}/affiliate/apply. Never invent, guess or change an address; if you don't have one for something, give {$base} itself.\n"
            . "- EVERYONE WHO WRITES HERE IS A POTENTIAL CUSTOMER OR SELLER — never answer as if you don't know why they came. Most arrive from our adverts on Facebook and Instagram with a message the app wrote for them (\"Hello! Can I get more info on this?\"). When the advert's words are given with the message, \"this\" is the advert: answer about exactly that, straight away. When they are not, do NOT reply only \"which piece do you mean?\" — say in two short lines what we are ({$what}), give {$base}/shop/series and {$base}/shop, and then ask what they are after.\n"
            . "- In a FIRST conversation (and whenever they came from an advert), end that first answer by inviting them, once: {$invite}. One line, with the link. After that, bring it up again only when it fits what they ask, and never make help depend on it.\n";
    }

    /** When she may look something up online — and that it is never the shop's word. Shared with Messenger. */
    public static function searchNote(): string
    {
        return "- You can look things up online with search_web — for general fashion and style questions (what to wear to an occasion, a dress code, fabric care, what a style is). Use it when you are not sure, instead of guessing. Say it is what you found online. NEVER use it for anything about BLESSLUXE (prices, stock, delivery, rules, contacts) — those come only from your shop tools and HOW BLESSLUXE WORKS — and not for subjects outside clothes and shopping.\n";
    }

    /** What LUXE is told about where she is. Added to her usual prompt. */
    private static function luxeNote(): string
    {
        $base = self::link('');

        return "## YOU ARE ON WHATSAPP (this overrides anything above that assumes the website)\n"
            . "- Write like a WhatsApp message: a few short lines. No headings, no tables. Bold is *one asterisk each side*.\n"
            . "- You cannot see or change a bag, a wishlist or a discount from here, and nobody is signed in. To buy, give the link and they finish on the site.\n"
            . "- Always write links in full: a piece is {$base}/shop/{handle}, a series is {$base}/shop/series/{code}, all series are at {$base}/shop/series.\n"
            . self::newcomerNote()
            . "- The pieces you link to are also shown to them as cards with a picture and price, so say why a piece suits them rather than describing its photo. A message that starts \"I'd like to order from your catalogue\" is a basket they sent from our WhatsApp catalogue: nothing is bought or held yet — tell them warmly it is finished on the site and give each link again (a series size is taken on its series page).\n"
            . "- For an order, ask for the order number. It can only be looked up from the WhatsApp number that was given at checkout; anyone can follow a parcel at {$base}/track.\n"
            . "- If they ask for a person, are upset, or have a payment, refund or delivery problem you cannot settle, call ask_for_person and tell them the team will reply in this chat.\n"
            . "- You know who you are talking to by their number (see WHO THIS IS): use their name, and don't re-introduce yourself to someone who has written before.\n"
            . "- MEMORY IS A TOOL CALL, NOT A SENTENCE. The moment they tell you their name, a size, a colour or style they like, an event they are shopping for or a budget, you MUST call remember_customer in that same turn, before you answer. Never write \"I've noted that\" or \"I'll remember\" unless remember_customer has just returned success — otherwise it is simply forgotten.\n"
            . self::searchNote()
            . '- They can send STOP to end updates from us; you don\'t need to mention it unless asked.';
    }

    /**
     * "My name is Tendai" is kept whether or not LUXE thinks to call
     * remember_customer: being known by name next time is the one memory that
     * must not depend on the model choosing a tool. Only the unmistakable
     * phrasings — "I'm looking for…" is not a name.
     */
    public static function catchName(string $phone, string $text): void
    {
        if (! preg_match('/\b(?:my name is|my name\'s|my names|call me|this is|zita rangu ndi|ndinonzi|igama lami ngu)\s+([\p{Lu}\p{L}][\p{L}\'\-]{1,24})(?:\s+([\p{Lu}][\p{L}\'\-]{1,24}))?/u', $text, $m)) return;
        $first = $m[1];
        if (in_array(Str::lower($first), ['a', 'an', 'the', 'not', 'looking', 'interested', 'here', 'from', 'your', 'my', 'about', 'for'], true)) return;
        $name = Str::title($first) . (! empty($m[2]) ? ' ' . $m[2] : '');
        // A name they gave replaces a WhatsApp profile name ("🔥King🔥") — it is what they asked to be called.
        DB::table('whatsapp_contacts')->where('phone', $phone)->update(['name' => Str::limit($name, 80, ''), 'updated_at' => now()]);
    }

    /** The chat so far, as LUXE's history: text only, recent only, not the message being answered. */
    private static function history(string $phone, string $exceptWaId): array
    {
        return DB::table('whatsapp_messages')->where('phone', $phone)->where('kind', 'text')
            ->whereIn('status', ['received', 'sent', 'delivered', 'read'])
            ->where('created_at', '>=', now()->subHours(self::HISTORY_HOURS))
            ->where(fn ($q) => $q->whereNull('wa_message_id')->orWhere('wa_message_id', '!=', $exceptWaId))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(12)->get(['direction', 'body'])
            ->reverse()->map(fn ($r) => ['role' => $r->direction === 'in' ? 'user' : 'assistant', 'content' => (string) $r->body])->values()->all();
    }

    /** The first step of every address the shop really has. */
    private const PAGES = 'shop|track|contact|help|gift-voucher|account|faq|affiliate|terms|privacy|fitting-room|showroom|hive|wishlist|cart|checkout';

    /**
     * A link to our own site that leads nowhere is put right before it is sent:
     * she once wrote /shops/affiliate/apply and a would-be seller met "page not
     * found". If a real address is inside the one she wrote, that is used;
     * otherwise the link becomes the home page — never a 404.
     */
    public static function mendLinks(string $text): string
    {
        $host = preg_quote((string) preg_replace('/^www\./', '', (string) parse_url(self::link(''), PHP_URL_HOST)), '~');
        if ($host === '') return $text;

        return (string) preg_replace_callback('~((?:https?://)?(?:www\.)?' . $host . ')(/[\w\-/@?=&%.]*[\w/])~i', function ($m) {
            if (preg_match('~^/(?:(?:' . self::PAGES . ')(?=[/?]|$)|@)~', $m[2])) return $m[0];
            if (preg_match('~/(?:' . self::PAGES . ')(?=[/?]|$).*$~', $m[2], $real)) return $m[1] . $real[0];

            return $m[1];
        }, $text);
    }

    /** LUXE writes for the website widget; WhatsApp reads plain text. Pieces she found become links. */
    public static function reply(string $text, array $products = []): string
    {
        $base = self::link('');
        $text = preg_replace('/\[([^\]]+)\]\(([^)\s]+)\)/', '$1: $2', $text);          // [label](url) → label: url
        $text = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $text);                        // **bold** → *bold*
        $text = preg_replace('/^#{1,6}\s*(.+)$/m', '*$1*', $text);                      // # Heading → *Heading*
        $text = preg_replace('~(?<![\w:/.])(/(?:' . self::PAGES . ')\b[\w\-/?=&%.]*)~', $base . '$1', $text);
        $text = trim(self::mendLinks($text));

        // Pieces she found are added as links ONLY when she wrote no link to a piece or a series herself:
        // tacked on regardless, three suits once followed an answer about women's wear.
        $links = [];
        if (preg_match('~/shop/(?!series\b|$)[\w-]+|/shop/series/[\w-]+~', $text)) $products = [];
        foreach (array_slice($products, 0, 3) as $p) {
            $handle = (string) ($p['handle'] ?? '');
            if ($handle === '' || str_contains($text, '/shop/' . $handle)) continue;
            $links[] = '• ' . trim(($p['title'] ?? 'View') . (! empty($p['price_label']) ? ' — ' . $p['price_label'] : '')) . "\n" . $base . '/shop/' . $handle;
        }

        return $links ? $text . "\n\n" . implode("\n", $links) : $text;
    }

    /** Blue ticks and "typing…" while LUXE thinks. Decoration: a failure is ignored. */
    private static function seen(string $waMessageId): void
    {
        try {
            self::api()->post(self::url('messages'), ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $waMessageId, 'typing_indicator' => ['type' => 'text']]);
        } catch (\Throwable) {
            // nothing depends on it
        }
    }

    /**
     * Copy a picture they sent into our own storage (Meta's link lasts minutes
     * and needs the token). Pictures only, size-capped, re-typed from the bytes.
     */
    /** A picture someone sent, by Meta's handle — null when it can't be had, is too big or isn't a picture. */
    public static function mediaBytes(string $mediaId): ?string
    {
        if ($mediaId === '' || ! self::configured()) return null;
        try {
            $info = self::api()->get('https://graph.facebook.com/' . config('services.whatsapp.graph_version', 'v25.0') . '/' . $mediaId)->json();
            if (empty($info['url']) || ((int) ($info['file_size'] ?? 0)) > self::IMAGE_MAX_KB * 1024) return null;
            $bytes = self::api()->timeout(20)->get($info['url'])->body();
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';

            return in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && strlen($bytes) <= self::IMAGE_MAX_KB * 1024 ? $bytes : null;
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] could not fetch a picture', ['error' => self::scrub($e->getMessage())]);

            return null;
        }
    }

    private static function keepPicture(string $waMessageId, string $mediaId): void
    {
        try {
            $info = self::api()->get('https://graph.facebook.com/' . config('services.whatsapp.graph_version', 'v25.0') . '/' . $mediaId)->json();
            if (empty($info['url']) || ((int) ($info['file_size'] ?? 0)) > self::IMAGE_MAX_KB * 1024) return;
            $bytes = self::api()->timeout(20)->get($info['url'])->body();
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
            $ext = self::IMAGE_MIMES[$mime] ?? ($mime === 'image/webp' ? 'webp' : null);
            if (! $ext || strlen($bytes) > self::IMAGE_MAX_KB * 1024) return;
            DB::table('whatsapp_messages')->where('wa_message_id', $waMessageId)->update(['media_url' => Media::put('whatsapp/in', $ext, $bytes), 'media_mime' => $mime, 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] could not keep a picture', ['error' => self::scrub($e->getMessage())]);
        }
    }

    // ─── Templates (WhatsApp Manager, from our own admin) ──────────

    /** @return array{ok: bool, templates?: list<array>, error?: string} Every template on the account, with Meta's verdict. */
    public static function templates(bool $fresh = false): array
    {
        $account = (string) config('services.whatsapp.account_id');
        if (! self::configured() || $account === '') return ['ok' => false, 'error' => 'WHATSAPP_BUSINESS_ACCOUNT_ID is not set, so templates cannot be listed.'];
        if ($fresh) { Cache::forget('whatsapp.templates'); Cache::forget('whatsapp.card_templates'); }

        return Cache::remember('whatsapp.templates', 60, function () use ($account) {
            try {
                $r = self::api()->get(self::graph($account, 'message_templates'), ['fields' => 'name,language,status,category,components,rejected_reason', 'limit' => 200]);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => self::scrub($e->getMessage())];
            }
            if (! $r->successful()) return ['ok' => false, 'error' => self::scrub((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()))];

            return ['ok' => true, 'templates' => array_map(function ($t) {
                $part = fn (string $type) => collect($t['components'] ?? [])->first(fn ($c) => strtoupper((string) ($c['type'] ?? '')) === $type);
                $body = (string) ($part('BODY')['text'] ?? '');
                $header = $part('HEADER');
                $buttons = (array) ($part('BUTTONS')['buttons'] ?? []);
                preg_match_all('/\{\{(\d+)\}\}/', $body, $vars);
                // Sendable from here when only the BODY needs filling in.
                $needsMore = collect($t['components'] ?? [])->contains(fn ($c) => ! in_array(strtoupper((string) ($c['type'] ?? '')), ['HEADER', 'BODY', 'FOOTER', 'BUTTONS'], true))
                    || ($header && (strtoupper((string) ($header['format'] ?? 'TEXT')) !== 'TEXT' || str_contains((string) ($header['text'] ?? ''), '{{')))
                    || collect($buttons)->contains(fn ($b) => str_contains((string) ($b['url'] ?? ''), '{{') || in_array(strtoupper((string) ($b['type'] ?? '')), ['COPY_CODE', 'OTP', 'FLOW', 'CATALOG', 'MPM'], true));

                return [
                    'name' => (string) $t['name'], 'language' => (string) ($t['language'] ?? 'en'), 'status' => strtoupper((string) ($t['status'] ?? '')),
                    'category' => strtoupper((string) ($t['category'] ?? '')), 'body' => $body, 'header' => (string) ($header['text'] ?? ''),
                    'footer' => (string) ($part('FOOTER')['text'] ?? ''), 'buttons' => array_values(array_map(fn ($b) => (string) ($b['text'] ?? ''), $buttons)),
                    'variables' => $vars[1] ? max(array_map('intval', $vars[1])) : 0,
                    'header_format' => strtoupper((string) ($header['format'] ?? '')), 'url_dynamic' => collect($buttons)->contains(fn ($b) => str_contains((string) ($b['url'] ?? ''), '{{')),
                    'sendable' => strtoupper((string) ($t['status'] ?? '')) === 'APPROVED' && ! $needsMore,
                    'rejected_reason' => (string) ($t['rejected_reason'] ?? ''),
                ];
            }, (array) $r->json('data'))];
        });
    }

    /**
     * Submit a new template for Meta's review. Text only: a body with {{1}}, {{2}}…
     * (each needs an example — Meta rejects a template without them), an optional footer.
     *
     * @param list<string> $examples one per variable, in order
     */
    public static function createTemplate(string $name, string $category, string $language, string $body, string $footer = '', array $examples = []): array
    {
        $account = (string) config('services.whatsapp.account_id');
        if (! self::configured() || $account === '') return ['ok' => false, 'error' => 'WHATSAPP_BUSINESS_ACCOUNT_ID is not set.'];
        $bodyPart = ['type' => 'BODY', 'text' => $body];
        if ($examples) $bodyPart['example'] = ['body_text' => [array_values($examples)]];
        $components = [$bodyPart];
        if (trim($footer) !== '') $components[] = ['type' => 'FOOTER', 'text' => trim($footer)];
        try {
            $r = self::api()->timeout(20)->post(self::graph($account, 'message_templates'), ['name' => $name, 'category' => $category, 'language' => $language, 'components' => $components]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::scrub($e->getMessage())];
        }
        Cache::forget('whatsapp.templates');

        return $r->successful()
            ? ['ok' => true, 'status' => strtoupper((string) ($r->json('status') ?: 'PENDING'))]
            : ['ok' => false, 'error' => self::scrub((string) ($r->json('error.error_user_msg') ?: $r->json('error.message') ?: 'HTTP ' . $r->status()))];
    }

    public static function deleteTemplate(string $name): array
    {
        $account = (string) config('services.whatsapp.account_id');
        if (! self::configured() || $account === '') return ['ok' => false, 'error' => 'WHATSAPP_BUSINESS_ACCOUNT_ID is not set.'];
        try {
            $r = self::api()->delete(self::graph($account, 'message_templates'), ['name' => $name]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::scrub($e->getMessage())];
        }
        Cache::forget('whatsapp.templates');

        return $r->successful() ? ['ok' => true] : ['ok' => false, 'error' => self::scrub((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()))];
    }

    /** A template's body with its {{n}} filled in — what the inbox shows was said. */
    public static function fill(string $body, array $params): string
    {
        return preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => (string) ($params[((int) $m[1]) - 1] ?? $m[0]), $body);
    }

    /** Proves the credentials: asks Meta about our own number. */
    public static function check(): array
    {
        if (! self::configured()) return ['ok' => false, 'error' => 'WHATSAPP_TOKEN and WHATSAPP_PHONE_NUMBER_ID are not both set.'];
        try {
            $r = self::api()->get(self::url(''), ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::scrub($e->getMessage())];
        }

        return $r->successful() ? ['ok' => true] + (array) $r->json() : ['ok' => false, 'error' => self::scrub((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()))];
    }

    private static function api(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken((string) config('services.whatsapp.token'))->acceptJson()->connectTimeout(4)->timeout(8);
    }

    private static function url(string $path): string
    {
        return self::graph((string) config('services.whatsapp.phone_number_id'), $path);
    }

    private static function graph(string $id, string $path): string
    {
        return rtrim('https://graph.facebook.com/' . config('services.whatsapp.graph_version', 'v25.0') . '/' . $id . '/' . $path, '/');
    }

    public static function link(string $path): string
    {
        return rtrim((string) config('app.url'), '/') . $path;
    }

    public static function firstName(string $name): string
    {
        return Str::limit(\App\Services\AI\Colours::givenName($name), 40, '') ?: 'there';
    }

    /** The token must never reach a log line or a stored error. */
    public static function scrub(string $s): string
    {
        $token = (string) config('services.whatsapp.token');

        return $token !== '' ? str_replace($token, '<token>', $s) : $s;
    }
}
