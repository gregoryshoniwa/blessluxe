<?php

namespace App\Services;

use App\Mail\SeriesRefundMail;
use App\Models\Order;
use App\Models\PackCampaign;
use App\Models\PackSlot;
use App\Models\PaymentSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * A series that doesn't go ahead pays its buyers back — by itself.
 *
 * Three ways a paid size comes back: the deadline passes with sizes still
 * open (`expire`), staff cancel the series (`cancel`), or the buyer leaves
 * before it fills (`leave`). In each, what they paid returns at once and
 * nothing waits on a person.
 *
 * THE OWNER'S DECISION (Dec 2026): THE MONEY COMES BACK AS STORE CREDIT OR A
 * VOUCHER, NOT TO THE CARD OR WALLET IT CAME FROM. An account holder gets
 * store credit; a buyer without an account — or any buyer while store credit
 * is switched off — gets a voucher code by email, spendable at checkout with
 * no account. Every page that mentions a refund says so in those words; don't
 * let "refunded in full" creep back without saying HOW. This was chosen
 * against advice to offer money back on request — if a customer disputes it,
 * staff can still refund through the gateway by hand from the order.
 *
 * What was paid some other way goes back that way, as always (OrderRefunds):
 * Bees to Bees, store credit to store credit, a voucher onto the same voucher.
 * Only the part a GATEWAY collected becomes new credit or a new voucher.
 *
 * Everything is once-only: the credit by its ledger key, the voucher by its
 * `source_key`, the order by its own `refunded` status. The money is issued
 * BEFORE the order is flipped, so a crash in between is finished by the next
 * sweep rather than lost.
 *
 * Triggers: the series page heals an expired series as it is read, and
 * `series:settle` runs hourly. `refunds_started_at` is what marks a campaign
 * as one being paid back — a series staff closed by hand is never swept up.
 */
class SeriesRefunds
{
    /** Close every open series past its deadline and pay back what is owed anywhere. */
    public static function sweep(): array
    {
        $expired = 0;
        $due = PackCampaign::where('status', 'open')->whereNotNull('expires_at')->where('expires_at', '<=', now())->get();
        foreach ($due as $campaign) if (self::expire($campaign)) $expired++;

        // Anything a crash left half-done, and anyone who paid as a series was closing.
        $refunded = 0;
        $owing = DB::table('pack_campaigns as c')->whereNotNull('c.refunds_started_at')
            ->whereExists(fn ($q) => $q->from('pack_slots as s')->whereColumn('s.pack_campaign_id', 'c.id')->where('s.status', 'paid')->whereNotNull('s.order_id')->whereNull('s.deleted_at'))
            ->pluck('c.id');
        foreach ($owing as $id) $refunded += self::settle((string) $id);

        return ['expired' => $expired, 'refunded' => $refunded];
    }

    /** The series page, as it is read: if this one's deadline has passed, deal with it now. */
    public static function heal(PackCampaign $campaign): void
    {
        try {
            if ($campaign->status === 'open' && $campaign->expires_at && $campaign->expires_at->isPast()) {
                self::expire($campaign);
                $campaign->refresh();
            }
        } catch (\Throwable $e) {
            Log::warning('[series refunds] could not settle an expired series', ['campaign' => $campaign->id, 'error' => $e->getMessage()]);
        }
    }

    /** The deadline passed unfilled. Whoever flips the status settles it; a second caller does nothing. */
    public static function expire(PackCampaign $campaign): bool
    {
        $claimed = PackCampaign::where('id', $campaign->id)->where('status', 'open')
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->update(['status' => 'closed', 'refunds_started_at' => now(), 'updated_at' => now()]);
        if (! $claimed) return false;

        self::releaseHolds($campaign->id, 'expired');
        self::settle($campaign->id, 'expired');

        return true;
    }

