<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GiftVouchers;
use App\Services\Payments\PaymentIntent;
use App\Services\Payments\Payments;
use App\Services\StoreCredit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Store credit and gift vouchers, as the storefront sees them.
 *
 * There is deliberately NO endpoint here that moves credit to another account
 * or pays it out — see App\Services\StoreCredit for why that must stay so.
 */
class StoreCreditController extends Controller
{
    /** GET /api/store/credit/options — public: is it on, and the limits the forms state. */
    public function options()
    {
        $s = StoreCredit::settings();

        return ['credit' => [
            'enabled' => $s['enabled'], 'vouchers' => $s['enabled'] && $s['vouchers'],
            'max_balance' => $s['max_balance'], 'min_topup' => $s['min_topup'], 'max_topup' => $s['max_topup'],
            'min_voucher' => $s['min_voucher'], 'max_voucher' => $s['max_voucher'],
        ]];
    }

    /** GET /api/account/credit — the signed-in customer's balance and history. */
    public function show()
    {
        $customer = Auth::guard('customer')->user();
        if (! $customer) return response()->json(['error' => 'Sign in first.'], 401);

        return $this->options() + [
            'balance' => StoreCredit::balance($customer->id),
            'room'    => StoreCredit::room($customer->id),
            'history' => StoreCredit::history($customer->id),
        ];
    }

    /**
     * POST /api/account/credit/topup  { amount (cents), option?, phone? }
     * Money in advance, through the same gateways as an order. Never an Order:
     * it earns no Bees and no commission.
     */
    public function topUp(Request $request)
    {
        $customer = Auth::guard('customer')->user();
        if (! $customer) return response()->json(['error' => 'Sign in first.'], 401);
        $s = StoreCredit::settings();
        if (! $s['enabled']) return response()->json(['error' => 'Store credit isn\'t available right now.'], 422);

        $d = $request->validate([
            'amount' => ['required', 'integer', "min:{$s['min_topup']}", "max:{$s['max_topup']}"],
            'option' => ['nullable', 'string', 'max:60'],
            'phone'  => ['nullable', 'string', 'max:32'],
        ], ['amount.min' => 'The smallest amount you can add is $' . number_format($s['min_topup'] / 100, 2) . '.', 'amount.max' => 'The most you can add at once is $' . number_format($s['max_topup'] / 100, 2) . '.']);

        $room = StoreCredit::room($customer->id);
        if ($d['amount'] > $room) {
            return response()->json(['errors' => ['amount' => [$room > 0
                ? 'You can add up to $' . number_format($room / 100, 2) . ' — an account holds at most $' . number_format($s['max_balance'] / 100, 0) . '.'
                : 'Your credit is at its $' . number_format($s['max_balance'] / 100, 0) . ' limit. Spend some first.']]], 422);
        }

        return $this->pay($request, StoreCredit::TOPUP_KIND, (int) $d['amount'], $customer->email, 'BLESSLUXE store credit',
            ['kind' => StoreCredit::TOPUP_KIND, 'amount' => (int) $d['amount']], $customer->id);
    }

    /** POST /api/account/credit/redeem  { code } — a gift voucher becomes credit on this account. */
    public function redeem(Request $request)
    {
        $customer = Auth::guard('customer')->user();
        if (! $customer) return response()->json(['error' => 'Sign in first.'], 401);
        $d = $request->validate(['code' => ['required', 'string', 'max:40']]);

        $r = GiftVouchers::redeem($customer, $d['code']);
        if (! $r['ok']) return response()->json(['error' => $r['error']], 422);

        return ['amount' => $r['amount'], 'balance' => $r['balance'], 'history' => StoreCredit::history($customer->id)];
    }

    /**
     * POST /api/store/vouchers/check { code } — what a typed code is worth at
     * checkout. Slow-limited like redeem, and one answer for "wrong" and "used".
     */
    public function checkVoucher(Request $request)
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:40']]);
        $v = GiftVouchers::spendable($d['code']);
        if (! $v) return response()->json(['error' => 'That code isn\'t valid, or it has already been used.'], 422);

