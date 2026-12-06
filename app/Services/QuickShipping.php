<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantPrice;
use Illuminate\Support\Facades\DB;

/**
 * Shipping for the pieces listed BEFORE shipping went into the price.
 *
 * Those pieces have no weight, so their pages say "shipping will be paid on
 * collection". This lets staff put it right in one sitting: list every imported
 * piece without a weight, have AI estimate each (a guide — staff correct it),
 * and apply, which adds weight × the rate to that piece's price.
 *
 * WHAT APPLYING DOES, AND DOESN'T:
 *  - it RAISES THE PRICE of that piece by its shipping, for the NEXT buyer. A
 *    size already paid keeps what it paid, and a size sitting in someone's bag
 *    keeps the price it was held at (both are stored on their own lines).
 *  - it is repeatable: a piece that already has shipping has the old amount
 *    taken off before the new one goes on, so correcting a weight never stacks.
 *  - it never happens by itself. Nothing here runs on a schedule; a person
 *    presses Apply after seeing every old → new price.
 */
class QuickShipping
{
    /** Imported pieces with no shipping in their price yet — series pieces, their single-sale twins, and import products. */
    public static function missing(): array
    {
        return Product::query()->where('sourcing', Couriers::IMPORT)->whereIn('status', ['published', 'draft'])
            ->with(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd')])
            ->orderByDesc('created_at')->limit(400)->get()
            ->filter(fn (Product $p) => ! QuickSeries::shippingShare($p))
            ->map(function (Product $p) {
                $price = (int) ($p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min() ?? 0);
                $open = $p->isSeriesOnly() ? DB::table('pack_definitions as d')->join('pack_campaigns as c', 'c.pack_definition_id', '=', 'd.id')
                    ->where('d.product_id', $p->id)->where('c.status', 'open')->whereNull('c.deleted_at')->count() : 0;

                return [
                    'id' => (string) $p->id, 'title' => (string) $p->title, 'thumbnail' => $p->thumbnail, 'status' => $p->status,
                    'kind' => $p->isSeriesOnly() ? 'series' : 'single', 'open_series' => $open,
                    'price' => $price, 'description' => (string) ($p->description ?? ''),
                ];
            })->filter(fn ($r) => $r['price'] > 0)->values()->all();
    }

    /** AI's rough weight for each piece asked about. One call each; a failure leaves that piece without one. */
    public static function estimate(array $ids): array
    {
        $out = [];
        $cost = 0.0;
        foreach (Product::whereIn('id', array_slice($ids, 0, 15))->get() as $p) {
            try {
                $r = QuickSeries::estimateWeight((string) $p->title, $p->description);
                $out[(string) $p->id] = ['weight' => $r['weight'], 'why' => $r['why']];
                $cost += $r['ai_cost'];
            } catch (\Throwable $e) {
                $out[(string) $p->id] = ['weight' => null, 'why' => 'No estimate — type the weight in.'];
            }
        }

        return ['estimates' => $out, 'ai_cost' => round($cost, 5)];
    }

    /**
     * Put shipping into one piece's price: every size, every colour. Returns the
     * old and new lowest price in cents, or null when the piece isn't there.
     *
     * @return array{id: string, title: string, was: int, now: int, shipping: int}|null
     */
    public static function apply(string $productId, float $weight, float $rate): ?array
    {
        $product = Product::find($productId);
        if (! $product || $weight <= 0 || $rate <= 0) return null;
        $new = QuickSeries::shippingCents(['weight' => $weight, 'ship_rate' => $rate]);

        return DB::transaction(function () use ($product, $weight, $rate, $new) {
            $meta = $product->metadata ?? [];
            $old = (int) ($meta['quick']['shipping'] ?? 0);
            $ids = ProductVariant::where('product_id', $product->id)->pluck('id');
            $prices = VariantPrice::whereIn('variant_id', $ids)->where('currency_code', 'usd')->lockForUpdate()->get();
            if ($prices->isEmpty()) return null;
            $was = (int) $prices->min('amount');
            foreach ($prices as $price) $price->update(['amount' => max(0, (int) $price->amount - $old + $new)]);

            // What "Edit" will show next time. A piece from before the form kept its inputs
            // is said as "cost + a fixed amount", which is what its price was.
            $cost = (int) (ProductVariant::whereIn('id', $ids)->min('cost_price') ?? 0);
            $quick = (array) ($meta['quick'] ?? []);
            if (! array_key_exists('margin', $quick)) {
                $quick['margin'] = 0;
                $quick['fixed'] = $cost > 0 ? max(0, round(($was - $old - $cost) / 100, 2)) : 0;
                $quick['colour_mode'] = $quick['colour_mode'] ?? null;
            }
            $meta['quick'] = QuickSeries::shippingMeta(['weight' => $weight, 'ship_rate' => $rate]) + $quick;
            $product->update(['metadata' => $meta]);

            return ['id' => (string) $product->id, 'title' => (string) $product->title, 'was' => $was, 'now' => $was - $old + $new, 'shipping' => $new];
        });
    }
}
