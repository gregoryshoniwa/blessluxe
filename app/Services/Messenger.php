<?php

namespace App\Services;

use App\Services\AI\AgentContext;
use App\Services\AI\ShoppingAgent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * LUXE on Facebook Messenger: people who message the shop's Page are answered by the
 * same assistant as the website and WhatsApp (the owner asked for it, Dec 2026).
 *
 * Deliberately smaller than WhatsApp:
 *  - LUXE only ever REPLIES. A reply inside 24 hours of their message is free and needs
 *    no permission (Meta's standard messaging window); the shop never writes first here,
 *    so there are no templates, opt-ins or order messages.
 *  - There is no inbox of ours. The team reads and answers in Meta Business Suite, where
 *    Page messages already arrive. Meta tells us what the Page sent (`message_echoes`):
 *    an echo that isn't LUXE's own (ours carry METADATA) is a person on the team, and it
 *    quiets LUXE in that chat for LUXE_PAUSE_HOURS.
 *  - Nobody is signed in and Messenger proves no phone number, so an order is never
 *    opened here — only public tracking by its code.
 *
 * It uses the Page the agents post to (services.meta_social) and the same Meta app as
 * WhatsApp (its app secret signs these webhooks too). The token needs `pages_messaging`,
 * and until Meta has approved that permission for the app only people with a role on the
 * app can talk to it. `php artisan messenger:check` says what is missing.
 */
class Messenger
{
    public const LUXE_REPLIES_PER_HOUR = 30;
    public const HISTORY_HOURS = 12;
    public const LUXE_PAUSE_HOURS = 12;
    /** Rides on every message LUXE sends and comes back on its echo: how we know a Page message was hers. */
    public const METADATA = 'luxe';
    /** Messenger refuses a text over 2,000 characters. */
    public const MAX_TEXT = 1900;
    /** No bag, wishlist or discount (no browser session), no alerts or memory (nothing to deliver them to). */
    public const LUXE_TOOLS = ['search_products', 'view_product', 'check_inventory', 'get_recommendations', 'browse_website', 'check_order_status', 'ask_for_person', 'search_web'];

    private static ?string $pageToken = null;

    public static function configured(): bool
    {
        return filled(config('services.meta_social.token')) && filled(config('services.meta_social.page_id')) && filled(config('services.messenger.app_secret'));
    }

    public static function contact(string $psid): ?object
    {
        return DB::table('messenger_contacts')->where('psid', $psid)->first();
    }

    public static function luxePaused(?object $contact): bool
    {
        return $contact && $contact->luxe_paused_until && now()->lt($contact->luxe_paused_until);
    }

    // ─── What comes in ─────────────────────────────────────────────

    /** Meta signs the raw body with the app secret. Unsigned or wrong = not Meta. */
    public static function verify(string $rawBody, ?string $header): bool
    {
        $secret = (string) config('services.messenger.app_secret');
        if ($secret === '' || ! $header) return false;

        return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), $header);
    }

    /**
     * Take a webhook in: store what people wrote, notice when a person on the team answered.
     *
     * @return list<array{mid: string, psid: string, text: string}> messages from people, not seen before
     */
    public static function receive(array $payload): array
    {
        $fresh = [];
        if (($payload['object'] ?? '') !== 'page') return $fresh;
        $page = (string) config('services.meta_social.page_id');

        foreach ($payload['entry'] ?? [] as $entry) {
            // One Meta app can carry several Pages; only ours is ours.
            if ((string) ($entry['id'] ?? '') !== $page) continue;
            foreach ($entry['messaging'] ?? [] as $e) {
                $from = (string) ($e['sender']['id'] ?? '');
                $to = (string) ($e['recipient']['id'] ?? '');
                $msg = $e['message'] ?? null;
                $post = $e['postback'] ?? null;      // a tapped button, e.g. "Get started"
                if (! $msg && ! $post) continue;     // reads and deliveries: nothing to keep

                // What the Page itself sent. LUXE's own are already stored; anything else is a person.
                if (! empty($msg['is_echo'])) {
                    $mid = (string) ($msg['mid'] ?? '');
                    if ($to === '' || $mid === '' || ($msg['metadata'] ?? '') === self::METADATA) continue;
                    $body = trim((string) ($msg['text'] ?? '')) ?: '[attachment]';
                    $new = DB::table('messenger_messages')->insertOrIgnore(['id' => (string) Str::ulid(), 'psid' => $to, 'direction' => 'out', 'mid' => $mid, 'sender' => 'staff',
                        'body' => Str::limit($body, 4000, ''), 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()]);
                    if ($new) {
                        self::touch($to, $body);
                        DB::table('messenger_contacts')->where('psid', $to)->update(['luxe_paused_until' => now()->addHours(self::LUXE_PAUSE_HOURS), 'needs_human_at' => null, 'updated_at' => now()]);
                    }
                    continue;
                }

                $mid = (string) ($msg['mid'] ?? $post['mid'] ?? '');
                if ($from === '' || $from === $page || $mid === '') continue;
                $text = trim((string) ($msg['text'] ?? $post['title'] ?? ''));
                // They tapped one of our adverts: Meta says which, with the first message.
                $ad = WhatsApp::advert($msg['referral'] ?? $post['referral'] ?? $e['referral'] ?? null);
                $body = $text !== '' ? $text . ($ad !== '' ? "\n\n[Came from our advert: “{$ad}”]" : '') : '[' . ((string) ($msg['attachments'][0]['type'] ?? 'attachment')) . ']';
                $new = DB::table('messenger_messages')->insertOrIgnore(['id' => (string) Str::ulid(), 'psid' => $from, 'direction' => 'in', 'mid' => $mid, 'sender' => 'them',
                    'body' => Str::limit($body, 4000, ''), 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
                if (! $new) continue;   // Meta sent it again
                self::touch($from, $body);
                $fresh[] = ['mid' => $mid, 'psid' => $from, 'text' => $text, 'ad' => $ad];
            }
        }

        return $fresh;
    }

    private static function touch(string $psid, string $preview): void
    {
        $patch = ['last_message' => Str::limit($preview, 190, '…'), 'last_message_at' => now(), 'updated_at' => now()];
        if (! DB::table('messenger_contacts')->where('psid', $psid)->update($patch)) {
            DB::table('messenger_contacts')->insertOrIgnore(['psid' => $psid, 'created_at' => now()] + $patch);
        }
    }

    /** Answer one new message with LUXE — unless a person has the chat. */
    public static function handle(array $m): void
    {
        $psid = $m['psid'];
        if (! config('services.messenger.luxe') || ! self::configured()) return;
        $contact = self::contact($psid);
        if (self::luxePaused($contact)) return;
        if (RateLimiter::tooManyAttempts('fb-luxe:' . $psid, self::LUXE_REPLIES_PER_HOUR)) return;
        RateLimiter::hit('fb-luxe:' . $psid, 3600);

        if ($m['text'] === '') {
            self::text($psid, 'I can only read text here for now — tell me what you\'re looking for and I\'ll find it. You can also browse at ' . WhatsApp::link('/shop'));
            return;
        }
        self::action($psid, 'mark_seen');
        self::action($psid, 'typing_on');
        if ($contact && $contact->name === null) $contact = self::learnName($psid) ?: $contact;

        try {
            $context = new AgentContext(sessionId: 'fb_' . $psid, extra: [
                'channel'        => 'messenger',
                'messenger_psid' => $psid,
                'tools'          => self::LUXE_TOOLS,
                'history'        => self::history($psid, $m['mid']),
                'note'           => self::luxeNote(),
                'who'            => self::who($contact, $psid, $m['mid']),
            ]);
            $result = app(ShoppingAgent::class)->processInput(empty($m['ad']) ? $m['text'] : WhatsApp::fromAdvert($m['ad'], $m['text']), $context);
            self::text($psid, self::plain(WhatsApp::reply((string) $result['text'], $result['products'] ?? [])));
        } catch (\Throwable $e) {
            Log::warning('[messenger] LUXE could not answer', ['error' => self::scrub($e->getMessage())]);
            self::text($psid, 'Sorry — I couldn\'t answer that just now. Please try again in a moment, or browse at ' . WhatsApp::link('/shop'));
        }
    }

    /** What LUXE is told about where she is. Added to her usual prompt. */
    private static function luxeNote(): string
    {
        $base = WhatsApp::link('');

        return "## YOU ARE ON FACEBOOK MESSENGER (this overrides anything above that assumes the website)\n"
            . "- Write like a chat message: a few short lines. Plain text only — no headings, no tables, no asterisks or other markdown.\n"
            . "- You cannot see or change a bag, a wishlist or a discount from here, and nobody is signed in. To buy, give the link and they finish on the site.\n"
            . "- Always write links in full: a piece is {$base}/shop/{handle}, a series is {$base}/shop/series/{code}, all series are at {$base}/shop/series.\n"
            . WhatsApp::newcomerNote()
            . WhatsApp::searchNote()
            . "- You cannot open an order here — Messenger doesn't prove who placed it. With a tracking code you can say where a parcel is (check_order_status), anyone can follow one at {$base}/track, and their orders are in their account at {$base}/account.\n"
            . "- You cannot set alerts or reminders from here. For those, point them to the chat on the website.\n"
            . '- If they ask for a person, are upset, or have a payment, refund or delivery problem you cannot settle, call ask_for_person and tell them the team will reply in this chat.';
    }

    /** Who she is talking to: a first name from their Facebook profile at most. Never an account, never an order. */
    private static function who(?object $contact, string $psid, string $exceptMid): string
    {
        $first = \App\Services\AI\Colours::givenName((string) ($contact->name ?? ''));
        $before = DB::table('messenger_messages')->where('psid', $psid)->where('direction', 'in')->where('mid', '!=', $exceptMid)->exists();

        return "## WHO THIS IS (Facebook Messenger)\n"
            . ($first !== '' ? "Their first name on Facebook is {$first}; use it naturally.\n" : "You don't know their name unless they say it.\n")
            . ($before ? "They have written to the shop here before — don't re-introduce yourself.\n" : "This is the first time they have written here.\n")
            . 'Nobody is signed in: do not claim to know their email, account, orders, Bees or store credit.';
    }

    /** Their first name, asked of Meta once. Kept as "" when Meta won't say, so it isn't asked again. */
    private static function learnName(string $psid): ?object
    {
        $name = '';
        try {
            $r = Http::acceptJson()->connectTimeout(4)->timeout(6)->get(self::graph($psid), ['fields' => 'first_name,last_name', 'access_token' => self::pageToken()]);
            if ($r->successful()) $name = trim($r->json('first_name') . ' ' . $r->json('last_name'));
        } catch (\Throwable) {
            // a name is a nicety
        }
        DB::table('messenger_contacts')->where('psid', $psid)->update(['name' => Str::limit($name, 120, ''), 'updated_at' => now()]);

        return self::contact($psid);
    }

    private static function history(string $psid, string $exceptMid): array
    {
        return DB::table('messenger_messages')->where('psid', $psid)->whereIn('status', ['received', 'sent'])
            ->where('created_at', '>=', now()->subHours(self::HISTORY_HOURS))
            ->where(fn ($q) => $q->whereNull('mid')->orWhere('mid', '!=', $exceptMid))
            ->where('body', 'not like', '[%')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(12)->get(['direction', 'body'])
            ->reverse()->map(fn ($r) => ['role' => $r->direction === 'in' ? 'user' : 'assistant', 'content' => (string) $r->body])->values()->all();
    }

    /** Messenger shows asterisks as asterisks. */
    public static function plain(string $text): string
    {
        return trim(preg_replace('/\*([^*\n]+)\*/', '$1', $text));
    }

    /** ask_for_person, on Messenger: ring the bell once, and LUXE steps back for a day or until the team has answered. */
    public static function askForPerson(string $psid, string $reason): bool
    {
        $contact = self::contact($psid);
        if (! $contact) return false;
        if (! $contact->needs_human_at) {
            Notifications::forAllAdmins('messenger_human', 'Messenger: ' . ($contact->name ?: 'a shopper') . ' needs a person',
                Str::limit(($reason ?: 'Asked for a person.') . ' Answer in Meta Business Suite → Inbox → Messenger.', 240, '…'));
        }
        DB::table('messenger_contacts')->where('psid', $psid)->update(['needs_human_at' => $contact->needs_human_at ?: now(), 'luxe_paused_until' => now()->addHours(24), 'updated_at' => now()]);

        return true;
    }

    // ─── What goes out ─────────────────────────────────────────────

    /** Send text as the Page, in pieces if it is long. Only ever a reply (see the class note). */
    public static function text(string $psid, string $body): bool
    {
        $ok = true;
        foreach (self::pieces($body) as $piece) {
            $row = ['id' => (string) Str::ulid(), 'psid' => $psid, 'direction' => 'out', 'sender' => 'luxe', 'body' => $piece, 'created_at' => now(), 'updated_at' => now()];
            try {
                $r = Http::acceptJson()->connectTimeout(4)->timeout(10)->post(self::graph((string) config('services.meta_social.page_id'), 'messages') . '?access_token=' . urlencode(self::pageToken()), [
                    'recipient' => ['id' => $psid], 'messaging_type' => 'RESPONSE', 'message' => ['text' => $piece, 'metadata' => self::METADATA],
                ]);
                if ($r->successful() && $r->json('message_id')) {
                    DB::table('messenger_messages')->insertOrIgnore($row + ['mid' => (string) $r->json('message_id'), 'status' => 'sent']);
                    self::touch($psid, $piece);
                    continue;
                }
                $why = (string) ($r->json('error.message') ?: 'HTTP ' . $r->status());
            } catch (\Throwable $e) {
                $why = $e->getMessage();
            }
            $why = Str::limit(self::scrub($why), 480, '…');
            Log::warning('[messenger] a message was not sent', ['error' => $why]);
            DB::table('messenger_messages')->insert($row + ['status' => 'failed', 'error' => $why]);
            $ok = false;
            break;
        }

        return $ok;
    }

    /** @return list<string> */
    private static function pieces(string $body): array
    {
        $out = [];
        $body = trim($body);
        while (mb_strlen($body) > self::MAX_TEXT) {
            $cut = mb_strrpos(mb_substr($body, 0, self::MAX_TEXT), "\n") ?: (mb_strrpos(mb_substr($body, 0, self::MAX_TEXT), ' ') ?: self::MAX_TEXT);
            $out[] = trim(mb_substr($body, 0, $cut));
            $body = trim(mb_substr($body, $cut));
        }
        if ($body !== '') $out[] = $body;

        return $out;
    }

    /** "Seen" and "typing…" while LUXE thinks. Decoration: a failure is ignored. */
    private static function action(string $psid, string $what): void
    {
        try {
            Http::acceptJson()->connectTimeout(3)->timeout(5)->post(self::graph((string) config('services.meta_social.page_id'), 'messages') . '?access_token=' . urlencode(self::pageToken()), ['recipient' => ['id' => $psid], 'sender_action' => $what]);
        } catch (\Throwable) {
            // nothing depends on it
        }
    }

    // ─── Setting it up ─────────────────────────────────────────────

    /** Is everything in place? Asks Meta whether the Page sends its messages to this app. */
    public static function check(): array
    {
        if (! filled(config('services.meta_social.token')) || ! filled(config('services.meta_social.page_id'))) return ['ok' => false, 'error' => 'META_SOCIAL_TOKEN (or WHATSAPP_TOKEN) and FACEBOOK_PAGE_ID are needed.'];
        try {
            $page = (string) config('services.meta_social.page_id');
            $apps = Http::acceptJson()->timeout(10)->get(self::graph($page, 'subscribed_apps'), ['access_token' => self::pageToken()]);
            if (! $apps->successful()) return ['ok' => false, 'error' => self::scrub((string) ($apps->json('error.message') ?: 'HTTP ' . $apps->status()))];
            $fields = collect($apps->json('data') ?? [])->flatMap(fn ($a) => (array) ($a['subscribed_fields'] ?? []))->unique()->values()->all();

            return ['ok' => true, 'fields' => $fields, 'subscribed' => in_array('messages', $fields, true), 'echoes' => in_array('message_echoes', $fields, true), 'webhook' => self::webhook()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::scrub($e->getMessage())];
        }
    }

    public const FIELDS = 'messages,messaging_postbacks,message_echoes';

    /**
     * The APP's own webhook for Pages — a second switch beside the Page's subscription, and both must be on.
     * The first real set-up had the address saved with NO message types ticked: Meta knew where to send and
     * had been told to send nothing, so every message went unanswered while everything else looked right.
     *
     * @return array{ok: bool, url?: string, fields?: list<string>, ready?: bool, error?: string}
     */
    public static function webhook(): array
    {
        try {
            [$app, $token] = self::app();
            $r = Http::acceptJson()->timeout(10)->get(self::graph($app, 'subscriptions'), ['access_token' => $token]);
            if (! $r->successful()) return ['ok' => false, 'error' => self::scrub((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()))];
            $page = collect($r->json('data') ?? [])->firstWhere('object', 'page');
            $fields = collect($page['fields'] ?? [])->pluck('name')->all();
            $url = (string) ($page['callback_url'] ?? '');

            return ['ok' => true, 'url' => $url, 'fields' => $fields, 'ready' => $url === WhatsApp::link('/api/store/messenger/webhook') && ! empty($page['active']) && in_array('messages', $fields, true)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::scrub($e->getMessage())];
        }
    }

    /** Point the app's Page webhook at this site with the message types on. Meta calls the address back with the verify token. */
    public static function setWebhook(): array
    {
        // Run on a laptop this would point the live Page at 127.0.0.1 and silence LUXE: only the public site may claim it.
        $here = WhatsApp::link('');
        if (! str_starts_with($here, 'https://') || preg_match('~//(localhost|127\.|[^/]*\.(local|test)\b)~', $here)) {
            return ['ok' => false, 'error' => 'not changed — this is not the public site (' . $here . '). Run it on blessluxe.com.'];
        }
        try {
            [$app, $token] = self::app();
            $r = Http::acceptJson()->timeout(20)->asForm()->post(self::graph($app, 'subscriptions'), ['object' => 'page', 'callback_url' => WhatsApp::link('/api/store/messenger/webhook'),
                'fields' => self::FIELDS, 'verify_token' => (string) config('services.messenger.verify_token'), 'access_token' => $token]);

            return $r->successful() && $r->json('success') ? ['ok' => true] : ['ok' => false, 'error' => self::scrub((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()))];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::scrub($e->getMessage())];
        }
    }

    /** The Meta app the token belongs to, and its app token (id|secret) — asked for, never configured. @return array{0: string, 1: string} */
    private static function app(): array
    {
        $id = (string) Http::withToken((string) config('services.meta_social.token'))->acceptJson()->timeout(8)->get(self::graph('app'), ['fields' => 'id'])->json('id');
        if ($id === '') throw new \RuntimeException('Meta would not say which app the token belongs to.');

        return [$id, $id . '|' . config('services.messenger.app_secret')];
    }

    /** Tell Meta to send this Page's messages to the app (needs pages_manage_metadata and pages_messaging). */
    public static function subscribe(): array
    {
        try {
            $r = Http::acceptJson()->timeout(10)->asForm()->post(self::graph((string) config('services.meta_social.page_id'), 'subscribed_apps'),
                ['subscribed_fields' => self::FIELDS, 'access_token' => self::pageToken()]);

            return $r->successful() && $r->json('success') ? ['ok' => true] : ['ok' => false, 'error' => self::scrub((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()))];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::scrub($e->getMessage())];
        }
    }

    /** The Page's own token, asked for with the system token and never stored (as the Publisher does). */
    private static function pageToken(): string
    {
        if (self::$pageToken !== null && ! app()->runningUnitTests()) return self::$pageToken;
        $page = (string) config('services.meta_social.page_id');
        $token = Http::withToken((string) config('services.meta_social.token'))->acceptJson()->connectTimeout(4)->timeout(8)->get(self::graph($page), ['fields' => 'access_token'])->json('access_token');
        if (! $token) throw new \RuntimeException('The token cannot act for this Page. It needs the Page assigned to it and the pages_messaging permission.');

        return self::$pageToken = (string) $token;
    }

    private static function graph(string $id, string $path = ''): string
    {
        return rtrim('https://graph.facebook.com/' . config('services.meta_social.graph_version', 'v25.0') . '/' . $id . '/' . $path, '/');
    }

    private static function scrub(string $s): string
    {
        foreach ([(string) config('services.meta_social.token'), (string) self::$pageToken, (string) config('services.messenger.app_secret')] as $t) if ($t !== '') $s = str_replace([$t, urlencode($t)], '<token>', $s);

        return $s;
    }
}
