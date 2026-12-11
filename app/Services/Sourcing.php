<?php

namespace App\Services;

use App\Services\Agents\OutOfBudget;
use App\Services\WarRoom\Desk;
use App\Services\WarRoom\WarRoom;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Sourcing — the two members of the War Room who talk to people OUTSIDE the
 * shop, on WhatsApp, to SUPPLIERS only:
 *
 *  - the SCOUT (roster key `scout`) looks for clothing suppliers online, keeps
 *    what it found as leads, and — once a person has pressed Start on a lead —
 *    carries the conversation: catalogue, photos, prices, sizes in a run, minimum
 *    order, lead time, shipping to Harare.
 *  - the BUYER (`buyer`) takes the paid pieces that have to be ordered from a
 *    supplier (imports, and series that FILLED), asks that supplier whether they
 *    are still available, and tells the owner what there is to pay for.
 *
 * The rest of the War Room only advises. These two write to the outside world,
 * so the rules are tighter:
 *
 *  - SUPPLIERS ONLY, NEVER A CUSTOMER. A number is theirs only when it is a
 *    supplier's on record, or a lead a person started (`owns`). Everyone else
 *    who writes to the shop is still LUXE's.
 *  - A PERSON CHOOSES WHO IS WRITTEN TO FIRST. A found lead is never messaged
 *    until someone presses Start; an availability check goes out on a press, or
 *    by itself only when the owner switched `auto_ask` on.
 *  - THEY NEVER COMMIT THE SHOP. No order is placed, no price agreed, no payment
 *    promised, no bank detail given or taken as settled. When a supplier asks
 *    for any of that the member says it will confirm and the owner's bell rings.
 *  - MONEY FIGURES COME FROM OUR RECORDS. What there is to pay is quantity ×
 *    the cost on record, worked out in code. A total the supplier states is
 *    kept word for word beside it, never used as the figure.
 *  - THEY SOUND LIKE A PERSON AND NEVER CLAIM TO BE ONE. Short, warm, ordinary
 *    WhatsApp messages — but asked straight whether it is a person or a bot, it
 *    says it is BLESSLUXE's AI buying assistant and offers the owner. (The owner
 *    asked for "a real human" feel, Dec 2026; pretending when asked is the line.)
 *  - WhatsApp's own rule still stands: a FIRST message needs an approved
 *    template; plain text only inside the 24 hours after they last wrote.
 *  - Budgeted and switched like the War Room: its cap, its switch, and a member
 *    who was dismissed does nothing.
 */
class Sourcing
{
    public const KEY = 'sourcing';
    /** Where the scout can look: the name the page shows => the two-letter code `suppliers.country` keeps. */
    public const COUNTRIES = ['China' => 'CN', 'South Africa' => 'ZA', 'Zimbabwe' => 'ZW', 'Turkey' => 'TR', 'Tanzania' => 'TZ', 'United Arab Emirates' => 'AE'];
    public const REPLIES_PER_HOUR = 12;
    public const MAX_LEADS_PER_SEARCH = 8;

    public const DEFAULTS = [
        'auto_ask'       => false,                  // the buyer asks suppliers by itself when there is something new to order
        'intro_template' => 'supplier_intro',       // {{1}} our member's first name, {{2}} what we are looking for
        'check_template' => 'supplier_availability', // {{1}} our member's first name, {{2}} the list
        'lang'           => 'en',
        'brief'          => 'Women\'s and men\'s occasion wear, suits, dresses and tracksuits sold in size runs (series), at wholesale prices, shipped to Harare.',
    ];

    /** The wording offered for the two templates. Meta reviews them; the owner can change the words there. */
    public const TEMPLATES = [
        'intro_template' => ['Hello, this is {{1}} from BLESSLUXE, an online clothing shop in Zimbabwe. We came across your business and are looking for suppliers of {{2}}. Could you share your catalogue and wholesale prices? Thank you.', ['Tafadzwa', 'women\'s dresses and men\'s suits']],
        'check_template' => ['Hello, this is {{1}} from BLESSLUXE. We have an order ready and would like to check that these are still available: {{2}}. Please let us know. Thank you.', ['Rutendo', 'Navy suit, sizes 46, 48, 50 (3 pieces)']],
    ];

