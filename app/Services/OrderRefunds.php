<?php

namespace App\Services;

use App\Enums\PieceStatus;
use App\Models\Affiliate;
use App\Models\AffiliateSale;
use App\Models\Order;
use App\Models\Package;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

/**
 * Refund orchestration. We don't auto-call the Paynow refund API yet —
 * the admin still has to push the money back through the Paynow dashboard.
 * What this DOES do, atomically, when an order is refunded:
 *
 *   1. Restock variants we'd decremented at order time
 *   2. Credit Bees back to the customer if they redeemed any
 *   3. Cancel any AffiliateSale for the order + reverse the affiliate's
 *      total_earnings (preventing payout of a refunded sale)
 *   4. Cancel the package + record a "cancelled" event on the timeline
 *   5. Flip the order itself to status=refunded, payment_status=refunded
 *
 * Idempotent — calling twice on the same order is a no-op the second time.
 */
class OrderRefunds
{
    /**
     * @return array{
     *   order_id: string,
     *   restocked: array<string,int>,
     *   blits_refunded: int,
     *   affiliate_reversed: int,
     *   already_refunded: bool,
     * }
     */
    public static function refund(Order $order, ?string $reason = null, bool $void = false, ?string $by = null): array
    {
        if (in_array($order->status, ['refunded', 'cancelled'], true)) {
            return [
                'order_id'          => $order->id,
                'restocked'         => [],
                'blits_refunded'    => 0,
                'affiliate_reversed'=> 0,
                'already_refunded'  => true,
            ];
        }

        return DB::transaction(function () use ($order, $reason, $void, $by) {
            $word = $void ? 'Cancelled' : 'Refund';
            $restocked = [];
            $beesRefunded = 0;
            $affReversed = 0;

            // 1. Restock inventory-managed variants line-by-line.
            foreach ($order->lineItems as $line) {
                // A refunded sale is not a sale: take it back off the card's count.
                if ($line->product_id) {
                    DB::table('products')->where('id', $line->product_id)->update([
                        // Never below zero — an order refunded after a manual reset would underflow.
                        'purchases_count' => DB::raw('CASE WHEN purchases_count > ' . (int) $line->quantity . ' THEN purchases_count - ' . (int) $line->quantity . ' ELSE 0 END'),
                    ]);
                }

                $variant = ProductVariant::find($line->variant_id);
                if (! $variant || ! $variant->manage_inventory) continue;
                ProductVariant::where('id', $variant->id)->update([
                    'inventory_quantity' => DB::raw('inventory_quantity + ' . (int) $line->quantity),
                    'updated_at'         => now(),
                ]);
                $restocked[$variant->id] = ($restocked[$variant->id] ?? 0) + (int) $line->quantity;
                // Record the movement so the audit trail explains why stock went up.
                DB::table('inventory_movements')->insert([
                    'id'         => 'inv_' . \Illuminate\Support\Str::random(16),
                    'variant_id' => $variant->id,
                    'delta'      => (int) $line->quantity,
                    'reason'     => 'return',
                    'reference'  => $order->id,
                    'notes'      => $reason ? "{$word}: {$reason}" : $word,
                    'created_by' => 'system',
                    'created_at' => now(),
                ]);
            }

            // 2. Refund Bees if any were debited at checkout.
            $beesDebited = (int) ($order->metadata['blits_debited'] ?? 0);
            if ($beesDebited > 0 && $order->customer_id) {
                Bees::credit($order->customer_id, $beesDebited, 'order_refund', $order->id);
                $beesRefunded = $beesDebited;
            }

            // 2a. …and the Bees the order EARNED come off again, as far as they are still there:
            //     an order that is undone must not leave its reward behind (buy, refund, keep the Bees).
            //     Once per order, by the ledger key.
            if ($order->customer_id) {
                $earned = (int) DB::table('blits_ledger')->where('customer_id', $order->customer_id)->where('reason', 'order_earn')->where('reference', $order->id)->sum('delta');
                $take = min($earned, (int) DB::table('customers')->where('id', $order->customer_id)->value('loyalty_points'));
                if ($take > 0) {
                    try {
                        Bees::debit($order->customer_id, $take, 'order_earn_reversed', 'order-unearn-' . $order->id, $order->id);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('[refund] earned Bees could not be taken back', ['order' => $order->id, 'error' => $e->getMessage()]);
                    }
                }
            }

            // 2b. The part paid from store credit goes back to store credit —
            //     that IS the way it was paid. Once per order, whatever happens.
            $creditDebited = (int) ($order->metadata['credit_debited'] ?? 0);
            if ($creditDebited > 0 && $order->customer_id) {
                StoreCredit::credit($order->customer_id, $creditDebited, 'order_refund', 'order-refund-' . $order->id, $order->order_number);
            }

            // 2c. …and the part paid with a voucher goes back onto that voucher.
            $voucherDebited = (int) ($order->metadata['voucher_debited'] ?? 0);
            if ($voucherDebited > 0 && ! empty($order->metadata['voucher_code'])) {
                GiftVouchers::giveBack((string) $order->metadata['voucher_code'], $voucherDebited, 'order-refund-' . $order->id, $order->order_number);
            }

            // 3. Cancel affiliate sales for this order. Reverse the
            //    affiliate's running earnings only if the sale was still
            //    `pending` — paid sales already settled through a payout
            //    so we leave those alone (admin can claw back manually if
            //    needed).
            AffiliateOwn::orderRefunded($order->id);
            $sales = AffiliateSale::where('order_id', $order->id)->get();
            foreach ($sales as $sale) {
                if ($sale->status === 'cancelled') continue;
                if ($sale->status === 'pending') {
                    Affiliate::where('id', $sale->affiliate_id)->update([
                        'total_earnings' => DB::raw('CASE WHEN total_earnings > ' . (int) $sale->commission_amount . ' THEN total_earnings - ' . (int) $sale->commission_amount . ' ELSE 0 END'),   // CASE, not GREATEST(): the tests' SQLite has none
                        'updated_at'     => now(),
                    ]);
                    $affReversed += (int) $sale->commission_amount;
                }
                $sale->update(['status' => 'cancelled']);
            }

            // 4. Cancel the package if it hasn't shipped yet; either way,
            //    record a "cancelled" event so /track shows the refund.
            // is_pack filter is load-bearing. A pack consignment is SHARED by every
            // buyer in the campaign, so cancelling it here would kill the shipment
            // for four other people and fire four "your order was returned" emails.
            // Withdrawing a single buyer's piece is handled separately (Phase 6);
            // the consignment's own status is never touched by one buyer's refund.
            $packages = Shipping::packagesForOrder($order)->where('is_pack', false);
            foreach ($packages as $pkg) {
                if (! $pkg->shipped_at) {
                    Shipping::recordEvent($pkg, 'cancelled', null, ($void ? 'Order cancelled' : 'Order refunded') . ($reason ? " — {$reason}" : ''), 'system');
                } else {
                    // Already in transit — needs a return flow, not a cancel.
                    Shipping::recordEvent($pkg, 'returned', null, $reason ? "Refunded post-ship — {$reason}" : 'Refunded post-ship', 'system');
                }
            }

            // 4b. Pack slots are withdrawn individually. The shared consignment's
            //     own status is NEVER changed by one buyer's refund.
            self::withdrawPackSlots($order, $reason);

            // 5. Mark the order itself refunded.
            $metadata = $order->metadata ?: [];
            if ($void) {
                // Cancelled by staff: a test, a duplicate, a mistake. Not a sale and not a refund —
                // nothing is sent to the customer, and it leaves every sales figure.
                $metadata['void_reason'] = $reason;
                $metadata['voided_at']   = now()->toIso8601String();
                $metadata['voided_by']   = $by;
            } else {
                $metadata['refund_reason']      = $reason;
                $metadata['refund_recorded_at'] = now()->toIso8601String();
            }
            $order->update([
                'status'         => $void ? 'cancelled' : 'refunded',
                'payment_status' => $void ? 'voided' : 'refunded',
                'metadata'       => $metadata,
            ]);

            return [
                'order_id'          => $order->id,
                'restocked'         => $restocked,
                'blits_refunded'    => $beesRefunded,
                'affiliate_reversed'=> $affReversed,
                'already_refunded'  => false,
            ];
        });
    }

