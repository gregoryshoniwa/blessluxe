<?php

namespace App\Services;

use App\Models\Affiliate;
use App\Models\AffiliateSale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Affiliates' OWN pieces and series (the owner's rules, Dec 2026).
 *
 * An active affiliate lists their own stock with the quick form. It is live at once,
 * in THEIR shop only, and is sold by BLESSLUXE through the ordinary checkout — the
 * shopper sees no difference. What differs is the money:
 *
 *   - THE WHOLE SALE IS THE AFFILIATE'S (price × quantity). BLESSLUXE takes no cut of
 *     the piece: it makes its margin on the payment itself (BlessedPay). No commission
 *     is worked out on these lines, and they earn and spend NO Bees — Bees are a
 *     discount BLESSLUXE funds, and this isn't BLESSLUXE's money.
 *   - WHEN it becomes theirs depends on where the piece is:
 *       import  → on payment (they pay their own supplier; the shipping the shopper
 *                 paid at checkout stays with BLESSLUXE, which pays the courier direct);
 *       in Zimbabwe → when the affiliate enters the buyer's COLLECTION REFERENCE, a
 *                 code only the buyer was given — proof the piece changed hands;
 *       a series size → when the series FILLS (an unfilled series is refunded).
 *   - "Theirs" means added to `affiliates.total_earnings` as an ordinary pending
 *     `affiliate_sales` row, so the payout is the existing one: the affiliate says
 *     where to pay in Messages, staff pay and press Mark paid. We never pay their
 *     supplier or carry their stock.
 *   - A return or refund is an ISSUE (`affiliate_issues`) staff track; while one is
 *     open on a sale nothing is earned on it. A refunded order voids its sales.
 *
 * Ships OFF (`affiliate_own` settings key). The AI helpers in the affiliate's quick
 * form are paid for from their store credit, at `ai_cents` a use.
 */
class AffiliateOwn
{
    public const KEY = 'affiliate_own';
    public const DEFAULTS = ['enabled' => false, 'ai_cents' => 5];
    public const LIMITS = ['ai_cents' => [1, 500]];
    public const KINDS = ['return', 'refund', 'other'];
    public const WRONG_CODES_A_DAY = 15;

