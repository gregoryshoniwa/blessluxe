<?php

namespace App\Services;

use App\Enums\PieceStatus;
use App\Mail\SeriesReadyMail;
use App\Models\Affiliate;
use App\Models\Package;
use App\Models\PackageItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The hand-over desk: someone is standing there with a collection code — which piece is it?
 *
 * Two codes exist and this reads both:
 *   - a PARCEL code (`package_items.collection_pin`, six letters/digits): a piece that came in with a
 *     consignment and is at BLESSLUXE. Staff hand it over.
 *   - a BUYER'S REFERENCE (`affiliate_own_sales.collection_code`, six digits): an affiliate's own piece in
 *     Zimbabwe. The affiliate hands it over, and that is what makes the sale theirs.
 *
 * The desk always SHOWS the piece first (what, which size, for whom) and hands over on a second press —
 * so the wrong piece is never given because a code happened to match. A code is never listed or sent back:
 * it is only ever compared. Rules for the money stay where they were (`AffiliateOwn::claim`,
 * `PackForwarding::markCollected`).
 *
 * It also tells the buyer their code on WhatsApp and Telegram when a piece can be collected — the email
 * and the bell were already sent by `ShippingNotifier` / the receipt.
 */
class Collections
{
    /** A code as it is compared: capitals and digits only, however it was typed or read out. */
    public static function clean(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    // ─── Staff ──────────────────────────────────────────────────────────

    /** @return array{ok: bool, error?: string, item?: array} */
    public static function forStaff(string $code): array
    {
        $code = self::clean($code);
        if (strlen($code) !== 6) return ['ok' => false, 'error' => 'A collection code is six characters.'];

        if ($package = Package::where('collection_code', $code)->first()) return ['ok' => true, 'item' => self::order($package)];
        if ($item = PackageItem::where('collection_pin', $code)->first()) return ['ok' => true, 'item' => self::parcel($item)];

        if (ctype_digit($code)) {
            $sale = DB::table('affiliate_own_sales')->where('collection_code', $code)->whereIn('status', ['awaiting_collection', 'earned'])
                ->orderByRaw("status = 'awaiting_collection' desc")->orderByDesc('created_at')->first();
            if ($sale) return ['ok' => true, 'item' => self::own($sale, true)];
        }

        return ['ok' => false, 'error' => 'No piece has that code. Ask the customer to read it again from their order or their message.'];
    }

    /** Staff hand a piece over. The code is compared again here — the first look proves nothing by itself. */
    public static function staffHandOver(string $kind, string $id, string $code, string $adminId): array
    {
        $code = self::clean($code);
        if ($kind === 'own') {
            $sale = DB::table('affiliate_own_sales')->where('id', $id)->first();
            $a = $sale ? Affiliate::find($sale->affiliate_id) : null;
            if (! $a || ! hash_equals((string) $sale->collection_code, $code)) return ['ok' => false, 'error' => 'That code does not match this piece.'];
            $r = AffiliateOwn::claim($a, $code);

            return $r['ok'] ? ['ok' => true, 'item' => self::own(DB::table('affiliate_own_sales')->where('id', $id)->first(), true)] : $r;
        }

        if ($kind === 'order') return self::orderHandOver($id, $code, $adminId);

        $item = PackageItem::find($id);
        if (! $item) return ['ok' => false, 'error' => 'That piece is no longer there.'];
        if ($why = self::parcelProblem($item)) return ['ok' => false, 'error' => $why];
        try {
            if (! PackForwarding::verifyCollectionPin($item, $code)) return ['ok' => false, 'error' => 'That code does not match this piece.'];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        // Claimed in one statement, so two presses hand it over once.
        $n = PackageItem::where('id', $item->id)->whereIn('status', [PieceStatus::AtAdmin->value, PieceStatus::ReadyForCollection->value])->update(['status' => PieceStatus::Collected->value]);
        if (! $n) return ['ok' => false, 'error' => 'That piece was just handed over.'];
        PackForwarding::markCollected($item->fresh(), 'user:' . $adminId);

        return ['ok' => true, 'item' => self::parcel($item->fresh())];
    }

    /** A whole order handed to the buyer who came for it. Claimed in one statement, so two presses hand it over once. */
    private static function orderHandOver(string $id, string $code, string $adminId): array
    {
        $package = Package::find($id);
        if (! $package || ! $package->collection_code) return ['ok' => false, 'error' => 'That order is no longer there.'];
        if ($why = self::orderProblem($package)) return ['ok' => false, 'error' => $why];
        if ($package->collection_attempts >= 10) return ['ok' => false, 'error' => 'Too many incorrect attempts. An administrator must release this order.'];
        if (! hash_equals((string) $package->collection_code, $code)) {
            $package->increment('collection_attempts');

            return ['ok' => false, 'error' => 'That code does not match this order.'];
        }
        $n = Package::where('id', $package->id)->whereNull('collected_at')->update(['collected_at' => now(), 'collected_by' => 'user:' . $adminId]);
        if (! $n) return ['ok' => false, 'error' => 'That order was just handed over.'];
        // The parcel's own record follows — quietly: the buyer is standing there, they need no "delivered" email.
        Shipping::recordEvent($package->fresh(), 'delivered', null, 'Collected by the buyer — collection code checked.', 'user:' . $adminId, silent: true);

        return ['ok' => true, 'item' => self::order($package->fresh())];
    }

    /**
     * Staff say an order is packed and waiting: the buyer is told, with their code, on every channel they
     * use — email, the bell, WhatsApp, Telegram. Once.
     */
    public static function markReady(string $packageId): array
    {
        $package = Package::find($packageId);
        if (! $package || ! $package->collection_code) return ['ok' => false, 'error' => 'That order is no longer there.'];
        if ($why = self::orderProblem($package)) return ['ok' => false, 'error' => $why];
        $n = Package::where('id', $package->id)->whereNull('collection_ready_at')->update(['collection_ready_at' => now()]);
        if ($n) self::tellOrder($package->fresh());

        return ['ok' => true];
    }

    /**
     * The code for an order the buyer collects — made once, when its parcel is. Not for an order being
     * delivered, and not for a parcel of nothing but an affiliate's own pieces (those have the affiliate's
     * reference, and the affiliate hands them over).
     */
    public static function ensureOrderCode(Package $package, object $order): ?string
    {
        if ($package->collection_code) return $package->collection_code;
        if ($package->is_pack || (((array) ($order->metadata ?? []))['delivery']['method'] ?? Delivery::COLLECT) !== Delivery::COLLECT) return null;
        if (! self::shopPieces($package)->count()) return null;

        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O/I/1 — it is read aloud and typed from a phone
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            // Never all digits: that is what an affiliate's reference looks like.
        } while (ctype_digit($code) || Package::where('collection_code', $code)->exists() || PackageItem::where('collection_pin', $code)->exists());
        $package->update(['collection_code' => $code]);

        return $code;
    }

    /** For the buyer's own order page and receipt: their code and whether the order is waiting for them. Never for anyone else. */
    public static function forBuyer(string $orderId): ?array
    {
        $p = Package::where('order_id', $orderId)->where('is_pack', false)->whereNotNull('collection_code')->first();
        if (! $p || self::orderProblem($p) === 'This order was cancelled or returned. Do not hand it over.') return null;

        return ['code' => $p->collection_code, 'ready' => (bool) $p->collection_ready_at, 'collected' => (bool) $p->collected_at, 'where' => self::where('Ask us')];
    }

    /** The pieces of a parcel that BLESSLUXE itself hands over. */
    private static function shopPieces(Package $package)
    {
        $own = DB::table('products')->whereIn('id', $package->items()->pluck('product_id')->filter()->all())->whereNotNull('owner_affiliate_id')->pluck('id')->all();

        return $package->items()->get()->reject(fn ($i) => in_array($i->product_id, $own, true) || $i->status === PieceStatus::Cancelled->value)->values();
    }

    private static function orderProblem(Package $package): ?string
    {
        if ($package->collected_at) return 'This order was already handed over.';
        $paid = $package->order_id ? DB::table('orders')->where('id', $package->order_id)->first(['status', 'payment_status']) : null;
        if (in_array($package->status, ['cancelled', 'returned'], true) || ! $paid || $paid->payment_status !== 'paid' || in_array($paid->status, ['refunded', 'cancelled'], true)) {
            return 'This order was cancelled or returned. Do not hand it over.';
        }

        return null;
    }

    private static function order(Package $package): array
    {
        $order = DB::table('orders')->where('id', $package->order_id)->first(['order_number', 'metadata', 'customer_id', 'shipping_address']);
        $why = self::orderProblem($package);
        $pieces = self::shopPieces($package)->map(function ($i) {
            $variant = $i->variant_id ? DB::table('product_variants')->where('id', $i->variant_id)->first(['title', 'metadata']) : null;

            return ['title' => $i->product_title, 'size' => $i->variant_title ?: $variant?->title,
                'colour' => $variant ? ((json_decode((string) $variant->metadata, true) ?: [])['colour'] ?? null) : null,
                'quantity' => (int) $i->quantity, 'photo' => $i->thumbnail ?: ($i->product_id ? DB::table('products')->where('id', $i->product_id)->value('thumbnail') : null)];
        })->all();
        $count = array_sum(array_column($pieces, 'quantity'));

        return [
            'kind' => 'order', 'id' => $package->id,
            'title' => 'Order ' . ($order?->order_number ?? ''),
            'size' => null, 'colour' => null, 'quantity' => 1,
            'photo' => $pieces[0]['photo'] ?? null,
            'pieces' => $pieces, 'piece_count' => $count,
            'reference' => $package->package_code,
            'series' => null,
            'order' => $order?->order_number,
            'buyer' => self::buyer($order, null, true),
            'state' => $why === null ? 'waiting' : ($package->collected_at ? 'collected' : 'blocked'),
            'note' => $why ?? ($package->collection_ready_at ? null : 'The customer has not been told this order is ready yet. Hand it over only if it is packed and complete.'),
            'ready' => (bool) $package->collection_ready_at,
            'wants_delivery' => false,
            'collected_at' => $package->collected_at?->toIso8601String(),
            'since' => ($package->collection_ready_at ?: $package->created_at)?->toIso8601String(),
            'seller' => null,
        ];
    }

    /** Paid orders that will be collected and were made before codes existed get theirs the first time the desk opens. */
    private static function backfill(): void
    {
        $packages = Package::where('is_pack', false)->whereNull('collection_code')->whereNull('collected_at')->whereNotNull('order_id')
            ->whereNotIn('status', ['delivered', 'cancelled', 'returned', 'shipped', 'in_transit', 'out_for_delivery'])->orderByDesc('created_at')->limit(60)->get();
        foreach ($packages as $p) {
            $o = \App\Models\Order::find($p->order_id);
            if ($o && $o->payment_status === 'paid' && ! in_array($o->status, ['refunded', 'cancelled'], true)) self::ensureOrderCode($p, $o);
        }
    }

    /** What is at BLESSLUXE waiting for its buyer, and the last few that went. Never a code. */
    public static function staffDesk(): array
    {
        self::backfill();
        $open = fn () => Package::where('is_pack', false)->whereNotNull('collection_code')->whereNull('collected_at')->whereNotIn('status', ['cancelled', 'returned', 'delivered'])
            ->whereIn('order_id', DB::table('orders')->where('payment_status', 'paid')->whereNotIn('status', ['refunded', 'cancelled'])->select('id'));
        $prepare = $open()->whereNull('collection_ready_at')->orderBy('created_at')->limit(100)->get()->map(fn ($p) => self::order($p))->all();
        $readyOrders = $open()->whereNotNull('collection_ready_at')->orderBy('collection_ready_at')->limit(100)->get()->map(fn ($p) => self::order($p))->all();
        $doneOrders = Package::whereNotNull('collected_at')->orderByDesc('collected_at')->limit(10)->get()->map(fn ($p) => self::order($p))->all();

        $waiting = PackageItem::whereIn('status', [PieceStatus::AtAdmin->value, PieceStatus::ReadyForCollection->value])->whereNotNull('collection_pin')->orderBy('updated_at')->limit(100)->get();
        $recent = PackageItem::where('status', PieceStatus::Collected->value)->orderByDesc('claimed_at')->limit(10)->get();
        $ownWaiting = DB::table('affiliate_own_sales')->where('status', 'awaiting_collection')->count();

        return [
            'to_prepare' => $prepare,
            'waiting' => array_merge($readyOrders, $waiting->map(fn ($i) => self::parcel($i))->all()),
            'waiting_count' => $open()->whereNotNull('collection_ready_at')->count() + PackageItem::whereIn('status', [PieceStatus::AtAdmin->value, PieceStatus::ReadyForCollection->value])->whereNotNull('collection_pin')->count(),
            'recent' => collect($doneOrders)->merge($recent->map(fn ($i) => self::parcel($i)))->sortByDesc('collected_at')->take(10)->values()->all(),
            'with_affiliates' => $ownWaiting,
            'point' => self::where(),
        ];
    }

    // ─── An affiliate ───────────────────────────────────────────────────

    /** @return array{ok: bool, error?: string, item?: array} */
    public static function forAffiliate(Affiliate $a, string $code): array
    {
        $r = AffiliateOwn::lookUp($a, $code);

        return $r['ok'] ? ['ok' => true, 'item' => self::own($r['row'], false)] : $r;
    }

    public static function affiliateHandOver(Affiliate $a, string $code): array
    {
        $r = AffiliateOwn::claim($a, $code);
        if (! $r['ok']) return $r;

        return ['ok' => true, 'item' => self::own(DB::table('affiliate_own_sales')->where('id', $r['sale']['id'])->first(), false)];
    }

    public static function affiliateDesk(Affiliate $a): array
    {
        $rows = DB::table('affiliate_own_sales')->where('affiliate_id', $a->id);

        return [
            'waiting' => (clone $rows)->where('status', 'awaiting_collection')->orderBy('created_at')->limit(100)->get()->map(fn ($s) => self::own($s, false))->all(),
            'waiting_count' => (clone $rows)->where('status', 'awaiting_collection')->count(),
            'recent' => (clone $rows)->where('status', 'earned')->whereNotNull('collected_at')->orderByDesc('collected_at')->limit(10)->get()->map(fn ($s) => self::own($s, false))->all(),
        ];
    }

    // ─── What the desk shows ────────────────────────────────────────────

    private static function parcelProblem(PackageItem $item): ?string
    {
        return match ($item->status) {
            PieceStatus::AtAdmin->value, PieceStatus::ReadyForCollection->value => null,
            PieceStatus::Collected->value => 'This piece was already handed over.',
            PieceStatus::Cancelled->value => 'This piece was cancelled. Do not hand it over.',
            PieceStatus::Forwarding->value, PieceStatus::Forwarded->value, PieceStatus::AwaitingForwardPayment->value => 'The buyer asked for this piece to be sent to them, not collected.',
            default => 'This piece has not arrived at BLESSLUXE yet.',
        };
    }

    private static function parcel(PackageItem $item): array
    {
        $slot = $item->pack_slot_id ? DB::table('pack_slots')->where('id', $item->pack_slot_id)->first() : null;
        $line = $item->order_line_id ? DB::table('order_line_items')->where('id', $item->order_line_id)->first(['order_id', 'thumbnail', 'variant_title']) : null;
        $orderId = $slot?->order_id ?: $line?->order_id ?: DB::table('packages')->where('id', $item->package_id)->value('order_id');
        $order = $orderId ? DB::table('orders')->where('id', $orderId)->first(['order_number', 'metadata', 'customer_id', 'shipping_address']) : null;
        $campaign = $slot ? DB::table('pack_campaigns')->where('id', $slot->pack_campaign_id)->first(['title', 'public_code']) : null;
        $variant = $item->variant_id ? DB::table('product_variants')->where('id', $item->variant_id)->first(['title', 'metadata']) : null;
        $why = self::parcelProblem($item);

        return [
            'kind' => 'parcel', 'id' => $item->id,
            'title' => $item->product_title,
            'size' => $slot?->size_label ?: ($item->variant_title ?: $variant?->title),
            'colour' => $variant ? ((json_decode((string) $variant->metadata, true) ?: [])['colour'] ?? null) : null,
            'quantity' => (int) $item->quantity,
            'photo' => $line?->thumbnail ?: ($item->product_id ? DB::table('products')->where('id', $item->product_id)->value('thumbnail') : null),
            'reference' => $item->sub_code,
            'series' => $campaign?->title,
            'order' => $order?->order_number,
            'buyer' => self::buyer($order, $slot, true),
            'state' => $why === null ? 'waiting' : ($item->status === PieceStatus::Collected->value ? 'collected' : 'blocked'),
            'note' => $why,
            'wants_delivery' => $slot && ($slot->delivery_preference ?? null) === PackForwarding::PREF_FORWARD,
            'collected_at' => $item->status === PieceStatus::Collected->value ? $item->claimed_at?->toIso8601String() : null,
            'since' => $item->updated_at?->toIso8601String(),
            'seller' => null,
        ];
    }

    private static function own(object $s, bool $staff): array
    {
        $line = DB::table('order_line_items')->where('id', $s->line_item_id)->first(['thumbnail', 'variant_title', 'variant_id']);
        $order = DB::table('orders')->where('id', $s->order_id)->first(['order_number', 'metadata', 'customer_id', 'shipping_address']);
        $variant = $line?->variant_id ? DB::table('product_variants')->where('id', $line->variant_id)->first(['title', 'metadata']) : null;
        $waiting = $s->status === 'awaiting_collection';
        $note = match (true) {
            $waiting && $s->held => 'There is an open issue on this sale. It can be handed over once it is closed.',
            ! $waiting => 'This piece was already handed over.',
            default => null,
        };

        return [
            'kind' => 'own', 'id' => $s->id,
            'title' => $s->title,
            'size' => $line?->variant_title ?: $variant?->title,
            'colour' => $variant ? ((json_decode((string) $variant->metadata, true) ?: [])['colour'] ?? null) : null,
            'quantity' => (int) $s->quantity,
            'photo' => $line?->thumbnail ?: DB::table('products')->where('id', $s->product_id)->value('thumbnail'),
            'reference' => null,
            'series' => $s->pack_campaign_id ? DB::table('pack_campaigns')->where('id', $s->pack_campaign_id)->value('title') : null,
            'order' => $order?->order_number,
            // An affiliate is shown the buyer's first name and phone only while the hand-over is still to happen (privacy page §4).
            'buyer' => $staff || $waiting ? self::buyer($order, null, $staff) : null,
            'state' => $note === null ? 'waiting' : ($waiting ? 'blocked' : 'collected'),
            'note' => $note,
            'wants_delivery' => false,
            'collected_at' => $s->collected_at ? Carbon::parse($s->collected_at)->toIso8601String() : null,
            'since' => Carbon::parse($s->created_at)->toIso8601String(),
            'amount' => AffiliateOwn::money((int) $s->amount),
            'seller' => $staff ? (Affiliate::where('id', $s->affiliate_id)->value('code')) : null,
        ];
    }

    /** @return array{name: ?string, phone: ?string}|null  — staff get the name as given, an affiliate the first name only. */
    private static function buyer(?object $order, ?object $slot, bool $staff): ?array
    {
        if (! $order && ! $slot) return null;
        $contact = $order ? (json_decode((string) $order->metadata, true)['contact'] ?? []) : [];
        $addr = $order ? (json_decode((string) $order->shipping_address, true) ?: []) : [];
        $c = $order?->customer_id ? DB::table('customers')->where('id', $order->customer_id)->first(['first_name', 'last_name', 'phone']) : null;
        $name = trim((string) ($contact['name'] ?? $slot?->holder_name ?? trim(($addr['first_name'] ?? '') . ' ' . ($addr['last_name'] ?? '')) ?: trim(($c?->first_name ?? '') . ' ' . ($c?->last_name ?? ''))));
        if (! $staff && $name !== '') $name = explode(' ', $name)[0];

        return ['name' => $name !== '' ? $name : null, 'phone' => ($contact['phone'] ?? $slot?->holder_phone ?? $addr['phone'] ?? $c?->phone ?? null) ?: null];
    }

    // ─── Telling the buyer their code ───────────────────────────────────

    /** Where a piece at BLESSLUXE is collected, as one sentence — from the fulfilment settings staff keep. */
    public static function where(string $else = 'Reply to this message'): string
    {
        $s = Fulfilment::settings();
        if (! ($s['collection_point'] ?? null)) return $else . ' and we will tell you where to collect it.';

        return 'Collect it from ' . rtrim((string) $s['collection_point'], '. ') . (($s['collection_hours'] ?? null) ? ' (' . rtrim((string) $s['collection_hours'], '. ') . ')' : '') . '.';
    }

    /**
     * A consignment arrived: one buyer's pieces are at BLESSLUXE. Their code(s) on WhatsApp (where allowed)
     * and Telegram (if they linked a chat) — the email and the bell are `ShippingNotifier`'s. Once per order per parcel.
     * @param  array{order_number: string, customer_id: ?string, pieces: array}  $recipient
     */
    public static function tellParcel(Package $package, array $recipient): void
    {
        $codes = implode(', ', array_filter(array_map(fn ($p) => $p->collection_pin, $recipient['pieces'])));
        if ($codes === '') return;
        $order = DB::table('orders')->where('order_number', $recipient['order_number'])->first(['id', 'order_number', 'metadata', 'customer_id']);
        if (! $order) return;
        $slot = ($sid = $recipient['pieces'][0]->pack_slot_id ?? null) ? DB::table('pack_slots')->where('id', $sid)->first(['customer_id', 'holder_token', 'holder_name', 'holder_phone']) : null;
        $contact = json_decode((string) $order->metadata, true)['contact'] ?? [];

        self::send($contact['phone'] ?? $slot?->holder_phone, (string) ($contact['name'] ?? $slot?->holder_name ?? ''), $order, $codes, self::where(),
            $order->customer_id ?: $slot?->customer_id, $slot?->holder_token, 'ready-' . $package->id . '-' . $order->id);
    }

    /**
     * An affiliate's own piece in Zimbabwe can be handed over: the buyer's reference on WhatsApp and Telegram.
     * `$email` too when the code is news (a series that just filled) — a piece bought singly has it on its receipt.
     */
    public static function tellOwn(string $saleId, bool $email = false): void
    {
        $s = DB::table('affiliate_own_sales')->where('id', $saleId)->where('status', 'awaiting_collection')->first();
        if (! $s || ! $s->collection_code) return;
        $order = DB::table('orders')->where('id', $s->order_id)->first(['id', 'order_number', 'metadata', 'customer_id', 'email']);
        if (! $order) return;
        $contact = json_decode((string) $order->metadata, true)['contact'] ?? [];
        $phone = $contact['phone'] ?? ($order->customer_id ? DB::table('customers')->where('id', $order->customer_id)->value('phone') : null);
        $name = (string) ($contact['name'] ?? ($order->customer_id ? DB::table('customers')->where('id', $order->customer_id)->value('first_name') : ''));
        $where = 'You will be contacted to arrange the hand-over.';

        self::send($phone, $name, $order, (string) $s->collection_code, $where, $order->customer_id, null, 'own-ready-' . $s->id);
        if ($email && $order->email) {
            try {
                Mail::to($order->email)->send(new SeriesReadyMail($s->title, '', '', url($order->customer_id ? '/account/orders/' . $order->order_number : '/track'), WhatsApp::firstName($name),
                    "Your order {$order->order_number} is ready to collect", "{$s->title} is ready. Your collection reference is {$s->collection_code}. {$where} Give this reference only when the piece is in your hands.", 'See my order'));
            } catch (\Throwable $e) {
                Log::warning('[collections] could not email a reference', ['sale' => $s->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** An order is packed and waiting: its code by email and the bell, and on WhatsApp and Telegram for whoever asked. */
    public static function tellOrder(Package $package): void
    {
        $order = DB::table('orders')->where('id', $package->order_id)->first(['id', 'order_number', 'metadata', 'customer_id', 'email']);
        if (! $order || ! $package->collection_code) return;
        $contact = json_decode((string) $order->metadata, true)['contact'] ?? [];
        $c = $order->customer_id ? DB::table('customers')->where('id', $order->customer_id)->first(['first_name', 'phone']) : null;
        $name = (string) ($contact['name'] ?? $c?->first_name ?? '');
        $where = self::where('Reply to this email');
        $warn = 'Give this code only when your order is in your hands.';
        try {
            if ($order->email) Mail::to($order->email)->send(new SeriesReadyMail('Order ' . $order->order_number, '', '', url($order->customer_id ? '/account/orders/' . $order->order_number : '/track'), WhatsApp::firstName($name),
                "Your order {$order->order_number} is ready to collect", "Your order is packed and waiting for you. Your collection code is {$package->collection_code}. {$where} {$warn}", 'See my order'));
            if ($order->customer_id) Notifications::forCustomer($order->customer_id, 'order_ready', "Order {$order->order_number} is ready to collect",
                "Your collection code is {$package->collection_code}. " . self::where('Message us'), '/account/orders/' . $order->order_number);
        } catch (\Throwable $e) {
            Log::warning('[collections] could not email an order\'s code', ['order' => $order->order_number, 'error' => $e->getMessage()]);
        }
        self::send($contact['phone'] ?? $c?->phone, $name, $order, (string) $package->collection_code, self::where(), $order->customer_id, null, 'order-ready-' . $package->id);
    }

    private static function send(?string $phone, string $name, object $order, string $codes, string $where, ?string $customerId, ?string $holderToken, string $idem): void
    {
        $first = WhatsApp::firstName($name);
        $warn = 'Give this code only when the piece is in your hands.';
        $link = url($order->customer_id ? '/account/orders/' . $order->order_number : '/track');
        try {
            TelegramTell::note($customerId, $holderToken, 'ready',
                '<b>Your order ' . e($order->order_number) . ' is ready to collect</b>' . "\n\nCollection code: <code>" . e($codes) . "</code>\n\n" . e($where) . "\n\n" . e($warn),
                'See my order', $link, $idem);
            // The TEMPLATE carries no code: Meta files any template with one as "Authentication" (a fixed one-time-password
            // format that can't hold an order or an address) and rejects it as Utility. It says where the code is instead;
            // the free text sent inside the 24-hour window still has the code itself.
            // …and its last blank is only the PLACE, inside a sentence of the template's own ("ready for pickup at {{3}}"):
            // a blank that is a whole paragraph by itself is another thing Meta's checker refuses.
            $place = str_starts_with($where, 'Collect it from ') ? rtrim(substr($where, 16), '.') : 'a place we will arrange with you';
            if ($phone) WhatsApp::tell($phone, 'order_ready', [$first, (string) $order->order_number, $place],
                "Hi {$first}, your order {$order->order_number} is ready to collect.\n\nYour collection code: *{$codes}*\n\n{$where}\n\n{$warn}", $idem);
        } catch (\Throwable $e) {
            Log::warning('[collections] could not tell a buyer their code', ['order' => $order->order_number, 'error' => $e->getMessage()]);
        }
    }
}
