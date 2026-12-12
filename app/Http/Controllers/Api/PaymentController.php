<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Models\Cart;
use App\Models\Order;
use App\Models\PaymentSession;
use App\Services\Bees;
use App\Services\Exclusivity;
use App\Services\PaymentOutcomes;
use App\Services\Payments\PaymentIntent;
use App\Services\Payments\Payments;
use App\Services\Payments\StatusResult;
use App\Services\GiftVouchers;
use App\Services\StoreCredit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Checkout payments, whichever gateway takes them.
 *
 * The checkout asks for `options` (derived from the routing table), the
 * customer picks one, `initiate` starts it through that gateway, and the
 * customer either goes to the gateway (redirect) or waits with us (a USSD
 * prompt on their phone) while `status` polls. Outcomes — orders, Bees,
 * affiliates — are applied by PaymentOutcomes, the same for every gateway.
 *
 * The old /payments/paynow/* URLs still route here: Paynow's dashboard is
 * configured with them, and a browser holding an old bundle posts to them.
 */
class PaymentController extends Controller
{
    /** The previous bundle's name for Bees to redeem; safe to drop a few weeks after the rename. */
    private const LEGACY_POINTS_FIELD = 'bl' . 'its_to_use';

    /** GET /api/store/payments/options — what this shopper can pay with, right now. */
    public function options()
    {
        return ['options' => Payments::checkoutOptions(), 'tax' => Payments::taxSettings()];
    }

