<?php

namespace App\Services;

/**
 * How a paid order reaches its buyer inside Zimbabwe — the LAST step, after an
 * import has landed. Not to be confused with shipping (bringing a piece in from
 * the supplier), which is in the piece's price or paid on collection.
 *
 * Three ways, the owner's choice (Dec 2026):
 *   collect  they fetch it in Harare — free.
 *   harare   a motorbike brings it to their door in Harare — a flat fee, paid
 *            up front with the order (US$5; `DELIVERY_HARARE_FEE`).
 *   other    another town: nothing is charged now. Staff CALL to arrange it and
 *            agree the courier's cost, because it differs town by town — the
 *            order rings the admin bell so nobody is left waiting.
 *
 * The fee is part of what the order costs: it is added to `orders.total` and
 * kept on `orders.shipping_total`, a voucher or store credit can pay it, and a
 * refund of the order returns it. Bees are earned and spent on the goods only.
 */
class Delivery
{
    public const COLLECT = 'collect';
    public const HARARE = 'harare';
    public const OTHER = 'other';

    public static function harareFee(): int
    {
        return max(0, (int) round(((float) config('shipping.harare_delivery_fee', 5)) * 100));
    }

    /** What the checkout offers, in the order it shows them. */
    public static function options(): array
    {
        $fee = self::harareFee();
        $address = trim((string) (ShopInfo::all()['address'] ?? ''));

        return [
            ['id' => self::COLLECT, 'label' => 'Collect in Harare', 'fee' => 0, 'fee_label' => 'Free', 'needs' => [],
                'detail' => $address !== '' ? "From {$address} — we'll tell you the moment it is ready." : "We'll tell you the moment it is ready, and where to collect it."],
            ['id' => self::HARARE, 'label' => 'Deliver to my door in Harare', 'fee' => $fee, 'fee_label' => '$' . number_format($fee / 100, 2), 'needs' => ['address'],
                'detail' => 'By motorbike, as soon as your piece is ready. Paid now with your order.'],
            ['id' => self::OTHER, 'label' => 'Another town', 'fee' => 0, 'fee_label' => 'Arranged by phone', 'needs' => ['town'],
                'detail' => "Tell us the town and we'll call you to arrange delivery there. Its cost is agreed on that call — nothing is added now."],
        ];
    }

    /**
     * The choice as the order keeps it. An unknown or missing method is "collect":
     * the safe reading, since it charges nothing and promises nothing.
     *
     * @return array{method: string, label: string, fee: int, town: ?string}
     */
    public static function resolve(?string $method, ?string $town = null): array
    {
        $option = collect(self::options())->firstWhere('id', $method) ?? self::options()[0];
        $town = $option['id'] === self::OTHER ? (mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $town))), 0, 80) ?: null) : null;

        return ['method' => $option['id'], 'label' => $option['label'], 'fee' => (int) $option['fee'], 'town' => $town];
    }

    /**
     * The shipping the checkout adds for one bag line: the piece's own shipping
     * (QuickSeries::shippingShare) × the quantity — for an imported piece or a
     * series size only. Read from the PRODUCT on the server, never from the browser.
     */
    public static function lineShipping(?\App\Models\Product $product, $line): int
    {
        if (! $product) return 0;
        $series = (bool) (($line->metadata ?? [])['pack_slot_id'] ?? null);
        if (! $series && $product->sourcing !== Couriers::IMPORT) return 0;

        return (int) (\App\Services\QuickSeries::shippingShare($product) ?? 0) * max(1, (int) $line->quantity);
    }

    /** One line for a receipt, the admin and LUXE: "Delivery in Harare — $5.00". */
    public static function describe(?array $d): ?string
    {
        if (! $d || empty($d['method'])) return null;

        return match ($d['method']) {
            self::HARARE => 'Delivery to the door in Harare — $' . number_format(((int) ($d['fee'] ?? 0)) / 100, 2),
            self::OTHER  => 'Delivery to ' . ($d['town'] ?? 'another town') . ' — to be arranged by phone',
            default      => 'Collect in Harare',
        };
    }
}