        return ['code' => $v->code, 'balance' => (int) $v->remaining, 'balance_label' => '$' . number_format($v->remaining / 100, 2)];
    }

    /**
     * POST /api/store/vouchers
     * { amount (cents), recipient_name, recipient_email, message?, buyer_name, email, option?, phone? }
     *
     * Anyone can buy one — no account needed. It is paid for through a gateway
     * and ONLY a gateway: there is no way to pay with store credit or Bees.
     */
    public function buyVoucher(Request $request)
    {
        $s = StoreCredit::settings();
        if (! $s['enabled'] || ! $s['vouchers']) return response()->json(['error' => 'Gift vouchers aren\'t available right now.'], 422);
        $customer = Auth::guard('customer')->user();

        $d = $request->validate([
            'amount'          => ['required', 'integer', "min:{$s['min_voucher']}", "max:{$s['max_voucher']}"],
            'recipient_name'  => ['required', 'string', 'max:120'],
            'recipient_email' => ['required', 'email', 'max:190'],
            'message'         => ['nullable', 'string', 'max:300'],
            'buyer_name'      => ['required', 'string', 'max:120'],
            'email'           => ['required', 'email', 'max:190'],
            'option'          => ['nullable', 'string', 'max:60'],
            'phone'           => ['nullable', 'string', 'max:32'],
        ], ['amount.min' => 'The smallest voucher is $' . number_format($s['min_voucher'] / 100, 2) . '.', 'amount.max' => 'The largest voucher is $' . number_format($s['max_voucher'] / 100, 2) . '.']);

        // Made first so the payment can carry its id; it is worth nothing until
        // the gateway says paid, and is removed again if the payment can't start.
        $voucherId = GiftVouchers::create([
            'amount' => $d['amount'], 'recipient_name' => trim(strip_tags($d['recipient_name'])), 'recipient_email' => $d['recipient_email'],
            'message' => ($m = trim(strip_tags((string) ($d['message'] ?? '')))) !== '' ? $m : null,
            'buyer_name' => trim(strip_tags($d['buyer_name'])), 'buyer_email' => $d['email'],
        ], $customer?->id);

        $out = $this->pay($request, GiftVouchers::SESSION_KIND, (int) $d['amount'], strtolower($d['email']), 'BLESSLUXE gift voucher',
            ['kind' => GiftVouchers::SESSION_KIND, 'voucher_id' => $voucherId, 'amount' => (int) $d['amount']], $customer?->id);

        if (is_array($out)) DB::table('gift_vouchers')->where('id', $voucherId)->update(['payment_session_id' => $out['session_id']]);
        else DB::table('gift_vouchers')->where('id', $voucherId)->where('status', 'pending')->delete();

        return $out;
    }

    /** Start a payment that buys no goods. The array on success; a JSON error response otherwise. */
    private function pay(Request $request, string $kind, int $amount, string $email, string $description, array $snapshot, ?string $customerId)
    {
        $resolved = Payments::resolveOption($request->input('option'));
        if (! $resolved) return response()->json(['error' => "Payments aren't available right now."], 503);
        [$gateway, $method] = $resolved;
        $phone = trim((string) $request->input('phone', ''));
        if (in_array('phone', $gateway->needs($method), true) && $phone === '') {
            return response()->json(['errors' => ['phone' => ['Enter the phone number that will pay.']]], 422);
        }

        try {
            $reference = Payments::reference();
            $intent = new PaymentIntent(
                reference: $reference, kind: $kind, amountCents: $amount, currency: 'usd',
                email: $email, phone: $phone ?: null, method: $method, description: $description, returnUrl: Payments::returnUrl($reference),
            );
            [$session, $result] = Payments::start($gateway, $intent, $snapshot, $customerId);
            if (! $session) return response()->json(['error' => $result->error], 502);

            return [
                'reference' => $session->reference, 'session_id' => $session->id,
                'redirect_url' => $result->redirectUrl, 'instruction' => $result->instruction,
                'return_path' => '/checkout/return?reference=' . urlencode($session->reference),
                'popup' => $result->redirectUrl && ($script = Payments::popupScript($session->provider)) ? ['script' => $script, 'done_url' => Payments::returnUrl($session->reference)] : null,
            ];
        } catch (\Throwable $e) {
            Log::error("[{$kind} initiate] " . $e->getMessage());

            return response()->json(['error' => 'Could not start that payment.'], 500);
        }
    }
}