    /**
     * Withdraw this order's pack slots without disturbing anyone else's.
     *
     * A leg-1 consignment is shared by every buyer in the campaign. Recording
     * 'cancelled' on it — which is what would happen if pack packages were treated
     * like ordinary ones — would cancel four other people's shipment and, once
     * notifications land, email them all to say their order was returned. So the
     * consignment's status is left completely alone; only this buyer's piece moves.
     */
    private static function withdrawPackSlots(Order $order, ?string $reason): void
    {
        $slots = DB::table('pack_slots')
            ->where('order_id', $order->id)
            ->whereNull('deleted_at')
            ->get(['id', 'pack_campaign_id', 'size_label']);

        foreach ($slots as $slot) {
            $item = DB::table('package_items')->where('pack_slot_id', $slot->id)->first();
            $consignment = $item ? Package::find($item->package_id) : null;

            // Mark the piece cancelled — never delete it. sub_code positions have to
            // stay stable; the hub may already hold a printed manifest.
            if ($item) {
                DB::table('package_items')->where('id', $item->id)->update([
                    'status'     => PieceStatus::Cancelled->value,
                    'updated_at' => now(),
                ]);
            }

            // Return the slot to the pool only while the pack can still be changed.
            if (! $consignment?->shipped_at) {
                DB::table('pack_slots')->where('id', $slot->id)->update([
                    'status'         => 'available',
                    'customer_id'    => null,
                    'order_id'       => null,
                    'line_item_id'   => null,
                    'reserved_until' => null,
                    'updated_at'     => now(),
                ]);

                // A campaign that had filled is open again.
                DB::table('pack_campaigns')
                    ->where('id', $slot->pack_campaign_id)
                    ->where('status', 'filled')
                    ->update(['status' => 'open', 'filled_at' => null, 'updated_at' => now()]);
            }

            if ($consignment) {
                // A note on the timeline at the CURRENT status — not a status change,
                // and silent so no buyer is emailed about someone else's refund.
                Shipping::recordEvent(
                    $consignment,
                    $consignment->status,
                    null,
                    trim(($item->sub_code ?? 'A piece') . ' withdrawn — refunded' . ($reason ? " ({$reason})" : '') . '.'),
                    'system',
                    silent: true,
                );
            }
        }
    }
}
