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
 * App\Services\StoreCredit). The recipient turns the code into store credit on
 * their own account, and from there it is spendable only at this checkout.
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
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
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

            if (StoreCredit::balance($customer->id) + (int) $v->amount > $settings['max_balance']) {
                return ['ok' => false, 'error' => 'That would take your credit over the $' . number_format($settings['max_balance'] / 100, 0) . ' limit. Spend some first — the voucher will keep.'];
            }

            DB::table('gift_vouchers')->where('id', $v->id)->update(['status' => 'redeemed', 'redeemed_by' => $customer->id, 'redeemed_at' => now(), 'updated_at' => now()]);
            $balance = StoreCredit::credit($customer->id, (int) $v->amount, 'voucher', 'voucher-' . $v->id, $v->code);

            return ['ok' => true, 'amount' => (int) $v->amount, 'balance' => $balance];
        });
    }
}