    /**
     * POST /api/store/payments/initiate
     * { option?, phone?, email?, shipping_address?, billing_address?, region_id?, auth_phone?, auth_name?, bees_to_use? }
     */
    public function initiate(Request $request)
    {
        $cartId = $request->session()->get('cart_id');
        $cart = $cartId ? Cart::find($cartId) : null;
        $lines = $cart ? $cart->lineItems()->with('variant.product')->get() : collect();
        if ($lines->isEmpty()) return response()->json(['error' => 'Your cart is empty.'], 422);

        // A series size is paid for only once its series is complete and approved, and only
        // while it is still held — checked here, before any money moves.
        if ($why = \App\Services\SeriesHolds::bagProblem($lines)) return response()->json(['error' => $why, 'needs' => 'series'], 422);

        $customer = Auth::guard('customer')->user();
        $data = $request->validate([
            'option'            => ['nullable', 'string', 'max:60'],
            'phone'             => ['nullable', 'string', 'max:32'],
            'email'             => ['nullable', 'email'],
            'shipping_address'  => ['nullable', 'array'],
            'billing_address'   => ['nullable', 'array'],
            'region_id'         => ['nullable', 'string'],
            'auth_phone'        => ['nullable', 'string'],
            'auth_name'         => ['nullable', 'string'],
            'bees_to_use'       => ['nullable', 'integer', 'min:0'],
            'credit_to_use'     => ['nullable', 'integer', 'min:0'],          // cents of store credit
            'voucher_code'      => ['nullable', 'string', 'max:40'],          // a voucher typed at checkout — no account needed
            'whatsapp_updates'  => ['nullable', 'boolean'],                   // the checkout's tick box: "send my updates on WhatsApp"
            'delivery_method'   => ['nullable', 'string', 'max:20'],          // collect | harare | other (App\Services\Delivery)
            'delivery_town'     => ['nullable', 'string', 'max:120'],         // for `other`: where we are to ring them about
            self::LEGACY_POINTS_FIELD => ['nullable', 'integer', 'min:0'],
        ]);
        $email = strtolower(trim((string) ($data['email'] ?? $customer?->email ?? '')));
        if ($email === '') return response()->json(['error' => 'Email is required for checkout.'], 422);
        // Pressing Pay again: an earlier payment from this browser that is still open is closed first, so the
        // Bees or credit it was holding are back before this one asks for them.
        Payments::abandonEarlier();
        $customer?->refresh();
        // Anyone, anywhere, may buy — but the parcel only goes where we deliver. Checked before any
        // money moves. (A bag of series sizes sends no address at all, so this never touches it.)
        if (! \App\Support\Address::deliverable($data['shipping_address'] ?? null)) {
            $where = \App\Support\Address::deliveryWords();

            return response()->json(['error' => "We deliver within {$where} only for now. Please give a delivery address in {$where} — it can be a friend's or a relative's."], 422);
        }

        $subtotal = (int) $lines->sum(fn ($l) => $l->unit_price * $l->quantity);

        // ─── What will be paid with what — worked out BEFORE anything is taken ─
        // Bees come off the price; store credit then pays part or all of what's
        // left; a gateway is only needed for the remainder.
        $reference = Payments::reference();
        $beesWanted = (int) ($data['bees_to_use'] ?? $data[self::LEGACY_POINTS_FIELD] ?? 0);
        $preview = $beesWanted > 0 && $customer ? Bees::previewDiscount($beesWanted, max(0, $subtotal - \App\Services\AffiliateOwn::ownSubtotal($lines)), (int) $customer->loyalty_points) : ['bees' => 0, 'discount_cents' => 0];
        $discountCents = $preview['bees'] > 0 ? (int) $preview['discount_cents'] : 0;

        $total = max(0, $subtotal - $discountCents);                 // the goods: what the order is worth
        if ($total <= 0) return response()->json(['error' => 'Order total must be greater than zero.'], 422);

        // ─── How it reaches them: collect (free), a motorbike in Harare (a flat fee, paid now), or another
        // town (nothing now — staff call to arrange it). The fee is part of the order's total. ───
        $delivery = \App\Services\Delivery::resolve($data['delivery_method'] ?? null, $data['delivery_town'] ?? null);
        if ($delivery['method'] === \App\Services\Delivery::OTHER && ! $delivery['town']) {
            return response()->json(['errors' => ['delivery_town' => ['Tell us which town, so we can call you about delivery there.']]], 422);
        }
        $where = \App\Support\Address::normalize($data['shipping_address'] ?? null);
        if ($delivery['method'] === \App\Services\Delivery::HARARE && (! $where['line1'] || ! $where['city'])) {
            return response()->json(['errors' => ['shipping_address' => ['Add the street address in Harare the motorbike should deliver to.']]], 422);
        }
        // Shipping for the imported pieces and series sizes, worked out here from each product — never sent by the browser.
        $importShipping = (int) $lines->sum(fn ($l) => \App\Services\Delivery::lineShipping($l->variant?->product, $l));
        $total += $delivery['fee'] + $importShipping;

        // A voucher typed here pays first (it is a one-off; what it doesn't cover stays on it),
        // then store credit, then a gateway.
        $voucher = null;
        if (filled($data['voucher_code'] ?? null)) {
            $voucher = GiftVouchers::spendable((string) $data['voucher_code']);
            // One answer for "no such code" and "used up", as everywhere a code is typed.
            if (! $voucher) return response()->json(['errors' => ['voucher_code' => ['That code isn\'t valid, or it has already been used.']]], 422);
        }
        $voucherPlan = $voucher ? min((int) $voucher->remaining, $total) : 0;

        $creditPlan = StoreCredit::usable($customer, (int) ($data['credit_to_use'] ?? 0), $total - $voucherPlan);
        $due = $total - $voucherPlan - $creditPlan;                  // what a gateway must still collect

        $gateway = null; $method = null;
        $phone = trim((string) ($data['phone'] ?? $data['auth_phone'] ?? ''));
        if ($due > 0) {
            $resolved = Payments::resolveOption($data['option'] ?? null);
            if (! $resolved) return response()->json(['error' => "Payments aren't available right now. Please try again shortly."], 503);
            [$gateway, $method] = $resolved;
            if (in_array('phone', $gateway->needs($method), true) && $phone === '') {
                return response()->json(['errors' => ['phone' => ['Enter the phone number that will pay.']]], 422);
            }
        }

        // ─── Take them ────────────────────────────────────────────────────
        // Each with an idempotency key from the reference, so a retried
        // initiate can't double-charge; each given back if the start fails.
        $beesDebited = 0; $creditDebited = 0; $voucherDebited = 0;
        $giveBack = function (string $why) use (&$beesDebited, &$creditDebited, &$voucherDebited, $voucher, $customer, $reference) {
            if ($beesDebited > 0 && $customer) Bees::credit($customer->id, $beesDebited, $why, $reference);
            if ($creditDebited > 0 && $customer) StoreCredit::credit($customer->id, $creditDebited, 'checkout_return', 'order-return-' . $reference, $reference);
            if ($voucherDebited > 0 && $voucher) GiftVouchers::giveBack($voucher->code, $voucherDebited, 'order-return-' . $reference, $reference);
        };
        try {
            if ($preview['bees'] > 0) {
                $beesDebited = Bees::debit($customer->id, $preview['bees'], 'checkout_redeem', 'bees-checkout-' . $reference, $reference)['blits_debited'];
            }
            if ($creditPlan > 0) {
                $creditDebited = StoreCredit::debit($customer->id, $creditPlan, 'order', 'order-' . $reference, $reference);
            }
            if ($voucherPlan > 0) {
                $voucherDebited = GiftVouchers::spend($voucher->code, $voucherPlan, 'order-' . $reference, $reference);
                if ($voucherDebited < $voucherPlan) throw new \RuntimeException('The voucher was used elsewhere a moment ago.');
            }
        } catch (\RuntimeException $e) {
            // A balance moved between the preview and now (another tab). Nothing is kept.
            $giveBack('checkout_start_failed_refund');

            return response()->json(['error' => 'Your balance changed — please check the summary and try again.'], 409);
        }

        $snapshot = [
            'cart_id'  => $cart->id,
            'items'    => $lines->map(fn ($l) => ['variant_id' => $l->variant_id, 'quantity' => $l->quantity, 'unit_price' => $l->unit_price, 'metadata' => $l->metadata])->values()->all(),
            // `total` stays the goods amount whatever paid for it; the gateway's
            // share is the session's own `amount`.
            'subtotal' => $subtotal, 'discount_total' => $discountCents, 'total' => $total, 'blits_debited' => $beesDebited, 'credit_debited' => $creditDebited,
            // The delivery fee is inside `total`; kept apart too so the receipt and the admin can show it.
            'shipping_total' => $delivery['fee'] + $importShipping, 'import_shipping' => $importShipping, 'delivery' => $delivery,
            'voucher_debited' => $voucherDebited, 'voucher_code' => $voucherDebited > 0 ? $voucher->code : null,
            'shipping_address' => $data['shipping_address'] ?? null, 'billing_address' => $data['billing_address'] ?? null, 'region_id' => $data['region_id'] ?? null,
            // Who to ring about this order. For a guest it is all we know of them,
            // and a series bought with contact details only has no address to read.
            // `whatsapp` is their permission to message that number about this order.
            'contact' => array_filter(['name' => trim((string) ($data['auth_name'] ?? '')), 'phone' => trim((string) ($data['auth_phone'] ?? $data['phone'] ?? '')), 'whatsapp' => (bool) ($data['whatsapp_updates'] ?? false)]),
        ];

        // ─── Credit and/or a voucher covered all of it: no gateway, the order exists now ───
        if ($due === 0) {
            // Named for what paid most of it; a guest can only get here with a voucher.
            $paidWith = $voucherDebited > $creditDebited ? 'voucher' : 'store_credit';
            try {
                $session = PaymentSession::create([
                    'id' => 'payses_' . Str::random(20), 'reference' => $reference, 'provider' => $paidWith, 'method' => $paidWith,
                    'kind' => 'order', 'status' => 'pending', 'amount' => 0, 'currency_code' => 'usd', 'email' => $email,
                    'customer_id' => $customer?->id, 'cart_snapshot' => $snapshot,
                ]);
                Payments::remember($reference);
                PaymentOutcomes::apply($session, new StatusResult($reference, StatusResult::PAID, $paidWith));
            } catch (\Throwable $e) {
                Log::error('[payments initiate] store credit order failed: ' . $e->getMessage(), ['exception' => $e]);
                if (empty($session) || ! $session->fresh()?->order_id) {
                    $giveBack('checkout_start_failed_refund');
                    if (! empty($session)) $session->update(['status' => 'failed']);

                    return response()->json(['error' => 'Could not place the order. Nothing was taken — please try again.'], 500);
                }
            }
            $order = Order::find($session->fresh()->order_id);

            return [
                'reference' => $reference, 'session_id' => $session->id, 'paid' => true,
                'redirect_url' => null, 'browser_url' => null, 'instruction' => null, 'popup' => null,
                'return_path' => '/checkout/confirmation?order=' . urlencode($order?->order_number ?? $reference),
            ];
        }

        $intent = new PaymentIntent(
            reference: $reference, kind: 'order', amountCents: $due, currency: 'usd',
            email: $email, phone: $phone ?: null, name: $data['auth_name'] ?? null, method: $method,
            description: 'BLESSLUXE order', returnUrl: Payments::returnUrl($reference),
        );

        try {
            [$session, $result] = Payments::start($gateway, $intent, $snapshot, $customer?->id);
        } catch (\Throwable $e) {
            Log::error('[payments initiate] ' . $e->getMessage(), ['gateway' => $gateway->id(), 'exception' => $e]);
            $giveBack('checkout_start_failed_refund');

            return response()->json(['error' => 'Could not start the payment. Please try again.'], 500);
        }
        if (! $session) {
            $giveBack('checkout_start_failed_refund');

            return response()->json(['error' => $result->error], 502);
        }

        return $this->started($session, $result->redirectUrl, $result->instruction);
    }

