<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\PaymentSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Store credit — money an account holder has paid in advance.
 *
 * THE SHAPE IS THE LEGAL POSITION, so don't loosen it without advice:
 *   · it is spendable only at the BLESSLUXE checkout;
 *   · it can NOT be sent to another account (no transfer exists, anywhere);
 *   · it can NOT be withdrawn or cashed out — an unwanted balance is refunded
 *     by staff to the way it was paid in, never on request through the app;
 *   · a balance is capped (`max_balance`), and so is a single top-up;
 *   · guests have none — it needs an account.
 * A balance that can move between people, or come out as cash, is a mobile
 * money wallet under Zimbabwe's money-transmission rules (SI 80 of 2020) and
 * needs the Reserve Bank's approval. One person paying for another is done
 * with a gift voucher (App\Services\GiftVouchers), bought with a real payment.
 *
 * It is NOT Bees: Bees are earned, never bought, and the two never convert.
 *
 * Amounts are whole cents. Every movement is one ledger row with an
 * idempotency key, so a retried request or a repeated gateway callback
 * moves the money once.
 */
class StoreCredit
{
    public const KEY = 'store_credit';
    public const TOPUP_KIND = 'credit_topup';

    /** What staff may set each field to — a typo can't make the cap $1,000,000. */
    public const LIMITS = [
        'max_balance' => [1000, 200000],
        'min_topup'   => [100, 10000],
        'max_topup'   => [500, 100000],
        'min_voucher' => [500, 10000],
        'max_voucher' => [1000, 100000],
    ];

    private const DEFAULTS = [
        // Off until the owner switches it on at /admin/payments.
        'enabled'     => false,
        'vouchers'    => false,
        'max_balance' => 50000,   // $500
        'min_topup'   => 500,     // $5
        'max_topup'   => 20000,   // $200
        'min_voucher' => 1000,    // $10
        'max_voucher' => 20000,   // $200
    ];

    public static function settings(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($saved)) {
            $saved = self::DEFAULTS;
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($saved), 'updated_at' => now()]);
        }
        $s = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        foreach (self::LIMITS as $k => [$lo, $hi]) $s[$k] = max($lo, min($hi, (int) $s[$k]));
        $s['enabled'] = (bool) $s['enabled'];
        $s['vouchers'] = (bool) $s['vouchers'];
        // Whatever was typed, these have to hold or the form can't be satisfied.
        $s['max_topup'] = min($s['max_topup'], $s['max_balance']);
        $s['min_topup'] = min($s['min_topup'], $s['max_topup']);
        $s['max_voucher'] = min($s['max_voucher'], $s['max_balance']);
        $s['min_voucher'] = min($s['min_voucher'], $s['max_voucher']);

        return $s;
    }

    public static function setConfig(array $patch): array
    {
        $next = array_merge(self::settings(), array_intersect_key($patch, self::DEFAULTS));
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($next), 'updated_at' => now()]);

        return self::settings();
    }

    public static function balance(string $customerId): int
    {
        return (int) DB::table('customers')->where('id', $customerId)->value('store_credit');
    }

    /** How much of `$dueCents` this customer's credit may cover right now. */
    public static function usable(?Customer $customer, int $wantedCents, int $dueCents): int
    {
        if (! $customer || ! self::settings()['enabled']) return 0;

        return max(0, min($wantedCents, $dueCents, self::balance($customer->id)));
    }

    /** How much more this account may hold. */
    public static function room(string $customerId): int
    {
        return max(0, self::settings()['max_balance'] - self::balance($customerId));
    }

    /**
     * Add credit. Idempotent on `$idemKey`. Deliberately NOT cap-checked: by
     * the time this is called the money has been taken (a paid top-up, a
     * refund), and it must never be lost to a limit. Caps are enforced where
     * a payment is STARTED.
     */
    public static function credit(string $customerId, int $cents, string $reason, string $idemKey, ?string $reference = null): int
    {
        return self::move($customerId, abs($cents), $reason, $idemKey, $reference);
    }

    /**
     * Spend credit. Idempotent on `$idemKey`; throws when the balance is short.
     *
     * @return int cents actually debited (the original figure on a repeat)
     */
    public static function debit(string $customerId, int $cents, string $reason, string $idemKey, ?string $reference = null): int
    {
        if ($cents <= 0) return 0;
        self::move($customerId, -abs($cents), $reason, $idemKey, $reference);

        return abs((int) DB::table('store_credit_ledger')->where('idem_key', $idemKey)->value('delta'));
    }

    private static function move(string $customerId, int $delta, string $reason, string $idemKey, ?string $reference): int
    {
        if ($delta === 0) return self::balance($customerId);

        return DB::transaction(function () use ($customerId, $delta, $reason, $idemKey, $reference) {
            // The row lock is what makes two simultaneous spends take turns.
            $customer = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first(['id', 'store_credit']);
            if (! $customer) throw new \RuntimeException('Customer not found.');
            if (DB::table('store_credit_ledger')->where('idem_key', $idemKey)->exists()) return (int) $customer->store_credit;

            $next = (int) $customer->store_credit + $delta;
            if ($next < 0) throw new \RuntimeException('Not enough store credit.');

            DB::table('customers')->where('id', $customerId)->update(['store_credit' => $next, 'updated_at' => now()]);
            DB::table('store_credit_ledger')->insert([
                'id' => 'scl_' . Str::random(16), 'customer_id' => $customerId, 'delta' => $delta, 'balance_after' => $next,
                'reason' => $reason, 'reference' => $reference, 'idem_key' => $idemKey, 'created_at' => now(),
            ]);

            return $next;
        });
    }

    /** A paid top-up lands. Called by PaymentOutcomes; safe to call twice. */
    public static function topUpPaid(PaymentSession $session): void
    {
        if (! $session->customer_id) return;
        $before = DB::table('store_credit_ledger')->where('idem_key', 'topup-' . $session->id)->exists();
        self::credit($session->customer_id, (int) $session->amount, 'topup', 'topup-' . $session->id, $session->reference);
        if ($before) return;

        Notifications::forCustomer(
            $session->customer_id, 'credit_topup', 'Your store credit is in',
            '$' . number_format($session->amount / 100, 2) . ' was added. Use it at checkout whenever you like.',
            '/account?tab=credit',
        );
    }

    /** The last movements, in words a customer reads. */
    public static function history(string $customerId, int $limit = 30): array
    {
        $labels = [
            'topup' => 'Added', 'order' => 'Spent on an order', 'order_refund' => 'Refund from an order',
            'checkout_return' => 'Returned — payment didn\'t go through', 'voucher' => 'Gift voucher redeemed', 'adjustment' => 'Adjustment by BLESSLUXE',
        ];

        return DB::table('store_credit_ledger')->where('customer_id', $customerId)->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'delta' => (int) $r->delta, 'balance_after' => (int) $r->balance_after,
                'label' => $labels[$r->reason] ?? 'Movement', 'reference' => $r->reference,
                'at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
            ])->all();
    }

    /** What the shop owes its customers in unspent credit and unredeemed vouchers. */
    public static function outstanding(): array
    {
        return [
            'credit'   => (int) DB::table('customers')->sum('store_credit'),
            'holders'  => (int) DB::table('customers')->where('store_credit', '>', 0)->count(),
            'vouchers' => (int) DB::table('gift_vouchers')->where('status', 'active')->sum('amount'),
            'voucher_count' => (int) DB::table('gift_vouchers')->where('status', 'active')->count(),
        ];
    }
}
