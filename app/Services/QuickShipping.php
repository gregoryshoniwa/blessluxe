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
 * and apply. The PRICE DOES NOT CHANGE: the piece's shipping is kept with it and
 * ADDED AT CHECKOUT. Repeatable (a new weight replaces the old), and a person
 * presses Apply — nothing here runs by itself.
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

    /** Pieces that DO have shipping added at checkout — to stop it, if it was a mistake. */
    public static function included(): array
    {
        return Product::query()->whereIn('status', ['published', 'draft'])
            ->with(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd')])
            ->orderByDesc('created_at')->limit(400)->get()
            ->filter(fn (Product $p) => QuickSeries::shippingShare($p))
            ->map(function (Product $p) {
                $price = (int) ($p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min() ?? 0);
                $shipping = (int) QuickSeries::shippingShare($p);
                $open = $p->isSeriesOnly() ? DB::table('pack_definitions as d')->join('pack_campaigns as c', 'c.pack_definition_id', '=', 'd.id')
                    ->where('d.product_id', $p->id)->where('c.status', 'open')->whereNull('c.deleted_at')->count() : 0;

                return [
                    'id' => (string) $p->id, 'title' => (string) $p->title, 'thumbnail' => $p->thumbnail, 'status' => $p->status,
                    'kind' => $p->isSeriesOnly() ? 'series' : 'single', 'open_series' => $open,
                    'price' => $price, 'shipping' => $shipping, 'at_checkout' => $price + $shipping,
                    'weight' => (float) ((($p->metadata ?? [])['quick'] ?? [])['weight'] ?? 0),
                ];
            })->values()->all();
    }

    /** Stop adding shipping at checkout for a piece: it says "shipping will be paid on collection" again. The price never moves. */
    public static function remove(string $productId): ?array
    {
        $product = Product::find($productId);
        $old = (int) (QuickSeries::shippingShare($product) ?? 0);
        if (! $product || $old <= 0) return null;
        $meta = $product->metadata ?? [];
        unset($meta['quick']['weight'], $meta['quick']['ship_rate'], $meta['quick']['shipping']);
        $product->update(['metadata' => $meta]);

        return ['id' => (string) $product->id, 'title' => (string) $product->title, 'shipping' => $old];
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
     * Give one piece its shipping: weight × the rate, ADDED AT CHECKOUT. The price
     * shown never moves. Returns the piece's price and its shipping, in cents.
     *
     * @return array{id: string, title: string, price: int, shipping: int}|null
     */
    public static function apply(string $productId, float $weight, float $rate): ?array
    {
        $product = Product::find($productId);
        if (! $product || $weight <= 0 || $rate <= 0) return null;
        $ids = ProductVariant::where('product_id', $product->id)->pluck('id');
        $price = (int) (VariantPrice::whereIn('variant_id', $ids)->where('currency_code', 'usd')->min('amount') ?? 0);
        if ($price <= 0) return null;

        $meta = $product->metadata ?? [];
        $quick = (array) ($meta['quick'] ?? []);
        // A piece from before the form kept its inputs is said as "cost + a fixed amount", which is what its price is.
        if (! array_key_exists('margin', $quick)) {
            $cost = (int) (ProductVariant::whereIn('id', $ids)->min('cost_price') ?? 0);
            $quick += ['margin' => 0, 'fixed' => $cost > 0 ? max(0, round(($price - $cost) / 100, 2)) : 0, 'colour_mode' => null];
        }
        $meta['quick'] = QuickSeries::shippingMeta(['weight' => $weight, 'ship_rate' => $rate]) + $quick;
        $product->update(['metadata' => $meta]);

        return ['id' => (string) $product->id, 'title' => (string) $product->title, 'price' => $price, 'shipping' => QuickSeries::shippingCents(['weight' => $weight, 'ship_rate' => $rate])];
    }
}