    public static function settings(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($saved)) {
            $saved = self::DEFAULTS;
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($saved), 'updated_at' => now()]);
        }
        $s = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        $s['auto_ask'] = (bool) $s['auto_ask'];
        foreach (['intro_template', 'check_template'] as $k) $s[$k] = preg_replace('/[^a-z0-9_]/', '', Str::lower((string) $s[$k])) ?: self::DEFAULTS[$k];
        $s['lang'] = preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', (string) $s['lang']) ? $s['lang'] : 'en';
        $s['brief'] = Str::limit(trim(strip_tags((string) $s['brief'])), 600, '');

        return $s;
    }

    public static function setConfig(array $patch): array
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode(array_merge(self::settings(), array_intersect_key($patch, self::DEFAULTS))), 'updated_at' => now()]);

        return self::settings();
    }

    /** The member who does a job — null when they were dismissed (then the job is not done). */
    private static function member(string $key): ?object
    {
        WarRoom::seed();
        $id = DB::table('war_room_staff')->where('key', $key)->where('status', 'active')->value('id');

        return $id ? WarRoom::member($id) : null;
    }

    private static function need(string $key): object
    {
        return self::member($key) ?? throw new \RuntimeException('Nobody is in that job — hire them back on the Team tab.');
    }

    private static function first(object $m): string
    {
        return Str::before($m->name, ' ');
    }

    /** Is the template approved at Meta? @return array{name: string, status: string, ready: bool} */
    public static function template(string $which): array
    {
        $name = self::settings()[$which];
        $all = WhatsApp::templates();
        $t = collect($all['templates'] ?? [])->firstWhere('name', $name);

        return ['name' => $name, 'status' => $t['status'] ?? ($all['ok'] ?? false ? 'MISSING' : 'UNKNOWN'), 'ready' => (bool) ($t['sendable'] ?? false), 'words' => self::TEMPLATES[$which][0]];
    }

    // ─── The scout: finding suppliers ──────────────────────────────

    /**
     * Look for suppliers online. Two calls (Google's rule: a search can't answer as
     * JSON): research in words, then the same findings as a list. Nothing is
     * messaged — the leads wait for a person. Contacts found online can be wrong
     * or out of date, and the page says so.
     *
     * @return array{added: int, found: int, cost: float}
     */
    public static function find(string $country, string $what): array
    {
        $m = self::need('scout');
        $country = isset(self::COUNTRIES[$country]) ? $country : 'China';
        $what = Str::limit(trim(strip_tags($what)), 200, '') ?: self::settings()['brief'];
        $who = "You are {$m->name}, {$m->title} at BLESSLUXE, an online clothing shop in Zimbabwe that imports in size runs (\"series\") and sells to shoppers in Harare. ";

        [$found, $c1] = WarRoom::ask($m, $who . 'You research suppliers carefully and never invent a contact: a phone number, a name or a web address is only given when you actually read it on a page, and you say which page.',
            "Search Google for clothing wholesalers, manufacturers or market traders in {$country} that sell: {$what}.\n"
            . 'Prefer businesses that export or sell wholesale to small shops, show their own product photos, and publish a WhatsApp or phone number. '
            . "List up to " . self::MAX_LEADS_PER_SEARCH . ". For each give: the business name, city, what they sell, the WhatsApp or phone number exactly as published (with country code), their website or page, and the address of the page where you read it. Leave out any business whose contact you could not actually find.",
            ['search' => true, 'temperature' => 0.2, 'max_output_tokens' => 4000]);
        [$raw, $c2] = WarRoom::ask($m, 'You turn research notes into JSON. Copy facts exactly; never add a number, a name or an address that is not in the notes. Use null for anything missing.',
            "NOTES\n{$found}\n\nAnswer as JSON: {\"suppliers\": [{\"name\": \"\", \"city\": \"\", \"sells\": \"\", \"contact\": \"the number as written\", \"website\": \"\", \"source_url\": \"\"}]}",
            ['json_mode' => true, 'temperature' => 0.0, 'max_output_tokens' => 4000]);
        $list = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true)['suppliers'] ?? [];

        $added = 0;
        foreach (array_slice((array) $list, 0, self::MAX_LEADS_PER_SEARCH) as $s) {
            $name = Str::limit(trim((string) ($s['name'] ?? '')), 150, '');
            if ($name === '') continue;
            $phone = WhatsApp::phone($s['contact'] ?? null);
            // A number we already know — as a lead, or as a supplier — is not a new lead.
            if ($phone && (DB::table('supplier_leads')->where('phone', $phone)->exists() || self::supplierByPhone($phone))) continue;
            if (! $phone && DB::table('supplier_leads')->where('name', $name)->exists()) continue;
            $url = fn ($v) => preg_match('#^https?://#i', (string) $v) ? Str::limit((string) $v, 480, '') : null;
            DB::table('supplier_leads')->insert([
                'id' => (string) Str::ulid(), 'name' => $name, 'country' => $country, 'city' => Str::limit(trim((string) ($s['city'] ?? '')), 80, '') ?: null,
                'sells' => Str::limit(trim((string) ($s['sells'] ?? '')), 390, '') ?: null, 'phone' => $phone, 'contact' => Str::limit(trim((string) ($s['contact'] ?? '')), 190, '') ?: null,
                'website' => $url($s['website'] ?? null), 'source_url' => $url($s['source_url'] ?? null), 'status' => 'found', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $added++;
        }

        return ['added' => $added, 'found' => count((array) $list), 'cost' => round($c1 + $c2, 4)];
    }

    /**
     * A person pressed Start on a lead: the first message goes out. Outside the
     * 24-hour window (the usual case — they have never written) that is the
     * approved intro template; nothing else is allowed by WhatsApp.
     */
    public static function start(string $leadId, ?string $adminId = null): array
    {
        $lead = DB::table('supplier_leads')->where('id', $leadId)->first() ?? throw new \RuntimeException('That supplier is not on the list.');
        if (! $lead->phone) throw new \RuntimeException('No WhatsApp number was found for them. Add one first.');
        if ($lead->status === 'contacted') return (array) $lead;   // a second press sends nothing more
        if ($lead->status !== 'found') throw new \RuntimeException('That conversation has already started.');
        if (! WhatsApp::configured()) throw new \RuntimeException('WhatsApp is not set up on the server.');
        $m = self::need('scout');
        $contact = WhatsApp::contact($lead->phone);
        if ($contact?->opted_out_at) throw new \RuntimeException('They asked not to be messaged (STOP).');
        if (DB::table('customers')->where('phone', 'like', '%' . substr($lead->phone, -9))->exists()) throw new \RuntimeException('That number belongs to a customer account, so it is not written to as a supplier.');

        $s = self::settings();
        $what = Str::limit($lead->sells ?: $s['brief'], 120, '');
        if (WhatsApp::windowOpen($contact)) {
            $sent = WhatsApp::text($lead->phone, 'Hello, this is ' . self::first($m) . " from BLESSLUXE, an online clothing shop in Zimbabwe. We're looking for suppliers of {$what}. Could you share your catalogue and wholesale prices? Thank you.", 'lead-start:' . $lead->id, $adminId);
        } else {
            $t = self::template('intro_template');
            if (! $t['ready']) throw new \RuntimeException("WhatsApp only allows a first message from an approved template, and \"{$t['name']}\" is " . Str::lower($t['status']) . '. Create it below (Meta reviews it, usually within a day), then press Start again.');
            $sent = WhatsApp::templateNamed($lead->phone, $t['name'], $s['lang'], [self::first($m), $what], 'lead-start:' . $lead->id, WhatsApp::fill($t['words'], [self::first($m), $what]), $adminId);
        }
        if (! $sent) throw new \RuntimeException('WhatsApp did not accept the message. Open the chat in the WhatsApp inbox to see Meta\'s reason.');
        DB::table('supplier_leads')->where('id', $lead->id)->update(['status' => 'contacted', 'contacted_at' => now(), 'updated_at' => now()]);

        return (array) DB::table('supplier_leads')->where('id', $lead->id)->first();
    }

    // ─── The buyer: what has to be ordered, and asking for it ──────

    private static function supplierByPhone(string $phone): ?object
    {
        // Suppliers' numbers were typed by staff in any shape; compare what WhatsApp would dial.
        return DB::table('suppliers')->whereNotNull('phone')->whereNull('affiliate_id')->get(['id', 'name', 'phone'])->first(fn ($s) => WhatsApp::phone($s->phone) === $phone);
    }

    /**
     * Paid pieces that have to be ordered from a supplier and nobody has confirmed:
     * imports, and series sizes ONLY once their series has filled (an unfilled run
     * is not ordered). Grouped by supplier, with what it costs from the cost on
     * record and where its availability check stands.
     *
     * @return list<array>
     */
    public static function toOrder(): array
    {
        $rows = DB::table('order_line_items as l')->join('orders as o', 'o.id', '=', 'l.order_id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->where('o.payment_status', 'paid')->whereNotIn('o.status', ['refunded', 'cancelled'])->where('p.sourcing', 'import')->whereNull('p.owner_affiliate_id')
            ->orderBy('s.name')->orderBy('l.title')->orderBy('l.id')->limit(800)
            ->get(['l.id', 'l.title', 'l.variant_title', 'l.quantity', 'l.unit_cost', 'l.metadata', 'p.metadata as pm', 'p.origin_country', 's.id as sid', 's.name as sname', 's.phone as sphone']);
        $meta = fn ($j) => json_decode((string) $j, true) ?: [];
        $campaigns = DB::table('pack_campaigns')->whereIn('id', $rows->map(fn ($r) => $meta($r->metadata)['pack_campaign_id'] ?? null)->filter()->unique()->all())->get(['id', 'title', 'status', 'public_code'])->keyBy('id');
        $checks = DB::table('supplier_checks')->whereIn('status', ['asked', 'available', 'partial', 'unavailable', 'unclear'])->orderByDesc('id')->get();
        $inCheck = [];
        foreach ($checks as $c) foreach (json_decode($c->lines, true) ?: [] as $line) $inCheck[$line['id']] ??= $c;

        $groups = [];
        foreach ($rows as $r) {
            $lm = $meta($r->metadata);
            if (! empty($lm['supplier_confirmed_at'])) continue;
            $series = ! empty($lm['pack_campaign_id']) ? $campaigns->get($lm['pack_campaign_id']) : null;
            if ($series && $series->status !== 'filled') continue;
            $key = $r->sid ?: 'none';
            $phone = WhatsApp::phone($r->sphone);
            $groups[$key] ??= ['supplier' => $r->sid ? ['id' => $r->sid, 'name' => $r->sname, 'phone' => $phone, 'country' => $r->origin_country] : null, 'lines' => [], 'pieces' => 0, 'cost' => 0, 'shipping' => 0, 'no_cost' => 0, 'new' => 0, 'check' => null];
            $qty = (int) $r->quantity;
            $check = $inCheck[$r->id] ?? null;
            $groups[$key]['lines'][] = ['id' => $r->id, 'title' => $r->title, 'size' => $r->variant_title, 'quantity' => $qty, 'unit_cost' => $r->unit_cost !== null ? (int) $r->unit_cost : null,
                'series' => $series ? ['title' => $series->title, 'code' => $series->public_code] : null, 'asked' => (bool) $check];
            $groups[$key]['pieces'] += $qty;
            $groups[$key]['cost'] += $qty * (int) ($r->unit_cost ?? 0);
            // What the buyers already paid us towards bringing it in — the courier's bill is paid from this.
            $groups[$key]['shipping'] += $qty * (int) ($meta($r->pm)['quick']['shipping'] ?? 0);
            if (! $r->unit_cost) $groups[$key]['no_cost'] += $qty;
            if (! $check) $groups[$key]['new']++;
            if ($check && ! $groups[$key]['check']) $groups[$key]['check'] = self::presentCheck($check);
        }

        return array_values($groups);
    }

    private static function presentCheck(object $c): array
    {
        return ['id' => $c->id, 'status' => $c->status, 'pieces' => (int) $c->pieces, 'cost' => (int) $c->cost, 'answer' => $c->answer, 'quoted' => $c->quoted,
            'asked_at' => \Illuminate\Support\Carbon::parse($c->created_at)->toIso8601String(), 'answered_at' => $c->answered_at ? \Illuminate\Support\Carbon::parse($c->answered_at)->toIso8601String() : null];
    }

    /** "Navy suit — 46, 48 (2); Linen dress — M (1)": the list as a person would type it. */
    private static function listOf(array $lines, string $glue): string
    {
        $by = [];
        foreach ($lines as $l) {
            $by[$l['title']]['sizes'][] = ($l['size'] ?: 'one size') . ($l['quantity'] > 1 ? ' ×' . $l['quantity'] : '');
            $by[$l['title']]['n'] = ($by[$l['title']]['n'] ?? 0) + $l['quantity'];
        }

        return implode($glue, array_map(fn ($title, $x) => "{$title} — " . implode(', ', $x['sizes']) . " ({$x['n']} " . Str::plural('piece', $x['n']) . ')', array_keys($by), $by));
    }

    /**
     * Ask one supplier whether the pieces we have to order are still available.
     * Only lines not already in a check are asked about. Plain text when they
     * wrote in the last 24 hours, the approved template otherwise.
     */
    public static function ask(string $supplierId, ?string $adminId = null): array
    {
        $m = self::need('buyer');
        if (! WarRoom::settings()['enabled']) throw new \RuntimeException('The War Room is switched off.');
        $group = collect(self::toOrder())->first(fn ($g) => ($g['supplier']['id'] ?? null) === $supplierId) ?? throw new \RuntimeException('There is nothing to order from that supplier right now.');
        $phone = $group['supplier']['phone'] ?: throw new \RuntimeException('That supplier has no WhatsApp number on record. Add it under Quick process → Orders, or on a product.');
        $lines = array_values(array_filter($group['lines'], fn ($l) => ! $l['asked']));
        if (! $lines) throw new \RuntimeException('They have already been asked about all of it.');
        if (WhatsApp::contact($phone)?->opted_out_at) throw new \RuntimeException('They asked not to be messaged (STOP).');

        $id = (string) Str::ulid();
        $s = self::settings();
        if (WhatsApp::windowOpen(WhatsApp::contact($phone))) {
            $sent = WhatsApp::text($phone, 'Hi, ' . self::first($m) . " here from BLESSLUXE. We have an order ready — could you check these are all still available?\n\n• " . self::listOf($lines, "\n• ") . "\n\nPlease let me know, and the total. Thank you!", 'supplier-check:' . $id, $adminId);
        } else {
            $t = self::template('check_template');
            if (! $t['ready']) throw new \RuntimeException("They haven't written in the last 24 hours, so WhatsApp needs the approved template \"{$t['name']}\" — it is " . Str::lower($t['status']) . '. Create it below, or message them from the WhatsApp inbox.');
            $list = Str::limit(self::listOf($lines, '; '), 480, '…');
            $sent = WhatsApp::templateNamed($phone, $t['name'], $s['lang'], [self::first($m), $list], 'supplier-check:' . $id, WhatsApp::fill($t['words'], [self::first($m), $list]), $adminId);
        }
        if (! $sent) throw new \RuntimeException('WhatsApp did not accept the message. Open the chat in the WhatsApp inbox to see Meta\'s reason.');
        DB::table('supplier_checks')->insert([
            'id' => $id, 'supplier_id' => $supplierId, 'phone' => $phone, 'lines' => json_encode(array_map(fn ($l) => array_diff_key($l, ['asked' => 1, 'series' => 1]), $lines)),
            'pieces' => array_sum(array_column($lines, 'quantity')), 'cost' => array_sum(array_map(fn ($l) => $l['quantity'] * (int) $l['unit_cost'], $lines)),
            'status' => 'asked', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return self::presentCheck(DB::table('supplier_checks')->where('id', $id)->first());
    }

    /** The hourly run: with `auto_ask` on, ask every supplier who has something new and a number. */
    public static function run(): array
    {
        if (! WarRoom::settings()['enabled'] || ! self::settings()['auto_ask'] || ! self::member('buyer')) return ['asked' => 0];
        $asked = 0;
        foreach (self::toOrder() as $g) {
            if (! $g['supplier'] || ! $g['supplier']['phone'] || ! $g['new']) continue;
            try { self::ask($g['supplier']['id']); $asked++; } catch (\Throwable $e) { Log::info('[sourcing] could not ask a supplier', ['supplier' => $g['supplier']['id'], 'why' => $e->getMessage()]); }
        }

        return ['asked' => $asked];
    }

    /** The owner paid the supplier for a check: every line in it is ticked as confirmed, as Quick → Orders does. */
    public static function paid(string $checkId, ?string $by): void
    {
        $c = DB::table('supplier_checks')->where('id', $checkId)->first() ?? throw new \RuntimeException('That check is not there.');
        foreach (json_decode($c->lines, true) ?: [] as $l) {
            $row = DB::table('order_line_items')->where('id', $l['id'])->first(['id', 'metadata']);
            if (! $row) continue;
            $meta = json_decode((string) $row->metadata, true) ?: [];
            $meta['supplier_confirmed_at'] ??= now()->toIso8601String();
            $meta['supplier_confirmed_by'] ??= $by ?: 'War Room';
            DB::table('order_line_items')->where('id', $row->id)->update(['metadata' => json_encode($meta)]);
        }
        DB::table('supplier_checks')->where('id', $checkId)->update(['status' => 'paid', 'updated_at' => now()]);
    }

    // ─── Their side of the chat ────────────────────────────────────

    /** Is this number a supplier's — one on record, or a lead a person started? Then it is ours, not LUXE's. */
    public static function owns(string $phone): bool
    {
        return DB::table('supplier_leads')->where('phone', $phone)->whereIn('status', ['contacted', 'talking', 'supplier'])->exists() || (bool) self::supplierByPhone($phone);
    }

    private static function voice(object $m): string
    {
        return "You are {$m->name}, who handles buying for BLESSLUXE, an online clothing shop in Harare, Zimbabwe. You are chatting on WhatsApp with a clothing SUPPLIER.\n"
            . "HOW YOU WRITE: like a real buyer typing on a phone — warm, brief, natural. One to three short sentences. One question at a time. No bullet points, no headings, no bold, no emoji unless they use them first, no \"I hope this message finds you well\", no sign-off on every message. Match their language and their level of formality. Use their name once you know it.\n"
            . "WHAT YOU NEVER DO:\n"
            . "- Never place an order, agree a price, promise a payment or a date, or say the shop WILL buy. You are checking and comparing. When they ask for an order to be confirmed, a deposit, or payment details, say you will confirm with the owner and come back — and set needs_owner.\n"
            . "- Never give anything about the shop's customers, sales figures, margins or what other suppliers charge.\n"
            . "- Never state a fact about the shop you were not given here. If you don't know, say you'll check.\n"
            . "- If they ask whether you are a real person, a bot or AI, tell the truth in one easy line — you are BLESSLUXE's AI buying assistant, and the owner reads these chats and can call them — then carry on. Never claim to be human.\n"
            . 'Answer ONLY as JSON.';
    }

    /** The last messages with a number, oldest first, and the newest pictures they sent (for the model to look at). */
    private static function chat(string $phone): array
    {
        $rows = DB::table('whatsapp_messages')->where('phone', $phone)->orderByDesc('id')->limit(24)->get()->reverse()->values();
        $lines = $rows->map(fn ($r) => ($r->direction === 'in' ? 'THEM: ' : 'US: ') . ($r->kind === 'image' ? '[a photo] ' : '') . Str::limit(trim((string) $r->body), 700))->implode("\n");
        $pictures = $rows->where('direction', 'in')->whereNotNull('media_url')->reverse()->take(3)->map(fn ($r) => Media::asReference($r->media_url))->filter()->values()->all();

        return [$lines, $pictures];
    }

    /**
     * A supplier (or a started lead) wrote. Called from WhatsApp::handle instead of
     * LUXE. Quiet when a person has the chat, capped per number per hour.
     */
    public static function handle(array $msg): void
    {
        $phone = $msg['phone'];
        if (! WarRoom::settings()['enabled'] || WhatsApp::luxePaused(WhatsApp::contact($phone))) return;
        if (RateLimiter::tooManyAttempts('sourcing:' . $phone, self::REPLIES_PER_HOUR)) return;
        RateLimiter::hit('sourcing:' . $phone, 3600);

        $check = DB::table('supplier_checks')->where('phone', $phone)->whereIn('status', ['asked', 'unclear', 'partial'])->orderByDesc('id')->first();
        $lead = DB::table('supplier_leads')->where('phone', $phone)->first();
        $m = self::member($check || ! $lead ? 'buyer' : 'scout') ?? self::member('buyer') ?? self::member('scout');
        if (! $m) return;
        if ($lead && $lead->status === 'contacted') DB::table('supplier_leads')->where('id', $lead->id)->update(['status' => 'talking', 'updated_at' => now()]);

        [$chat, $pictures] = self::chat($phone);
        $about = $check
            ? "YOU ASKED THIS SUPPLIER WHETHER THESE ARE STILL AVAILABLE (our order, ready to place once the owner pays):\n• " . self::listOf(json_decode($check->lines, true) ?: [], "\n• ")
                . "\nFind out, item by item if needed: is all of it available now? If not, what is missing and when? What is their total and how do they want to be paid? You do NOT agree to pay."
            : "WHAT THE SHOP IS LOOKING FOR: " . self::settings()['brief']
                . "\nWHAT WE KNOW ABOUT THEM SO FAR: " . ($lead?->learned ?: ($lead?->sells ?: 'nothing yet'))
                . "\nFind out, a step at a time: their catalogue and photos of current styles; wholesale price per piece and for a full size run (\"series\"); which sizes are in a run; minimum order; how long an order takes; whether they ship to Harare, Zimbabwe and roughly what it costs; how they are paid. When they send photos, say something specific about what you see and ask about that style.";
        $shape = $check
            ? '{"reply": "your WhatsApp message", "verdict": "available | partial | unavailable | unclear", "answer": "one line: what they said about availability", "quoted": "any total or price THEY stated, word for word, else null", "needs_owner": false, "why_owner": null}'
            : '{"reply": "your WhatsApp message", "learned": "everything known about this supplier so far, as short notes: styles, prices, sizes in a run, minimum order, lead time, shipping, payment", "needs_owner": false, "why_owner": null}';
        try {
            [$raw] = WarRoom::ask($m, self::voice($m), $about . "\n\nTHE CHAT SO FAR\n{$chat}\n\n" . ($pictures ? 'Their latest photos are attached — look at them. ' : '') . "Write your next message. JSON, exactly: {$shape}",
                ['json_mode' => true, 'temperature' => 0.8, 'max_output_tokens' => 1500] + ($pictures ? ['images' => $pictures] : []));
        } catch (OutOfBudget $e) {
            return;
        } catch (\Throwable $e) {
            Log::warning('[sourcing] could not answer a supplier', ['error' => $e->getMessage()]);

            return;
        }
        $out = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true) ?: [];
        $reply = trim(preg_replace('/[*_#`]+/', '', (string) ($out['reply'] ?? '')));
        if ($reply !== '') WhatsApp::text($phone, Str::limit($reply, 900, ''));

        $name = $lead?->name ?: (self::supplierByPhone($phone)?->name ?? 'A supplier');
        if ($check) {
            $verdict = in_array($out['verdict'] ?? '', ['available', 'partial', 'unavailable', 'unclear'], true) ? $out['verdict'] : 'unclear';
            DB::table('supplier_checks')->where('id', $check->id)->update([
                'status' => $verdict === 'unclear' ? ($check->status === 'asked' ? 'unclear' : $check->status) : $verdict,
                'answer' => Str::limit(trim((string) ($out['answer'] ?? '')), 590, '') ?: $check->answer, 'quoted' => Str::limit(trim((string) ($out['quoted'] ?? '')), 190, '') ?: $check->quoted,
                'answered_at' => now(), 'updated_at' => now(),
            ]);
            // The owner is told once per answer that settles it — with OUR figure, from the cost on record.
            if ($verdict !== 'unclear' && $verdict !== $check->status) {
                $ours = '$' . number_format($check->cost / 100, 2);
                Notifications::forAllAdmins('supplier_answer', match ($verdict) {
                    'available' => "{$name} has all {$check->pieces} pieces — {$ours} to pay",
                    'partial' => "{$name} has only part of the order",
                    default => "{$name} does not have the order",
                }, Str::limit(trim((string) ($out['answer'] ?? '')) . ($verdict === 'available' ? " Our cost on record: {$ours}." : ''), 240), '/admin/war-room?tab=suppliers');
            }
        } elseif ($lead && trim((string) ($out['learned'] ?? '')) !== '') {
            DB::table('supplier_leads')->where('id', $lead->id)->update(['learned' => Str::limit(trim((string) $out['learned']), 3000, ''), 'updated_at' => now()]);
        }
        if (! empty($out['needs_owner'])) {
            // Quiet until a person answers from the WhatsApp inbox — the same flag "ask for a person" sets.
            DB::table('whatsapp_contacts')->where('phone', $phone)->whereNull('needs_human_at')->update(['needs_human_at' => now(), 'updated_at' => now()]);
            Notifications::forAllAdmins('supplier_needs_owner', "{$name} needs your answer", Str::limit((string) ($out['why_owner'] ?? 'They asked for something only you can decide.'), 240), '/admin/whatsapp');
        }
    }

    /** Keep a lead as a supplier on record, so products can be linked to it and orders checked with it. */
    public static function keep(string $leadId): string
    {
        $lead = DB::table('supplier_leads')->where('id', $leadId)->first() ?? throw new \RuntimeException('That supplier is not on the list.');
        if ($lead->supplier_id) return $lead->supplier_id;
        $existing = $lead->phone ? self::supplierByPhone($lead->phone) : null;
        $id = $existing->id ?? ('sup_' . Str::lower(Str::random(20)));
        if (! $existing) {
            DB::table('suppliers')->insert(['id' => $id, 'name' => $lead->name, 'phone' => $lead->phone ? '+' . $lead->phone : null, 'link' => $lead->website, 'country' => self::COUNTRIES[$lead->country] ?? null,
                'notes' => Str::limit(trim(($lead->sells ? $lead->sells . "\n" : '') . (string) $lead->learned), 2000, ''), 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('supplier_leads')->where('id', $leadId)->update(['status' => 'supplier', 'supplier_id' => $id, 'updated_at' => now()]);

        return $id;
    }
}
