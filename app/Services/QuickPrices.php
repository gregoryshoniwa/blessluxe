<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantPrice;
use Illuminate\Support\Facades\DB;

/**
 * Change the markup on many pieces at once.
 *
 * A price here is always the same sum the Quick form uses, so the two can never
 * disagree: what the supplier is paid × (1 + %) + a fixed profit, to the cent,
 * and then the piece's shipping on top (untouched — shipping is passed on, not
 * marked up). Staff tick pieces, type a % and/or a fixed amount, see every old →
 * new price and the profit it leaves, and apply.
 *
 * WHAT APPLYING DOES, AND DOESN'T:
 *  - the new price is the NEXT buyer's. A size already paid keeps what it paid,
 *    and a size held in a bag keeps the price it was held at.
 *  - it needs to know the cost: a piece with no cost on record is listed but
 *    can't be re-priced here (there is nothing to mark up).
 *  - nothing runs by itself, and only the ticked rows change.
 */
class QuickPrices
{
    /** Every piece with a price, newest first, with what it costs, what it sells for and what that leaves. */
    public static function rows(): array
    {
        return Product::query()->whereIn('status', ['published', 'draft'])
            ->with(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd')])
            ->orderByDesc('created_at')->limit(500)->get()
            ->map(function (Product $p) {
                $price = (int) ($p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min() ?? 0);
                $cost = (int) ($p->variants->pluck('cost_price')->filter()->min() ?? 0);
                $shipping = (int) (QuickSeries::shippingShare($p) ?? 0);
                $quick = (array) (($p->metadata ?? [])['quick'] ?? []);
                $series = $p->isSeriesOnly();

                return [
                    'id' => (string) $p->id, 'title' => (string) $p->title, 'thumbnail' => $p->thumbnail, 'status' => $p->status,
                    'kind' => $series ? 'series' : 'single', 'sourcing' => $p->sourcing,
                    'open_series' => $series ? DB::table('pack_definitions as d')->join('pack_campaigns as c', 'c.pack_definition_id', '=', 'd.id')
                        ->where('d.product_id', $p->id)->where('c.status', 'open')->whereNull('c.deleted_at')->count() : 0,
                    'cost' => $cost, 'price' => $price, 'shipping' => $shipping,
                    'profit' => $cost > 0 ? $price - $shipping - $cost : null,
                    // The markup it was last given, when the form kept it.
                    'margin' => array_key_exists('margin', $quick) ? (int) $quick['margin'] : null,
                    'fixed' => array_key_exists('fixed', $quick) ? (float) $quick['fixed'] : null,
                ];
            })->filter(fn ($r) => $r['price'] > 0)->values()->all();
    }

    /**
     * Re-price one piece: cost × (1 + margin%) + fixed, plus the shipping already in it.
     *
     * @return array{id: string, title: string, was: int, now: int, profit: int}|null  null when it can't be priced
     */
    public static function apply(string $productId, int $margin, float $fixed): ?array
    {
        $product = Product::find($productId);
        if (! $product) return null;

        return DB::transaction(function () use ($product, $margin, $fixed) {
            $ids = ProductVariant::where('product_id', $product->id)->pluck('id');
            $cost = (int) (ProductVariant::whereIn('id', $ids)->whereNotNull('cost_price')->where('cost_price', '>', 0)->min('cost_price') ?? 0);
            $prices = VariantPrice::whereIn('variant_id', $ids)->where('currency_code', 'usd')->lockForUpdate()->get();
            if ($cost <= 0 || $prices->isEmpty()) return null;

            $shipping = (int) (QuickSeries::shippingShare($product) ?? 0);
            $now = QuickSeries::priceCents($cost / 100, $margin, $fixed) + $shipping;
            $was = (int) $prices->min('amount');
            VariantPrice::whereIn('id', $prices->pluck('id'))->update(['amount' => $now]);

            $meta = $product->metadata ?? [];
            $meta['quick'] = ['margin' => $margin, 'fixed' => round($fixed, 2)] + (array) ($meta['quick'] ?? []) + ['colour_mode' => null];
            $product->update(['metadata' => $meta]);

            return ['id' => (string) $product->id, 'title' => (string) $product->title, 'was' => $was, 'now' => $now, 'profit' => $now - $shipping - $cost];
        });
    }
}