    /**
     * POST /api/store/payments/{gateway}/webhook — a provider's server-to-server
     * callback. The gateway authenticates it; anything it can't verify is dropped.
     */
    public function webhook(Request $request, string $gateway)
    {
        $g = Payments::gateway($gateway);
        if (! $g) return response('unknown gateway', 404);

        try {
            $status = $g->webhook($request);
            if (! $status) return response()->json(['error' => 'rejected'], 400);

            $session = PaymentSession::where('reference', $status->reference)->first();
            if (! $session) {
                Log::warning('[payments webhook] no session for reference', ['gateway' => $gateway, 'reference' => $status->reference]);

                return response('OK');
            }
            PaymentOutcomes::apply($session, $status);

            return response('OK');
        } catch (\Throwable $e) {
            Log::error("[payments webhook {$gateway}] " . $e->getMessage(), ['exception' => $e]);

            return response('error', 500);
        }
    }

    /**
     * GET /api/store/payments/return?reference=…
     * The customer is back from a gateway. Never trust the URL for state: look
     * the session up, ask the gateway once, then send them on.
     */
    public function return(Request $request)
    {
        $reference = (string) $request->query('reference', '');
        $session = $reference !== '' ? PaymentSession::where('reference', $reference)->first() : null;
        if (! $session) return redirect('/cart');

        try {
            $session = Payments::refresh($session, force: true);
        } catch (\Throwable $e) {
            // A poll can fail; the return page keeps polling.
        }

        if ($session->status === 'paid' && $session->order_id) {
            $order = Order::find($session->order_id);

            return redirect('/checkout/confirmation?order=' . urlencode($order?->order_number ?? $reference));
        }

        return redirect('/checkout/return?reference=' . urlencode($reference));
    }