    /** Staff cancelled it. The status is already `cancelled`; this pays everyone back. */
    public static function cancel(PackCampaign $campaign): int
    {
        PackCampaign::where('id', $campaign->id)->whereNull('refunds_started_at')->update(['refunds_started_at' => now()]);
        self::releaseHolds($campaign->id, 'cancelled');

        return self::settle($campaign->id, 'cancelled');
    }

    /**
     * The buyer changes their mind before the series fills. Their whole order
     * for it comes back and the size is open again for someone else.
     *
     * @return array{ok: bool, error?: string, refund?: array}
     */
    public static function leave(PackSlot $slot): array
    {
        $campaign = PackCampaign::with('definition')->find($slot->pack_campaign_id);
        if (! $campaign || $slot->status !== 'paid' || ! $slot->order_id) return ['ok' => false, 'error' => 'That size isn\'t one you have paid for.'];
        if ($campaign->status === 'filled') return ['ok' => false, 'error' => 'This series is full and has been ordered, so a size can\'t be given back now.'];
        if ($campaign->status !== 'open') return ['ok' => false, 'error' => 'This series is already closed. Anything you paid is on its way back to you.'];

        $order = Order::find($slot->order_id);
        $refund = $order ? self::refundOrder($order, self::title($campaign), (string) $campaign->public_code, 'left') : null;
        if (! $refund) return ['ok' => false, 'error' => 'That order has other things on it, so it can\'t be undone from here. Message us and we\'ll sort it out.'];

        return ['ok' => true, 'refund' => $refund];
    }

    /** Pay back every paid order on a campaign. Returns how many were paid back now. */
    public static function settle(string $campaignId, ?string $why = null): int
    {
        $campaign = PackCampaign::with('definition')->find($campaignId);
        if (! $campaign) return 0;
        $why ??= $campaign->status === 'cancelled' ? 'cancelled' : 'expired';

        $orderIds = DB::table('pack_slots')->where('pack_campaign_id', $campaignId)->where('status', 'paid')
            ->whereNotNull('order_id')->whereNull('deleted_at')->distinct()->pluck('order_id');
        $done = 0;
        foreach (Order::whereIn('id', $orderIds)->get() as $order) {
            try {
                if (self::refundOrder($order, self::title($campaign), (string) $campaign->public_code, $why)) $done++;
            } catch (\Throwable $e) {
                Log::error('[series refunds] could not pay an order back', ['order' => $order->id, 'campaign' => $campaignId, 'error' => $e->getMessage()]);
            }
        }

        return $done;
    }