    public static function settings(): array
    {
        $raw = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($raw)) {
            $raw = self::DEFAULTS;
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($raw), 'updated_at' => now()]);
        }
        [$min, $max] = self::LIMITS['ai_cents'];

        return ['enabled' => (bool) ($raw['enabled'] ?? false), 'ai_cents' => max($min, min($max, (int) ($raw['ai_cents'] ?? self::DEFAULTS['ai_cents'])))];
    }

    public static function setConfig(array $patch): array
    {
        $s = self::settings();
        if (array_key_exists('enabled', $patch)) $s['enabled'] = (bool) $patch['enabled'];
        if (array_key_exists('ai_cents', $patch)) $s['ai_cents'] = max(self::LIMITS['ai_cents'][0], min(self::LIMITS['ai_cents'][1], (int) $patch['ai_cents']));
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($s), 'updated_at' => now()]);

        return $s;
    }

    public static function money(int $cents): string
    {
        return '$' . number_format($cents / 100, 2);
    }

    /** Whose piece this is, or null for the shop's own. */
    public static function ownerId(?string $productId): ?string
    {
        return $productId ? DB::table('products')->where('id', $productId)->value('owner_affiliate_id') : null;
    }

    /** The part of a bag that is affiliates' own pieces, in cents — Bees can't be spent on it. */
    public static function ownSubtotal(iterable $lines): int
    {
        $lines = collect($lines);
        $owned = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->whereIn('v.id', $lines->pluck('variant_id')->filter()->all())->whereNotNull('p.owner_affiliate_id')->pluck('v.id')->flip();

        return (int) $lines->filter(fn ($l) => $owned->has($l->variant_id))->sum(fn ($l) => $l->unit_price * $l->quantity);
    }

    // ─── When an order is paid ──────────────────────────────────────────

    /**
     * Keep one row for every paid line that is an affiliate's own piece.
     * @param  list<array{line_id: string, product_id: string, title: string, quantity: int, unit_price: int, campaign_id: ?string}>  $lines
     * @return int  cents of the order that are affiliates' own (no Bees are earned on it)
     */
    public static function record(string $orderId, array $lines): int
    {
        $total = 0;
        foreach ($lines as $l) {
            $p = DB::table('products')->where('id', $l['product_id'])->first(['owner_affiliate_id', 'sourcing']);
            if (! $p?->owner_affiliate_id) continue;
            $amount = (int) $l['unit_price'] * (int) $l['quantity'];
            $total += $amount;
            if (DB::table('affiliate_own_sales')->where('line_item_id', $l['line_id'])->exists()) continue;

            $import = $p->sourcing === Couriers::IMPORT;
            $series = ! empty($l['campaign_id']);
            // A series size waits for the series; a piece here waits for the hand-over; an import is theirs now.
            $status = $series ? 'awaiting_fill' : ($import ? 'earned' : 'awaiting_collection');
            $code = ! $import ? (string) random_int(100000, 999999) : null;
            $id = (string) Str::ulid();
            DB::table('affiliate_own_sales')->insert([
                'id' => $id, 'affiliate_id' => $p->owner_affiliate_id, 'order_id' => $orderId, 'line_item_id' => $l['line_id'], 'product_id' => $l['product_id'],
                'pack_campaign_id' => $l['campaign_id'] ?: null, 'title' => Str::limit($l['title'], 250, ''), 'quantity' => (int) $l['quantity'], 'amount' => $amount,
                'sourcing' => $import ? 'import' : 'local', 'status' => $series || ! $import ? $status : 'awaiting_fill', 'collection_code' => $code,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($code) {
                // The buyer's copy: it rides on their order line (order page, receipt).
                $meta = json_decode((string) DB::table('order_line_items')->where('id', $l['line_id'])->value('metadata'), true) ?: [];
                DB::table('order_line_items')->where('id', $l['line_id'])->update(['metadata' => json_encode($meta + ['collection_code' => $code])]);
            }
            if ($status === 'earned') self::earn($id);
            // The buyer's reference, on WhatsApp and Telegram too — once the piece can really be collected.
            if ($status === 'awaiting_collection') defer(fn () => Collections::tellOwn($id));
            self::tell($p->owner_affiliate_id, 'own_sale', 'You sold ' . $l['title'], match ($status) {
                'earned' => self::money($amount) . ' has been added to what we owe you. Order it from your supplier now.',
                'awaiting_fill' => 'A size was taken in your series. It is yours once the series fills.',
                default => 'Hand it over, then enter the buyer\'s collection reference under My shop to claim ' . self::money($amount) . '.',
            });
        }

        return $total;
    }

    /** The sale's money becomes the affiliate's: an ordinary pending affiliate sale, paid out the usual way. Once. */
    public static function earn(string $saleId): bool
    {
        return DB::transaction(function () use ($saleId) {
            $s = DB::table('affiliate_own_sales')->where('id', $saleId)->lockForUpdate()->first();
            if (! $s || $s->held || ! in_array($s->status, ['awaiting_collection', 'awaiting_fill'], true)) return false;
            DB::table('affiliate_own_sales')->where('id', $saleId)->update(['status' => 'earned', 'earned_at' => now(), 'updated_at' => now()]);
            AffiliateSale::create([
                'id' => 'asal_' . Str::random(20), 'affiliate_id' => $s->affiliate_id, 'order_id' => $s->order_id,
                'order_total' => $s->amount, 'base_total' => 0, 'markup_total' => 0, 'commission_amount' => $s->amount,
                'currency_code' => 'usd', 'status' => 'pending',
                'metadata' => ['kind' => 'own_sale', 'own_sale_id' => $s->id, 'title' => $s->title], 'created_at' => now(),
            ]);
            Affiliate::where('id', $s->affiliate_id)->update(['total_earnings' => DB::raw('total_earnings + ' . (int) $s->amount), 'updated_at' => now()]);

            return true;
        });
    }

    /** A series filled: its imported sizes are earned; sizes of a piece in Zimbabwe now wait for their hand-over. */
    public static function seriesFilled(string $campaignId): void
    {
        foreach (DB::table('affiliate_own_sales')->where('pack_campaign_id', $campaignId)->where('status', 'awaiting_fill')->get() as $s) {
            if ($s->sourcing === 'import') {
                self::earn($s->id);
            } else {
                $n = DB::table('affiliate_own_sales')->where('id', $s->id)->where('status', 'awaiting_fill')->update(['status' => 'awaiting_collection', 'updated_at' => now()]);
                if ($n) { $id = $s->id; defer(fn () => Collections::tellOwn($id, true)); }
            }
        }
    }

    /** An order was refunded: its sales are void. (What was already earned is reversed by OrderRefunds, with every other affiliate sale.) */
    public static function orderRefunded(string $orderId): void
    {
        DB::table('affiliate_own_sales')->where('order_id', $orderId)->where('status', '!=', 'refunded')->update(['status' => 'refunded', 'held' => false, 'updated_at' => now()]);
    }

    // ─── The hand-over ──────────────────────────────────────────────────

    /**
     * The affiliate types the reference the buyer read to them. Right → that sale is earned.
     * @return array{ok: bool, error?: string, sale?: array}
     */
    public static function claim(Affiliate $a, string $code): array
    {
        $found = self::lookUp($a, $code);
        if (! $found['ok']) return $found;
        $s = $found['row'];
        if ($s->status !== 'awaiting_collection') return ['ok' => false, 'error' => 'That reference was already used — the piece is marked as handed over.'];
        if ($s->held) return ['ok' => false, 'error' => 'There is an open issue on that sale. It can be claimed once we have closed it.'];

        DB::table('affiliate_own_sales')->where('id', $s->id)->update(['collected_at' => now()]);
        self::earn($s->id);

        return ['ok' => true, 'sale' => self::saleShape(DB::table('affiliate_own_sales')->where('id', $s->id)->first())];
    }

    /**
     * The sale a reference belongs to — waiting for its hand-over, or already handed over. A wrong guess is
     * counted (the reference is six digits: without a cap it could be ground out), a right one never is.
     * @return array{ok: bool, error?: string, row?: object}
     */
    public static function lookUp(Affiliate $a, string $code): array
    {
        $code = preg_replace('/\D/', '', $code);
        $key = 'own-claim-wrong:' . $a->id . ':' . now()->toDateString();
        if ((int) Cache::get($key, 0) >= self::WRONG_CODES_A_DAY) return ['ok' => false, 'error' => 'Too many wrong references today. Message us and we will sort it out.'];

        $s = strlen($code) === 6 ? DB::table('affiliate_own_sales')->where('affiliate_id', $a->id)->where('collection_code', $code)
            ->where(fn ($q) => $q->where('status', 'awaiting_collection')->orWhere(fn ($q) => $q->where('status', 'earned')->whereNotNull('collected_at')))
            ->orderByRaw("status = 'awaiting_collection' desc")->first() : null;
        if (! $s) {
            Cache::put($key, (int) Cache::get($key, 0) + 1, now()->endOfDay());

            return ['ok' => false, 'error' => 'That reference doesn\'t match a piece waiting to be collected. Ask the buyer to read it from their order.'];
        }

        return ['ok' => true, 'row' => $s];
    }

    // ─── Issues ─────────────────────────────────────────────────────────

    public static function openIssue(string $affiliateId, ?string $saleId, string $kind, string $note, string $by): array
    {
        $sale = $saleId ? DB::table('affiliate_own_sales')->where('id', $saleId)->where('affiliate_id', $affiliateId)->first() : null;
        if ($saleId && ! $sale) throw new \InvalidArgumentException('That sale is not one of yours.');
        if ($sale && DB::table('affiliate_issues')->where('own_sale_id', $sale->id)->where('status', 'open')->exists()) throw new \InvalidArgumentException('There is already an open issue on that sale.');

        $id = (string) Str::ulid();
        DB::table('affiliate_issues')->insert(['id' => $id, 'affiliate_id' => $affiliateId, 'own_sale_id' => $sale?->id, 'order_id' => $sale?->order_id,
            'kind' => in_array($kind, self::KINDS, true) ? $kind : 'other', 'note' => Str::limit(trim($note), 2000, ''), 'opened_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
        if ($sale) DB::table('affiliate_own_sales')->where('id', $sale->id)->update(['held' => true, 'updated_at' => now()]);

        if ($by === 'affiliate') {
            $code = Affiliate::where('id', $affiliateId)->value('code');
            Notifications::forAllAdmins('affiliate_issue', "{$code} opened a " . ($kind === 'other' ? 'question' : $kind) . ' issue', Str::limit($note, 140), '/admin/affiliates/' . $affiliateId);
        } else {
            self::tell($affiliateId, 'own_issue', 'BLESSLUXE opened an issue on one of your sales', Str::limit($note, 140));
        }

        return self::issueShape(DB::table('affiliate_issues')->where('id', $id)->first());
    }

    /**
     * Staff close an issue. `released` — the sale stands (and can be earned again); `refunded` — the sale is
     * void (staff refund the ORDER with the ordinary refund button, which reverses anything already earned);
     * `closed` — nothing to do with money.
     */
    public static function resolveIssue(string $issueId, string $outcome, ?string $note): array
    {
        $i = DB::table('affiliate_issues')->where('id', $issueId)->first();
        if (! $i) throw new \InvalidArgumentException('No such issue.');
        if ($i->status === 'open') {
            DB::table('affiliate_issues')->where('id', $issueId)->update(['status' => 'resolved', 'outcome' => $outcome, 'resolution' => $note ? Str::limit(trim($note), 2000, '') : null, 'resolved_at' => now(), 'updated_at' => now()]);
            if ($i->own_sale_id) {
                $sale = DB::table('affiliate_own_sales')->where('id', $i->own_sale_id)->first();
                DB::table('affiliate_own_sales')->where('id', $i->own_sale_id)->update(['held' => false, 'updated_at' => now()]);
                if ($outcome === 'refunded' && $sale && $sale->status !== 'earned') {
                    DB::table('affiliate_own_sales')->where('id', $sale->id)->update(['status' => 'refunded']);
                }
                // An import held before it was earned is earned now that the issue is closed in its favour.
                if ($outcome === 'released' && $sale && $sale->sourcing === 'import' && $sale->status === 'awaiting_fill' && ! $sale->pack_campaign_id) self::earn($sale->id);
            }
            self::tell($i->affiliate_id, 'own_issue', 'Your issue was closed: ' . ['released' => 'the sale stands', 'refunded' => 'the buyer is being refunded', 'closed' => 'closed'][$outcome], $note);
        }

        return self::issueShape(DB::table('affiliate_issues')->where('id', $issueId)->first());
    }

    // ─── What the affiliate and staff see ───────────────────────────────

    public static function saleShape(object $s): array
    {
        return ['id' => $s->id, 'title' => $s->title, 'quantity' => (int) $s->quantity, 'amount' => self::money((int) $s->amount), 'status' => $s->status, 'held' => (bool) $s->held,
            'where' => $s->sourcing, 'series' => (bool) $s->pack_campaign_id, 'order' => strtoupper(substr((string) $s->order_id, -8)),
            'created_at' => Carbon::parse($s->created_at)->toIso8601String()];
    }

    public static function issueShape(object $i): array
    {
        return ['id' => $i->id, 'affiliate_id' => $i->affiliate_id, 'sale_id' => $i->own_sale_id, 'order_id' => $i->order_id, 'kind' => $i->kind, 'note' => $i->note, 'opened_by' => $i->opened_by,
            'status' => $i->status, 'outcome' => $i->outcome, 'resolution' => $i->resolution, 'created_at' => Carbon::parse($i->created_at)->toIso8601String()];
    }

    /** @return array{name: ?string, phone: ?string}|null */
    private static function buyerOf(string $orderId): ?array
    {
        $o = DB::table('orders')->where('id', $orderId)->first(['metadata', 'shipping_address', 'customer_id']);
        if (! $o) return null;
        $contact = json_decode((string) $o->metadata, true)['contact'] ?? [];
        $addr = json_decode((string) $o->shipping_address, true) ?: [];
        $c = $o->customer_id ? DB::table('customers')->where('id', $o->customer_id)->first(['first_name', 'phone']) : null;
        $name = trim((string) ($contact['name'] ?? $addr['first_name'] ?? $c?->first_name ?? ''));

        return ['name' => $name !== '' ? explode(' ', $name)[0] : null, 'phone' => ($contact['phone'] ?? $addr['phone'] ?? $c?->phone ?? null) ?: null];
    }

    /** My shop → My own pieces: what they listed, what sold, what is waiting, their issues. */
    public static function dashboard(Affiliate $a): array
    {
        $s = self::settings();
        $credit = StoreCredit::settings();
        $pieces = DB::table('products as p')->where('p.owner_affiliate_id', $a->id)->orderByDesc('p.created_at')->limit(200)
            ->get(['p.id', 'p.title', 'p.handle', 'p.thumbnail', 'p.status', 'p.sourcing', 'p.metadata', 'p.purchases_count'])
            ->map(function ($p) {
                $series = (json_decode((string) $p->metadata, true)['created_by'] ?? null) === 'quick_series';
                $codes = $series ? DB::table('pack_campaigns as c')->join('pack_definitions as d', 'd.id', '=', 'c.pack_definition_id')->where('d.product_id', $p->id)
                    ->whereNull('c.deleted_at')->orderByDesc('c.created_at')->get(['c.public_code', 'c.status'])->map(fn ($c) => ['code' => $c->public_code, 'status' => $c->status])->all() : [];
                $price = DB::table('variant_prices as vp')->join('product_variants as v', 'v.id', '=', 'vp.variant_id')->where('v.product_id', $p->id)->min('vp.amount');

                // A draft that has never opened a series waits under Drafts, not here.
                if ($series && ! $codes && $p->status === 'draft') return null;

                return ['id' => $p->id, 'title' => $p->title, 'thumbnail' => $p->thumbnail, 'status' => $p->status, 'where' => $p->sourcing === Couriers::IMPORT ? 'import' : 'local',
                    'series' => $series, 'runs' => $codes, 'price' => $price !== null ? self::money((int) $price) : null, 'sold' => (int) $p->purchases_count,
                    'link' => $series ? (($codes[0]['code'] ?? null) ? '/shop/series/' . $codes[0]['code'] : null) : '/shop/' . $p->handle];
            })->filter()->values()->all();
        $sales = DB::table('affiliate_own_sales')->where('affiliate_id', $a->id)->orderByDesc('id')->limit(100)->get();
        $sum = fn (array $st) => (int) $sales->whereIn('status', $st)->sum('amount');

        return [
            'enabled' => $s['enabled'],
            // What pays for the AI helpers: free AI credit first, then store credit (while that is on).
            'ai' => ['price_cents' => $s['ai_cents'], 'price_label' => self::money($s['ai_cents']), 'credit_on' => (bool) $credit['enabled']]
                + (($me = $a->customer_id ? \App\Models\Customer::find($a->customer_id) : null)
                    ? (fn ($w) => ['balance' => $w['total'], 'balance_label' => $w['total_label'], 'free' => $w['free'], 'free_label' => $w['free_label'], 'paid_label' => $w['paid_label'], 'verify_for' => $w['verify_for']])(AiCredit::wallet($me))
                    : ['balance' => 0, 'balance_label' => self::money(0), 'free' => 0, 'free_label' => self::money(0), 'paid_label' => self::money(0), 'verify_for' => null]),
            'pieces' => $pieces,
            'drafts' => QuickDrafts::count($a->id),
            // Forward a supplier's post to the bot → a draft of their own piece.
            'telegram' => ['bot' => TelegramTell::bot(), 'linked' => DB::table('telegram_staff_chats')->where('affiliate_id', $a->id)->exists()],
            // …or to the shop's WhatsApp number, from a phone they linked. The number is theirs, shown back so they know which.
            'whatsapp' => ['on' => WhatsApp::configured(), 'linked' => ($wa = DB::table('whatsapp_staff_numbers')->where('affiliate_id', $a->id)->value('phone')) ? '+' . $wa : null],
            // To hand a piece over the affiliate has to reach the buyer: first name and phone, for a piece in
            // Zimbabwe, only until it is collected. Nothing else about the buyer is ever shown (privacy page §4).
            'sales' => $sales->map(fn ($x) => self::saleShape($x) + ['buyer' => $x->status === 'awaiting_collection' ? self::buyerOf($x->order_id) : null])->all(),
            'waiting' => ['collection' => self::money($sum(['awaiting_collection'])), 'collection_count' => $sales->where('status', 'awaiting_collection')->count(), 'series' => self::money($sum(['awaiting_fill']))],
            'issues' => DB::table('affiliate_issues')->where('affiliate_id', $a->id)->orderByDesc('id')->limit(50)->get()->map(fn ($i) => self::issueShape($i))->all(),
            'couriers' => Couriers::active()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()->all(),
        ];
    }

    // ─── The paid AI helpers ────────────────────────────────────────────

    /** Take one AI use from the affiliate's store credit. Returns the key to give it back with if the AI fails. */
    public static function chargeAi(Affiliate $a, string $what): string
    {
        $s = self::settings();
        $short = fn () => new NotEnoughCredit(AiCredit::shortWords($a->customer_id, $s['ai_cents'], 'each AI use') . ' You can still fill it in by hand.');
        if (! $a->customer_id) throw new NotEnoughCredit('The AI helpers need an account. Fill the form in by hand for now.');
        if (AiCredit::available($a->customer_id) < $s['ai_cents']) throw $short();
        $key = 'own-ai:' . Str::ulid();
        try {
            // Free AI credit first, store credit for the rest.
            AiCredit::pay($a->customer_id, $s['ai_cents'], 'affiliate_ai', $key, $what);
        } catch (\Throwable) {
            throw $short();
        }

        return $key;
    }

    public static function refundAi(Affiliate $a, string $key): void
    {
        AiCredit::giveBack($a->customer_id, $key, $key . ':refund', 'affiliate_ai_refund');
    }

    private static function tell(string $affiliateId, string $kind, string $title, ?string $body): void
    {
        $a = Affiliate::find($affiliateId);
        if ($a?->customer_id) Notifications::forCustomer($a->customer_id, $kind, $title, $body, "/affiliate/{$a->code}/dashboard");
    }
}