    /** GET /api/store/payments/status/{reference} — polled by the return page while pending. */
    public function closed(string $reference)
    {
        // Only the browser that started a payment may close it.
        if (! in_array($reference, Payments::mine(), true)) return response()->json(['error' => 'Not found'], 404);
        $session = PaymentSession::where('reference', $reference)->first();
        if (! $session) return response()->json(['error' => 'Not found'], 404);
        $session = Payments::abandon($session);

        return ['status' => $session->status, 'order_id' => $session->order_id];
    }

    public function status(string $reference)
    {
        $session = PaymentSession::where('reference', $reference)->first();
        if (! $session) return response()->json(['error' => 'Not found'], 404);
        $session = Payments::refresh($session);
        $gateway = Payments::gateway($session->provider);

        return ['session' => [
            'reference'       => $session->reference,
            'status'          => $session->status,
            'provider'        => $session->provider,
            'provider_label'  => $gateway?->label() ?? ($session->provider === 'store_credit' ? 'Store credit' : ucfirst($session->provider)),
            'method'          => $session->method,
            'provider_status' => $session->provider_status,
            'instruction'     => $session->status === 'pending' ? (($session->provider_meta ?? [])['instruction'] ?? null) : null,
            // What the gateway said when it failed, in its words (e.g. "Transaction failed").
            'reason'          => in_array($session->status, ['failed', 'cancelled'], true) ? (($session->provider_meta ?? [])['error_message'] ?? null) : null,
            'amount'          => $session->amount,
            'currency_code'   => $session->currency_code,
            // order | credit_topup | gift_voucher | … — where the return page sends them next.
            'kind'            => $session->kind,
            'order_id'        => $session->order_id,
            'updated_at'      => optional($session->updated_at)->toIso8601String(),
        ]];
    }