    /**
     * Give one order back. Null when it can't be done here: the order holds
     * other things besides sizes of a series (staff are told, once).
     *
     * @return ?array{kind: string, cents: int, amount: string, code: ?string}
     */
    public static function refundOrder(Order $order, string $title, string $code, string $why): ?array
    {
        $meta = $order->metadata ?? [];
        if ($order->status === 'refunded' && ! empty($meta['series_refund'])) return $meta['series_refund'];
        if ($order->status === 'refunded' || $order->payment_status !== 'paid') return null;

        // Only an order that is NOTHING but series sizes is undone whole. A mixed
        // bag needs a person to decide what goes back.
        $slotIds = DB::table('pack_slots')->where('order_id', $order->id)->whereNull('deleted_at')->pluck('id');
        if ($slotIds->isEmpty() || $order->lineItems()->count() !== $slotIds->count()) {
            if (empty($meta['series_refund_manual'])) {
                $order->update(['metadata' => $meta + ['series_refund_manual' => now()->toIso8601String()]]);
                Notifications::forAllAdmins('series_refund_manual', "Refund needed by hand: order {$order->order_number}", "{$title} did not go ahead, and this order has other items on it too. Refund the series size yourself.", '/admin/orders/' . $order->id);
            }

            return null;
        }

        // What a gateway collected is what becomes new credit or a new voucher.
        // The rest (Bees, credit, a voucher) goes back the way it came, below.
        $session = PaymentSession::where('order_id', $order->id)->where('status', 'paid')->first();
        $cents = $session && ! in_array($session->provider, ['store_credit', 'voucher'], true) ? (int) $session->amount : 0;
        $contact = (array) ($meta['contact'] ?? []);
        $key = 'series-refund-' . $order->id;

        $kind = 'none';
        $voucherCode = null;
        if ($cents > 0) {
            if ($order->customer_id && StoreCredit::settings()['enabled']) {
                StoreCredit::credit($order->customer_id, $cents, 'series_refund', $key, $order->order_number);
                $kind = 'credit';
            } else {
                $voucherCode = GiftVouchers::issueRefund($cents, (string) $order->email, $contact['name'] ?? null, $key, $order->customer_id)->code;
                $kind = 'voucher';
            }
        }

        // Now the order itself: Bees, earlier credit and vouchers back where they
        // came from, the size open again, the order marked refunded.
        $also = array_filter([
            ($b = (int) ($meta['blits_debited'] ?? 0)) > 0 && $order->customer_id ? "{$b} Bees" : null,
            ($c = (int) ($meta['credit_debited'] ?? 0)) > 0 && $order->customer_id ? '$' . number_format($c / 100, 2) . ' of store credit' : null,
            ($v = (int) ($meta['voucher_debited'] ?? 0)) > 0 ? '$' . number_format($v / 100, 2) . ' back onto your voucher ' . ($meta['voucher_code'] ?? '') : null,
        ]);
        OrderRefunds::refund($order, 'Series ' . ['expired' => 'did not fill', 'cancelled' => 'cancelled', 'left' => 'left by the buyer'][$why]);
        // A guest's hold on the size, and their initials on the board, go with it.
        DB::table('pack_slots')->whereIn('id', $slotIds)->update(['holder_token' => null, 'buyer_initials' => null]);

        $result = ['kind' => $kind, 'cents' => $cents, 'amount' => '$' . number_format($cents / 100, 2), 'code' => $voucherCode];
        $order->refresh();
        $order->update(['metadata' => ($order->metadata ?? []) + ['series_refund' => $result]]);

        self::tell($order, $title, $code, $why, $result, array_values($also));

        return $result;
    }

    /** The bell for an account, and an email either way — a voucher's code has to reach them somewhere they can keep it. */
    private static function tell(Order $order, string $title, string $code, string $why, array $r, array $also): void
    {
        $what = ['expired' => "didn't fill in time", 'cancelled' => 'was cancelled', 'left' => 'no longer holds your size'][$why];
        try {
            if ($order->customer_id) {
                Notifications::forCustomer($order->customer_id, 'series_refund', "{$title} {$what}",
                    match ($r['kind']) {
                        'credit'  => "{$r['amount']} is back in your store credit — use it on another series or anything in the shop.",
                        'voucher' => "{$r['amount']} is on a voucher we've emailed you. Type the code at checkout to pay with it.",
                        default   => 'What you paid has gone back the way you paid it.',
                    },
                    $r['kind'] === 'credit' ? '/account?tab=credit' : '/shop/series');
            }
            if ($order->email && ($r['cents'] > 0 || $also)) {
                Mail::to($order->email)->send(new SeriesRefundMail($title, (string) $order->order_number, $why, $r['amount'], $r['code'], $also));
            }
        } catch (\Throwable $e) {
            // The money has moved; a mail server having a bad minute must not undo that.
            Log::warning('[series refunds] paid back, but could not tell the buyer', ['order' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Nobody may start paying for a size in a series that is being wound up. The
     * people only HOLDING one paid nothing: they are told so, then let go.
     */
    private static function releaseHolds(string $campaignId, string $why = 'cancelled'): void
    {
        SeriesHolds::tellClosed($campaignId, $why);
        foreach (DB::table('pack_slots')->where('pack_campaign_id', $campaignId)->where('status', 'reserved')->pluck('id') as $id) {
            SeriesHolds::free($id);
        }
    }

    private static function title(PackCampaign $campaign): string
    {
        return (string) ($campaign->title ?: $campaign->definition?->title ?: 'Your series');
    }
}
