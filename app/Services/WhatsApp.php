<?php

namespace App\Services;

use App\Models\Order;
use App\Services\AI\AgentContext;
use App\Services\AI\ShoppingAgent;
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
    public const LUXE_TOOLS = ['search_products', 'view_product', 'check_inventory', 'get_recommendations', 'browse_website', 'check_order_status'];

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
    public static function tell(?string $rawPhone, string $templateKey, array $params, string $plain, string $idem): bool
    {
        if (! self::configured()) return false;
        $phone = self::phone($rawPhone);
        if (! $phone) return false;
        $contact = self::contact($phone);
        if (! $contact || $contact->opted_out_at) return false;

        try {
            if (self::windowOpen($contact)) return self::text($phone, $plain, $idem);
            if ($contact->opted_in_at) return self::template($phone, $templateKey, $params, $idem, $plain);
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] could not tell ' . $templateKey, ['error' => $e->getMessage()]);
        }

        return false;
    }

    /** Free-form text. Meta only delivers it inside the 24-hour window. */
    public static function text(string $phone, string $body, ?string $idem = null): bool
    {
        $body = Str::limit(trim($body), 4000, '…');
        if ($body === '') return false;

        return self::send($phone, ['type' => 'text', 'text' => ['body' => $body, 'preview_url' => true]], ['kind' => 'text', 'body' => $body], $idem);
    }

    /** An approved template, by its key in config('services.whatsapp.templates'). */
    public static function template(string $phone, string $key, array $params, ?string $idem = null, ?string $logBody = null): bool
    {
        $name = config("services.whatsapp.templates.$key") ?: $key;
        // Meta refuses a parameter with a line break, a tab or a run of spaces.
        $clean = fn ($v) => Str::limit(trim(preg_replace('/\s+/', ' ', (string) $v)) ?: '-', 500, '…');
        $components = $params ? [['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => $clean($v)], array_values($params))]] : [];

        return self::send($phone, ['type' => 'template', 'template' => [
            'name' => $name, 'language' => ['code' => config('services.whatsapp.template_lang', 'en')], 'components' => $components,
        ]], ['kind' => 'template', 'template' => $name, 'body' => $logBody], $idem);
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
                return true;
            }
            $error = $r->json('error.message') ?: ('HTTP ' . $r->status());
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        DB::table('whatsapp_messages')->where('id', $id)->update(['status' => 'failed', 'error' => Str::limit(self::scrub($error), 500), 'updated_at' => now()]);
        Log::warning('[whatsapp] send failed', ['kind' => $log['kind'], 'template' => $log['template'] ?? null, 'error' => self::scrub($error)]);

        return false;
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
                        default       => '',
                    });
                    $inserted = DB::table('whatsapp_messages')->insertOrIgnore([
                        'id' => (string) Str::ulid(), 'phone' => $phone, 'direction' => 'in', 'wa_message_id' => $waId,
                        'kind' => $text !== '' ? 'text' : 'other', 'body' => $text !== '' ? Str::limit($text, 4000, '') : "[$type]",
                        'status' => 'received', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    if (! $inserted) continue;   // Meta sent it again

                    $existing = self::contact($phone);
                    DB::table('whatsapp_contacts')->updateOrInsert(['phone' => $phone], array_filter([
                        'name'       => Str::limit($names[$m['from']] ?? '', 120, '') ?: null,
                        'created_at' => $existing ? null : now(),
                    ]) + ['last_inbound_at' => now(), 'updated_at' => now()]);

                    $fresh[] = ['id' => $waId, 'phone' => $phone, 'type' => $type, 'text' => $text];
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
        if (! config('services.whatsapp.luxe')) return;

        if ($m['text'] === '') {
            self::text($phone, 'I can only read text here for now — tell me what you\'re looking for and I\'ll find it. You can also browse at ' . self::link('/shop'));
            return;
        }
        if (RateLimiter::tooManyAttempts('wa-luxe:' . $phone, self::LUXE_REPLIES_PER_HOUR)) return;
        RateLimiter::hit('wa-luxe:' . $phone, 3600);

        self::seen($m['id']);
        try {
            $context = new AgentContext(sessionId: 'wa_' . $phone, extra: [
                'channel'        => 'whatsapp',
                'whatsapp_phone' => $phone,
                'tools'          => self::LUXE_TOOLS,
                'history'        => self::history($phone, $m['id']),
                'note'           => self::luxeNote(),
            ]);
            $result = app(ShoppingAgent::class)->processInput($m['text'], $context);
            self::text($phone, self::reply((string) $result['text'], $result['products'] ?? []));
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] LUXE could not answer', ['error' => self::scrub($e->getMessage())]);
            self::text($phone, 'Sorry — I couldn\'t answer that just now. Please try again in a moment, or browse at ' . self::link('/shop'));
        }
    }

    /** What LUXE is told about where she is. Added to her usual prompt. */
    private static function luxeNote(): string
    {
        $base = self::link('');

        return "## YOU ARE ON WHATSAPP (this overrides anything above that assumes the website)\n"
            . "- Write like a WhatsApp message: a few short lines. No headings, no tables. Bold is *one asterisk each side*.\n"
            . "- You cannot see or change a bag, a wishlist or a discount from here, and nobody is signed in. To buy, give the link and they finish on the site.\n"
            . "- Always write links in full: a piece is {$base}/shop/{handle}, a series is {$base}/shop/series/{code}, all series are at {$base}/shop/series.\n"
            . "- For an order, ask for the order number. It can only be looked up from the WhatsApp number that was given at checkout; anyone can follow a parcel at {$base}/track.\n"
            . "- If they want a person, give them {$base}/contact.\n"
            . '- They can send STOP to end updates from us; you don\'t need to mention it unless asked.';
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

    /** LUXE writes for the website widget; WhatsApp reads plain text. Pieces she found become links. */
    public static function reply(string $text, array $products = []): string
    {
        $base = self::link('');
        $text = preg_replace('/\[([^\]]+)\]\(([^)\s]+)\)/', '$1: $2', $text);          // [label](url) → label: url
        $text = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $text);                        // **bold** → *bold*
        $text = preg_replace('/^#{1,6}\s*(.+)$/m', '*$1*', $text);                      // # Heading → *Heading*
        $text = preg_replace('~(?<![\w:/.])(/(?:shop|track|contact|help|gift-voucher|account|faq)\b[\w\-/?=&%.]*)~', $base . '$1', $text);
        $text = trim($text);

        $links = [];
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
        return rtrim('https://graph.facebook.com/' . config('services.whatsapp.graph_version', 'v25.0') . '/' . config('services.whatsapp.phone_number_id') . '/' . $path, '/');
    }

    public static function link(string $path): string
    {
        return rtrim((string) config('app.url'), '/') . $path;
    }

    private static function firstName(string $name): string
    {
        return Str::limit(trim(explode(' ', trim($name))[0] ?? ''), 40, '') ?: 'there';
    }

    /** The token must never reach a log line or a stored error. */
    private static function scrub(string $s): string
    {
        $token = (string) config('services.whatsapp.token');

        return $token !== '' ? str_replace($token, '<token>', $s) : $s;
    }
}