    /**
     * POST /api/store/payments/exclusivity/{exclusivityId}  { option?, phone? }
     * Buys a right, not goods — deliberately outside the cart flow, never an Order.
     */
    public function initiateExclusivity(Request $request, string $exclusivityId)
    {
        $customer = Auth::guard('customer')->user();
        if (! $customer) return response()->json(['error' => 'Sign in first.'], 401);

        $row = DB::table('product_exclusivities')->where('id', $exclusivityId)->first();
        if (! $row) return response()->json(['error' => 'That reservation no longer exists.'], 404);
        // Scoped to the owner — an id alone is never enough.
        $affiliate = Affiliate::where('id', $row->affiliate_id)->where('customer_id', $customer->id)->first();
        if (! $affiliate) return response()->json(['error' => 'That is not yours.'], 403);
        if ($row->status !== Exclusivity::PENDING) return response()->json(['error' => 'That reservation has already been settled.'], 422);
        if (Exclusivity::holderOf($row->product_id)) return response()->json(['error' => 'Another affiliate now holds this piece.'], 409);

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
                reference: $reference, kind: Exclusivity::SESSION_KIND, amountCents: (int) $row->fee_amount, currency: 'usd',
                email: $customer->email, phone: $phone ?: null, method: $method, description: 'BLESSLUXE exclusivity', returnUrl: Payments::returnUrl($reference),
            );
            [$session, $result] = Payments::start($gateway, $intent, [
                'kind' => Exclusivity::SESSION_KIND, 'exclusivity_id' => $exclusivityId,
                'product_id' => $row->product_id, 'affiliate_id' => $row->affiliate_id, 'fee_amount' => (int) $row->fee_amount,
            ], $customer->id);
            if (! $session) return response()->json(['error' => $result->error], 502);

            DB::table('product_exclusivities')->where('id', $exclusivityId)->update(['payment_session_id' => $session->id, 'updated_at' => now()]);

            return $this->started($session, $result->redirectUrl, $result->instruction);
        } catch (\Throwable $e) {
            Log::error('[exclusivity initiate] ' . $e->getMessage());

            return response()->json(['error' => 'Could not start that payment.'], 500);
        }
    }

    /** The shape every start returns. `browser_url` is the old name, kept for stale bundles. */
    private function started(PaymentSession $session, ?string $redirectUrl, ?string $instruction): array
    {
        return [
            'reference'    => $session->reference,
            'session_id'   => $session->id,
            'redirect_url' => $redirectUrl,
            'browser_url'  => $redirectUrl,
            'instruction'  => $instruction,
            'return_path'  => '/checkout/return?reference=' . urlencode($session->reference),
            // Set when the gateway's checkout should open in a pop-up over our page instead of
            // taking the shopper away: the checkout loads `script` and opens `redirect_url` in it.
            'popup'        => $redirectUrl && ($script = Payments::popupScript($session->provider)) ? ['script' => $script, 'done_url' => Payments::returnUrl($session->reference)] : null,
        ];
    }
}
