<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Shipping moves OUT of the price and onto the checkout (the owner's decision,
 * Dec 2026: "let the low price get people to the checkout page").
 *
 * For one day, a piece given a weight had its shipping ADDED TO ITS PRICE
 * (`metadata.quick.shipping`, in cents). From now on the price shown is the
 * piece's own and that same shipping is added at checkout. So every such piece's
 * price comes down by exactly its shipping — otherwise a buyer would pay it twice.
 *
 * Also corrected: unpaid bag lines holding those pieces at the old price (each
 * line's unit_price), for the same reason. Paid orders are history and are left
 * exactly as they were.
 *
 * Runs once (migrations do). Each piece is marked `quick.shipping_at_checkout`
 * as it is corrected, so even a second run would change nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $products = DB::table('products')->whereNotNull('metadata')->get(['id', 'metadata']);
        foreach ($products as $p) {
            $meta = json_decode((string) $p->metadata, true);
            $shipping = (int) ($meta['quick']['shipping'] ?? 0);
            if ($shipping <= 0 || ! empty($meta['quick']['shipping_at_checkout'])) continue;

            DB::transaction(function () use ($p, $meta, $shipping) {
                $variantIds = DB::table('product_variants')->where('product_id', $p->id)->pluck('id');
                foreach (DB::table('variant_prices')->whereIn('variant_id', $variantIds)->where('currency_code', 'usd')->get(['id', 'amount']) as $price) {
                    DB::table('variant_prices')->where('id', $price->id)->update(['amount' => max(0, (int) $price->amount - $shipping)]);
                }
                // Bags not yet paid for: the line's price was taken from the old price.
                $paidCarts = DB::table('orders')->whereNotNull('cart_id')->pluck('cart_id');
                foreach (DB::table('cart_line_items')->whereIn('variant_id', $variantIds)->whereNotIn('cart_id', $paidCarts)->get(['id', 'unit_price']) as $line) {
                    if ((int) $line->unit_price >= $shipping) DB::table('cart_line_items')->where('id', $line->id)->update(['unit_price' => (int) $line->unit_price - $shipping]);
                }
                $meta['quick']['shipping_at_checkout'] = true;
                DB::table('products')->where('id', $p->id)->update(['metadata' => json_encode($meta), 'updated_at' => now()]);
            });
        }
    }

    public function down(): void
    {
        // Not reversed: putting shipping back into prices would charge it twice at checkout.
    }
};
