<?php

namespace App\Services;

use App\Mail\GiftVoucherMail;
use App\Models\Customer;
use App\Models\PaymentSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Gift vouchers — how one person pays for another's shopping.
 *
 * A voucher is bought with a REAL payment through a gateway. It can never be
 * bought with store credit or Bees: that would be a way to move a balance from
 * one account to another, which is exactly what store credit must not do (see
 * App\Services\StoreCredit). The recipient either types the code at checkout —
 * no account needed, and what isn't used stays on the voucher — or turns it
 * into store credit on their own account. Either way it is spendable only here.
 *
 * The shop also ISSUES vouchers: a series that didn't fill pays a buyer without
 * an account back with one (`issueRefund`, see App\Services\SeriesRefunds).
 *
 * No expiry: it is money someone paid, and letting it lapse is the complaint
 * consumer law is written for.
 */
class GiftVouchers
{
    public const SESSION_KIND = 'gift_voucher';

    /** No 0/O, 1/I/L — codes get read out over the phone. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public static function newCode(): string
    {
        do {
            $raw = '';
            for ($i = 0; $i < 12; $i++) $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            $code = 'BL-' . implode('-', str_split($raw, 4));
        } while (DB::table('gift_vouchers')->where('code', $code)->exists());

        return $code;
    }

    /** However it was typed or pasted: spaces, lower case, missing dashes. */
    public static function normalise(string $typed): string
    {
        $raw = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $typed));
        if (str_starts_with($raw, 'BL')) $raw = substr($raw, 2);

        return strlen($raw) === 12 ? 'BL-' . implode('-', str_split($raw, 4)) : '';
    }

    /** A voucher waiting for its payment. Worth nothing until `paid()`. */
    public static function create(array $d, ?string $buyerCustomerId): string
    {
        $id = 'gv_' . Str::random(16);
        DB::table('gift_vouchers')->insert([
            'id' => $id, 'code' => self::newCode(), 'amount' => (int) $d['amount'], 'currency_code' => 'usd', 'status' => 'pending',
            'buyer_customer_id' => $buyerCustomerId, 'buyer_name' => $d['buyer_name'] ?? null, 'buyer_email' => strtolower($d['buyer_email']),
            'recipient_name' => $d['recipient_name'], 'recipient_email' => strtolower($d['recipient_email']), 'message' => $d['message'] ?? null,
            'remaining' => (int) $d['amount'],
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * A voucher the SHOP gives: money a buyer already paid, coming back to them
     * (a series that didn't fill). Live at once, and issued once per `$sourceKey`
     * however often it is asked for.
     */
    public static function issueRefund(int $cents, string $email, ?string $name, string $sourceKey, ?string $customerId = null): object
    {
        $existing = DB::table('gift_vouchers')->where('source_key', $sourceKey)->first();
        if ($existing) return $existing;
        $email = strtolower(trim($email));
        $name = trim((string) $name) ?: 'BLESSLUXE customer';
        try {
            DB::table('gift_vouchers')->insert([
                'id' => $id = 'gv_' . Str::random(16), 'code' => self::newCode(), 'amount' => $cents, 'remaining' => $cents, 'currency_code' => 'usd',
                'status' => 'active', 'kind' => 'refund', 'source_key' => $sourceKey, 'paid_at' => now(),
                'buyer_customer_id' => $customerId, 'buyer_name' => 'BLESSLUXE', 'buyer_email' => $email,
                'recipient_name' => Str::limit($name, 120, ''), 'recipient_email' => $email,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // Two callers at once: the other one made it.
        }

        return DB::table('gift_vouchers')->where('source_key', $sourceKey)->first();
    }

    /** What is left on a voucher that can be spent now. Null for a code that can't be: wrong, unpaid, used up. */
    public static function spendable(string $typed): ?object
    {
        $code = self::normalise($typed);
        $v = $code !== '' ? DB::table('gift_vouchers')->where('code', $code)->where('status', 'active')->first() : null;
        if (! $v) return null;
        $v->remaining = (int) ($v->remaining ?? $v->amount);

        return $v->remaining > 0 ? $v : null;
    }

    /**
     * Pay with a voucher at checkout: takes up to `$cents` off it. Idempotent on
     * `$idemKey`. Returns the cents actually taken (0 when the code is no good).
     */
    public static function spend(string $typed, int $cents, string $idemKey, ?string $reference = null): int
    {
        $code = self::normalise($typed);
        if ($code === '' || $cents <= 0) return 0;

        return DB::transaction(function () use ($code, $cents, $idemKey, $reference) {
            $v = DB::table('gift_vouchers')->where('code', $code)->lockForUpdate()->first();
            if (! $v) return 0;
            if ($done = DB::table('gift_voucher_ledger')->where('idem_key', $idemKey)->first()) return abs((int) $done->delta);
            $left = (int) ($v->remaining ?? $v->amount);
            if ($v->status !== 'active' || $left <= 0) return 0;

            $take = min($cents, $left);
            DB::table('gift_voucher_ledger')->insert(['voucher_id' => $v->id, 'delta' => -$take, 'reason' => 'order', 'reference' => $reference, 'idem_key' => $idemKey, 'created_at' => now()]);
            DB::table('gift_vouchers')->where('id', $v->id)->update(['remaining' => $left - $take, 'updated_at' => now()]
                + ($left - $take === 0 ? ['status' => 'redeemed', 'redeemed_at' => now()] : []));

            return $take;
        });
    }

    /** A payment that didn't happen, or an order refunded: what was spent goes back on the same voucher. Once per key. */
    public static function giveBack(string $typed, int $cents, string $idemKey, ?string $reference = null): void
    {
        $code = self::normalise($typed);
        if ($code === '' || $cents <= 0) return;

        DB::transaction(function () use ($code, $cents, $idemKey, $reference) {
            $v = DB::table('gift_vouchers')->where('code', $code)->lockForUpdate()->first();
            if (! $v || DB::table('gift_voucher_ledger')->where('idem_key', $idemKey)->exists()) return;
            DB::table('gift_voucher_ledger')->insert(['voucher_id' => $v->id, 'delta' => $cents, 'reason' => 'return', 'reference' => $reference, 'idem_key' => $idemKey, 'created_at' => now()]);
            DB::table('gift_vouchers')->where('id', $v->id)->update([
                'remaining' => min((int) $v->amount, (int) ($v->remaining ?? 0) + $cents),
                // Spent to nothing and then given back: it is a live voucher again. One turned into store credit stays used.
                'status' => $v->status === 'redeemed' && ! $v->redeemed_by ? 'active' : $v->status,
                'redeemed_at' => $v->redeemed_by ? $v->redeemed_at : null, 'updated_at' => now(),
            ]);
        });
    }

    /** The payment arrived: the voucher is live and its code goes out. Once. */
    public static function paid(PaymentSession $session): void
    {
        $id = ($session->cart_snapshot ?? [])['voucher_id'] ?? null;
        if (! $id) return;
        // Only one caller wins the flip, however many callbacks arrive.
        if (! DB::table('gift_vouchers')->where('id', $id)->where('status', 'pending')->update(['status' => 'active', 'paid_at' => now(), 'updated_at' => now()])) return;

        $v = DB::table('gift_vouchers')->where('id', $id)->first();
        foreach ([[$v->recipient_email, false], [$v->buyer_email, true]] as [$to, $forBuyer]) {
            if ($forBuyer && $to === $v->recipient_email) continue;       // bought for yourself: one email
            try {
                Mail::to($to)->send(new GiftVoucherMail($v, $forBuyer));
            } catch (\Throwable $e) {
                Log::warning('[gift voucher] could not send', ['voucher' => $id, 'to_buyer' => $forBuyer, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Turn a code into store credit on this account.
     *
     * @return array{ok:bool, error?:string, amount?:int, balance?:int}
     */
    public static function redeem(Customer $customer, string $typed): array
    {
        $settings = StoreCredit::settings();
        if (! $settings['enabled']) return ['ok' => false, 'error' => 'Store credit isn\'t available right now.'];
        $code = self::normalise($typed);
        // One answer for "no such code" and "already used": the form must not
        // tell a guesser which codes exist.
        $no = ['ok' => false, 'error' => 'That code isn\'t valid, or it has already been used.'];
        if ($code === '') return $no;

        return DB::transaction(function () use ($customer, $code, $settings, $no) {
            $v = DB::table('gift_vouchers')->where('code', $code)->lockForUpdate()->first();
            if (! $v || $v->status !== 'active') return $no;

            // What is LEFT on it: a voucher may have been partly spent at a checkout first.
            $left = (int) ($v->remaining ?? $v->amount);
            if ($left <= 0) return $no;
            if (StoreCredit::balance($customer->id) + $left > $settings['max_balance']) {
                return ['ok' => false, 'error' => 'That would take your credit over the $' . number_format($settings['max_balance'] / 100, 0) . ' limit. Spend some first — the voucher will keep.'];
            }

            DB::table('gift_vouchers')->where('id', $v->id)->update(['status' => 'redeemed', 'remaining' => 0, 'redeemed_by' => $customer->id, 'redeemed_at' => now(), 'updated_at' => now()]);
            $balance = StoreCredit::credit($customer->id, $left, 'voucher', 'voucher-' . $v->id, $v->code);

            return ['ok' => true, 'amount' => $left, 'balance' => $balance];
        });
    }
}
