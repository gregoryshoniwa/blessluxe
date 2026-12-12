<?php

namespace App\Services\AI;

use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Assembles the LUXE system prompt for a given customer + session.
 *
 * Always starts with the canonical LUXE_BASE_PROMPT, then layers:
 *   - HOW BLESSLUXE WORKS (ShopKnowledge — delivery, paying, refunds, alerts…, read live from settings)
 *   - CUSTOMER PROFILE (name, email, sizes, last orders, Bees, credit, affiliate) when signed in
 *   - WHO THIS IS ON WHATSAPP (the name and notes kept for that phone number) on WhatsApp
 *   - RECENT INTERACTIONS (last 5 searches / views)
 *   - RECALLED MEMORIES (top FULLTEXT matches for the user's current turn)
 */
class ContextBuilder
{
    public function build(AgentContext $context, string $userTurn): string
    {
        $chunks = [AiConfig::LUXE_BASE_PROMPT, ShopKnowledge::block()];

        $customer = $context->customer;
        $waPhone = $context->extra['whatsapp_phone'] ?? null;
        if ($customer) {
            $chunks[] = $this->customerProfileBlock($customer);
        } elseif ($waPhone) {
            // Nobody is "signed in" on WhatsApp, but the number is proven by WhatsApp itself: she may know them by it.
            $chunks[] = $this->whatsappContactBlock((string) $waPhone);
        } elseif (is_string($context->extra['who'] ?? null)) {
            // A channel that knows a little about who is writing (Messenger: a first name) says so itself.
            $chunks[] = $context->extra['who'];
        } else {
            $chunks[] = "## GUEST (not signed in)\nDo not claim to know their name, email, or account unless they said it in this chat. If they tell you their name, use it for the rest of this conversation.";
        }

        $recent = $this->recentInteractions($context);
        if ($recent) $chunks[] = $recent;

        if ($customer && trim($userTurn) !== '') {
            $memories = $this->recallMemories($customer->id, $userTurn);
            if ($memories) $chunks[] = $memories;
        }

        // Where she is speaking, when it isn't the website (see WhatsApp::luxeNote).
        if (! empty($context->extra['note'])) $chunks[] = (string) $context->extra['note'];

        return implode("\n\n", $chunks);
    }

    private function customerProfileBlock(Customer $c): string
    {
        $firstName = $c->first_name ?: explode(' ', (string) $c->email)[0];
        $lastName  = $c->last_name ?: '';
        $orders = Order::query()
            ->where('customer_id', $c->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['order_number', 'total', 'status', 'created_at']);

        $orderSummary = $orders->count()
            ? $orders->map(fn ($o) => "  - {$o->order_number} · {$o->status} · $" . number_format($o->total / 100, 2) . " · " . optional($o->created_at)->format('Y-m-d'))->implode("\n")
            : '  - (no orders yet)';

        $prefs = DB::table('ai_customer_preferences')->where('customer_id', $c->id)->first();
        $prefLines = [];
        if ($prefs) {
            if ($prefs->favorite_colors) $prefLines[] = 'Favorite colours: '.implode(', ', json_decode($prefs->favorite_colors, true) ?? []);
            if ($prefs->favorite_styles) $prefLines[] = 'Styles: '.implode(', ', json_decode($prefs->favorite_styles, true) ?? []);
            if ($prefs->top_size || $prefs->bottom_size || $prefs->dress_size) {
                $prefLines[] = 'Sizes: '.implode(' / ', array_filter([
                    $prefs->top_size ? "top {$prefs->top_size}" : null,
                    $prefs->bottom_size ? "bottom {$prefs->bottom_size}" : null,
                    $prefs->dress_size ? "dress {$prefs->dress_size}" : null,
                ]));
            }
            if ($prefs->budget_max) $prefLines[] = 'Budget: up to $' . number_format($prefs->budget_max / 100, 2);
        }
        $prefBlock = $prefLines ? "\nPreferences:\n  - ".implode("\n  - ", $prefLines) : '';

        // What else the account holds — so "how many Bees do I have?" and "am I an affiliate?" have answers.
        $extras = [];
        try {
            $bees = \App\Services\Bees::settings();
            $points = (int) $c->loyalty_points;
            if ($bees['enabled']) $extras[] = "Bees: {$points}" . ($points && $bees['per_usd'] ? ' (worth $' . number_format($points / $bees['per_usd'], 2) . ' at checkout)' : '');
            if (\App\Services\StoreCredit::settings()['enabled']) $extras[] = 'Store credit: $' . number_format(\App\Services\StoreCredit::balance($c->id) / 100, 2);
            if ($held = \App\Services\SeriesHolds::describeFor($c->id, null)) $extras[] = "Series sizes they hold or have paid for:\n  - " . implode("\n  - ", $held);
            $aff = DB::table('affiliates')->where('customer_id', $c->id)->first(['code', 'status']);
            if ($aff) $extras[] = $aff->status === 'active' ? "Affiliate: yes, active — share code {$aff->code}, dashboard at /affiliate/{$aff->code}/dashboard" : "Affiliate: applied, status {$aff->status}";
            $alerts = Alerts::describe($c->id, null);
            if ($alerts) $extras[] = 'Alerts already set: ' . implode('; ', $alerts);
        } catch (\Throwable) { /* the profile still stands without them */ }

        return "## CUSTOMER PROFILE (BLESSLUXE account — signed in)\n" .
            "firstName: {$firstName}\n" .
            ($lastName ? "lastName: {$lastName}\n" : '') .
            "email: {$c->email}\n" .
            ($c->phone ? "phone: {$c->phone}\n" : '') .
            ($extras ? implode("\n", $extras) . "\n" : '') .
            "Recent orders:\n{$orderSummary}" .
            $prefBlock .
            "\nGreet them by first name. They already have an account — never suggest creating one.";
    }

    /**
     * Who is on the other end of a WhatsApp chat: the name kept for that number
     * (their WhatsApp profile name, the name given at checkout, or one they told
     * her), what she was told before, and the orders placed WITH THAT NUMBER —
     * the same rule check_order_status keeps. An account that lists the number is
     * only used for a first name: account details are never opened by a phone match.
     */
    private function whatsappContactBlock(string $phone): string
    {
        $contact = DB::table('whatsapp_contacts')->where('phone', $phone)->first();
        $notes = array_values(array_filter((array) json_decode((string) ($contact->notes ?? ''), true), 'is_string'));
        $name = trim((string) ($contact->name ?? ''));

        // An account whose phone is this number — only when exactly one matches.
        $account = null;
        try {
            $matches = Customer::query()->whereNotNull('phone')->where('phone', '!=', '')->get(['id', 'first_name', 'phone'])
                ->filter(fn ($c) => \App\Services\WhatsApp::phone($c->phone) === $phone)->values();
            if ($matches->count() === 1) $account = $matches->first();
        } catch (\Throwable) { /* no match is a fine answer */ }
        $first = trim((string) ($account?->first_name ?: Colours::givenName($name)));

        // Orders placed with this number (the checkout's contact or delivery phone).
        $orders = Order::query()->orderByDesc('created_at')->limit(60)->get(['order_number', 'status', 'total', 'created_at', 'metadata', 'shipping_address'])
            ->filter(fn ($o) => in_array($phone, array_filter([
                \App\Services\WhatsApp::phone(($o->metadata ?? [])['contact']['phone'] ?? null),
                \App\Services\WhatsApp::phone(($o->shipping_address ?? [])['phone'] ?? null),
            ]), true))->take(4);

        $lines = ["## WHO THIS IS (WhatsApp, number +{$phone} — proven by WhatsApp itself)"];
        $lines[] = $first !== ''
            ? "Name: {$first}" . ($name !== '' && $name !== $first ? " (full name on record: {$name})" : '') . '. Greet them by first name; you know them from before.'
            : 'Name: not known yet. If they tell you, call remember_customer with it.';
        $lines[] = $contact && $contact->created_at && now()->subDay()->gt($contact->created_at)
            ? 'They have written to BLESSLUXE before (first on ' . \Illuminate\Support\Carbon::parse($contact->created_at)->format('j M Y') . ') — do not introduce yourself as if it were the first time.'
            : 'This is their first conversation with BLESSLUXE on WhatsApp.';
        if ($notes) $lines[] = "What they told you before:\n  - " . implode("\n  - ", array_slice($notes, -12));
        $lines[] = $orders->count()
            ? "Orders placed with this number:\n" . $orders->map(fn ($o) => "  - {$o->order_number} · {$o->status} · $" . number_format($o->total / 100, 2) . ' · ' . optional($o->created_at)->format('j M Y'))->implode("\n")
            : 'Orders placed with this number: none yet.';
        $lines[] = $account
            ? 'They have a BLESSLUXE account (it lists this number). Nobody is signed in on WhatsApp, so don\'t read out account details — for Bees, credit or saved addresses they sign in on the site. Never suggest creating an account.'
            : 'No account lists this number: treat them as a guest (see how to mention an account, above).';
        // Sizes held in a series with this number: "when do I pay?" has a real answer.
        if ($held = \App\Services\SeriesHolds::describeFor($account?->id, $phone)) $lines[] = "Series sizes held or paid for with this number:\n  - " . implode("\n  - ", $held);
        $alerts = Alerts::describe(null, $phone);
        if ($alerts) $lines[] = 'Alerts already set for this number: ' . implode('; ', $alerts);
        $lines[] = 'When they tell you something worth keeping — their name, sizes, a colour or style they like, an event they are shopping for, their budget — CALL remember_customer in that same turn (saying you noted it does nothing; only the tool call keeps it). Never store payment details, passwords or anything sensitive.';

        return implode("\n", $lines);
    }

    private function recentInteractions(AgentContext $context): ?string
    {
        $rows = DB::table('ai_customer_interactions')
            ->when($context->customer, fn ($q) => $q->where('customer_id', $context->customer->id))
            ->when(! $context->customer, fn ($q) => $q->where('session_id', $context->sessionId))
            ->orderByDesc('created_at')
            ->limit(8)
            ->get();
        if ($rows->isEmpty()) return null;
        $lines = $rows->map(function ($r) {
            $detail = $r->search_query ?: $r->product_id ?: $r->category;
            return "  - {$r->interaction_type}: ".trim((string) $detail);
        })->implode("\n");
        return "## RECENT ACTIVITY (this session)\n{$lines}";
    }

    private function recallMemories(string $customerId, string $userTurn): ?string
    {
        $kw = $this->keywordsFor($userTurn);
        if ($kw === '') return null;
        try {
            $rows = DB::select(
                'SELECT content, created_at FROM ai_customer_memories WHERE customer_id = ? AND MATCH(content) AGAINST (? IN NATURAL LANGUAGE MODE) ORDER BY created_at DESC LIMIT ?',
                [$customerId, $kw, AiConfig::MEMORY_RECALL_LIMIT],
            );
        } catch (\Throwable) {
            $rows = DB::table('ai_customer_memories')
                ->where('customer_id', $customerId)
                ->where('content', 'like', '%'.substr($kw, 0, 40).'%')
                ->orderByDesc('created_at')
                ->limit(AiConfig::MEMORY_RECALL_LIMIT)
                ->get(['content', 'created_at'])->all();
        }
        if (! $rows) return null;
        $lines = collect($rows)->map(fn ($r) => '  - '.trim((string) $r->content))->implode("\n");
        return "## REMEMBERED FROM EARLIER CONVERSATIONS\n{$lines}";
    }

    private function keywordsFor(string $text): string
    {
        $text = strtolower($text);
        $text = preg_replace('/[^a-z0-9\s\-]+/', ' ', $text);
        $words = array_filter(explode(' ', $text), fn ($w) => strlen($w) > 2);
        return implode(' ', array_slice($words, 0, 8));
    }
}
