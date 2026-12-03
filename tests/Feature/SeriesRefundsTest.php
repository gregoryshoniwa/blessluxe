<?php

namespace Tests\Feature;

use App\Mail\SeriesRefundMail;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentSession;
use App\Models\User;
use App\Services\GiftVouchers;
use App\Services\PaymentOutcomes;
use App\Services\Payments\StatusResult;
use App\Services\SeriesRefunds;
use App\Services\StoreCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A series that doesn't go ahead pays its buyers back by itself — as store
 * credit for an account, as a voucher for a guest — once, and a voucher can
 * then be spent at checkout with no account.
 */
class SeriesRefundsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paynow' => [], 'services.velocityafrica' => [], 'services.blessedpay' => []]);
        Mail::fake();
        DB::table('customers')->insert(['id' => 'cust_1', 'email' => 'rudo@test.test', 'password' => bcrypt('x'), 'first_name' => 'Rudo', 'last_name' => 'Moyo', 'loyalty_points' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Silk Gown', 'handle' => 'silk-gown', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'One size', 'manage_inventory' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 9000, 'created_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'prod_1', 'title' => 'Gown run', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'GOWN1', 'status' => 'open', 'expires_at' => now()->addDays(3), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['S', 'M', 'L'] as $size) {
            DB::table('pack_slots')->insert(['id' => "slot_$size", 'pack_campaign_id' => 'camp_1', 'variant_id' => 'var_1', 'size_label' => $size, 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Hold a size and pay for it through a gateway, as this browser — a guest unless a customer id is given. */
    private function buy(string $size, ?string $customerId = null, string $email = 'guest@test.test', string $name = 'Tendai Ncube'): Order
    {
        static $n = 0; $n++;
        Auth::forgetGuards();
        if ($customerId) $this->actingAs(Customer::find($customerId), 'customer');
        $this->postJson("/api/store/series/GOWN1/slots/slot_$size/reserve")->assertOk();
        $line = DB::table('cart_line_items')->where('metadata->pack_slot_id', "slot_$size")->first();

        $session = PaymentSession::create(['id' => "payses_sr_$n", 'reference' => "BL-SR-$n", 'provider' => 'paynow', 'kind' => 'order', 'status' => 'pending',
            'amount' => 9000, 'currency_code' => 'usd', 'email' => $email, 'customer_id' => $customerId,
            'cart_snapshot' => ['cart_id' => $line->cart_id, 'subtotal' => 9000, 'discount_total' => 0, 'total' => 9000, 'contact' => ['name' => $name],
                'items' => [['variant_id' => 'var_1', 'quantity' => 1, 'unit_price' => 9000, 'metadata' => json_decode($line->metadata, true)]]]]);
        PaymentOutcomes::apply($session, new StatusResult($session->reference, StatusResult::PAID));
        $this->assertSame('paid', DB::table('pack_slots')->where('id', "slot_$size")->value('status'));

        return Order::find($session->fresh()->order_id);
    }

    private function expire(): void { DB::table('pack_campaigns')->update(['expires_at' => now()->subMinute()]); }

    #[Test]
    public function an_expired_series_pays_an_account_back_in_credit_and_a_guest_with_a_voucher_once(): void
    {
        StoreCredit::setConfig(['enabled' => true]);
        $member = $this->buy('S', 'cust_1', 'rudo@test.test', 'Rudo Moyo');
        $this->flushSession();
        $guest = $this->buy('M');
        $this->expire();

        $this->assertSame(['expired' => 1, 'refunded' => 0], SeriesRefunds::sweep());
        $this->assertSame(['expired' => 0, 'refunded' => 0], SeriesRefunds::sweep());           // nothing left to do
        $this->artisan('series:settle')->assertSuccessful();

        // The account: store credit, the bell, and an email. Exactly once.
        $this->assertSame(9000, StoreCredit::balance('cust_1'));
        $this->assertSame(1, DB::table('store_credit_ledger')->where('reason', 'series_refund')->count());
        $this->assertSame(1, DB::table('notifications')->where('kind', 'series_refund')->count());

        // The guest: a live voucher for what they paid, its code in the email.
        $v = DB::table('gift_vouchers')->first();
        $this->assertSame([9000, 9000, 'active', 'refund', 'guest@test.test'], [(int) $v->amount, (int) $v->remaining, $v->status, $v->kind, $v->recipient_email]);
        $this->assertSame(1, DB::table('gift_vouchers')->count());
        Mail::assertSent(SeriesRefundMail::class, fn ($m) => $m->hasTo('guest@test.test') && $m->code === $v->code && $m->amount === '$90.00' && $m->why === 'expired');
        Mail::assertSent(SeriesRefundMail::class, fn ($m) => $m->hasTo('rudo@test.test') && $m->code === null);
        Mail::assertSent(SeriesRefundMail::class, 2);

        // Both orders are refunded, the series is closed, and nobody's initials are left on the board.
        $this->assertSame(['refunded', 'refunded'], [$member->fresh()->status, $guest->fresh()->status]);
        $this->assertSame('closed', DB::table('pack_campaigns')->value('status'));
        $this->assertSame(0, DB::table('pack_slots')->where('status', 'paid')->count());
        $this->assertSame(0, DB::table('pack_slots')->whereNotNull('buyer_initials')->count());
    }

    #[Test]
    public function while_store_credit_is_switched_off_an_account_gets_a_voucher_too(): void
    {
        $this->buy('S', 'cust_1', 'rudo@test.test', 'Rudo Moyo');
        $this->expire();
        SeriesRefunds::sweep();

        // Credit nobody can see or spend would be money lost; a voucher always works at checkout.
        $this->assertSame(0, StoreCredit::balance('cust_1'));
        $this->assertSame(9000, (int) DB::table('gift_vouchers')->where('recipient_email', 'rudo@test.test')->value('remaining'));
    }

    #[Test]
    public function opening_the_page_of_an_expired_series_settles_it_and_staff_cancelling_does_the_same(): void
    {
        $this->buy('S');
        $this->expire();

        // No scheduler needed: whoever looks first closes it and pays everyone back.
        $page = $this->getJson('/api/store/series/GOWN1')->assertOk()->json();
        $this->assertSame('closed', DB::table('pack_campaigns')->value('status'));
        $this->assertSame(1, DB::table('gift_vouchers')->count());
        $this->getJson('/api/store/series/GOWN1')->assertOk();
        $this->assertSame(1, DB::table('gift_vouchers')->count());

        // A second series, cancelled from the admin with someone already in.
        DB::table('pack_campaigns')->insert(['id' => 'camp_2', 'pack_definition_id' => 'def_1', 'public_code' => 'GOWN2', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_slots')->insert(['id' => 'slot_X', 'pack_campaign_id' => 'camp_2', 'variant_id' => 'var_1', 'size_label' => 'X', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        $this->flushSession();
        $this->postJson('/api/store/series/GOWN2/slots/slot_X/reserve')->assertOk();
        $line = DB::table('cart_line_items')->where('metadata->pack_slot_id', 'slot_X')->first();
        $s = PaymentSession::create(['id' => 'payses_c2', 'reference' => 'BL-C2', 'provider' => 'paynow', 'kind' => 'order', 'status' => 'pending', 'amount' => 9000, 'currency_code' => 'usd', 'email' => 'two@test.test',
            'cart_snapshot' => ['cart_id' => $line->cart_id, 'subtotal' => 9000, 'total' => 9000, 'contact' => ['name' => 'Chipo D'], 'items' => [['variant_id' => 'var_1', 'quantity' => 1, 'unit_price' => 9000, 'metadata' => json_decode($line->metadata, true)]]]]);
        PaymentOutcomes::apply($s, new StatusResult('BL-C2', StatusResult::PAID));

        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(), 'web')->postJson('/api/admin/series/campaigns/camp_2/cancel')->assertOk();
        $this->assertSame('cancelled', DB::table('pack_campaigns')->where('id', 'camp_2')->value('status'));
        $this->assertSame(9000, (int) DB::table('gift_vouchers')->where('recipient_email', 'two@test.test')->value('remaining'));
        Mail::assertSent(SeriesRefundMail::class, fn ($m) => $m->hasTo('two@test.test') && $m->why === 'cancelled');
    }

    #[Test]
    public function a_buyer_can_leave_before_it_fills_and_only_their_own_size(): void
    {
        StoreCredit::setConfig(['enabled' => true]);
        $this->buy('S', 'cust_1', 'rudo@test.test', 'Rudo Moyo');

        // Another browser, not signed in: not theirs to give back.
        Auth::forgetGuards();
        $this->flushSession();
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/leave')->assertStatus(403);

        $r = $this->actingAs(Customer::find('cust_1'), 'customer')->postJson('/api/store/series/GOWN1/slots/slot_S/leave')->assertOk()->json('refund');
        $this->assertSame(['credit', 9000], [$r['kind'], $r['cents']]);
        $this->assertSame(9000, StoreCredit::balance('cust_1'));
        // The size is open again for someone else, and the series carries on.
        $this->assertSame(['available', null], [DB::table('pack_slots')->where('id', 'slot_S')->value('status'), DB::table('pack_slots')->where('id', 'slot_S')->value('customer_id')]);
        $this->assertSame('open', DB::table('pack_campaigns')->value('status'));
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/leave')->assertStatus(403);         // not twice

        // Once it is full it has been ordered: nobody leaves.
        foreach (['S', 'M', 'L'] as $size) $this->buy($size, 'cust_1', 'rudo@test.test', 'Rudo Moyo');
        $this->assertSame('filled', DB::table('pack_campaigns')->value('status'));
        $this->actingAs(Customer::find('cust_1'), 'customer')->postJson('/api/store/series/GOWN1/slots/slot_M/leave')->assertStatus(422);
        $this->assertSame(9000, StoreCredit::balance('cust_1'));
    }

    #[Test]
    public function a_series_that_filled_or_was_closed_by_hand_is_never_swept_up(): void
    {
        foreach (['S', 'M', 'L'] as $size) { $this->flushSession(); $this->buy($size); }
        $this->expire();                                                    // the deadline passes AFTER it filled
        $this->assertSame(['expired' => 0, 'refunded' => 0], SeriesRefunds::sweep());
        $this->assertSame('filled', DB::table('pack_campaigns')->value('status'));

        DB::table('pack_campaigns')->update(['status' => 'closed']);        // staff's own decision, not ours
        $this->assertSame(['expired' => 0, 'refunded' => 0], SeriesRefunds::sweep());
        $this->assertSame(0, DB::table('gift_vouchers')->count());
    }

    // ─── Spending a voucher at checkout, with no account ───────────────────

    private function bag(): void { $this->postJson('/api/store/cart/line-items', ['variant_id' => 'var_1', 'quantity' => 1])->assertSuccessful(); }

    private function voucher(int $cents): string
    {
        return GiftVouchers::issueRefund($cents, 'guest@test.test', 'Tendai Ncube', 'test-' . $cents . '-' . uniqid())->code;
    }

    #[Test]
    public function a_guest_pays_with_a_voucher_code_and_what_is_left_stays_on_it(): void
    {
        DB::table('pack_definitions')->delete();                            // an ordinary piece: prod_1 sells singly here
        $code = $this->voucher(15000);

        // What the checkout shows before paying; a wrong code and a used one answer the same.
        $this->postJson('/api/store/vouchers/check', ['code' => strtolower(str_replace('-', ' ', $code))])->assertOk()->assertJson(['balance' => 15000, 'balance_label' => '$150.00']);
        $wrong = $this->postJson('/api/store/vouchers/check', ['code' => 'BL-AAAA-BBBB-CCCC'])->assertStatus(422)->json('error');

        $this->bag();
        $r = $this->postJson('/api/store/payments/initiate', ['email' => 'guest@test.test', 'auth_name' => 'Tendai Ncube', 'voucher_code' => $code])->assertOk()->json();
        $this->assertTrue($r['paid']);                                      // no gateway was needed
        $order = Order::first();
        $this->assertSame(['paid', 9000, 9000, $code, null], [$order->payment_status, (int) $order->total, $order->metadata['voucher_debited'], $order->metadata['voucher_code'], $order->customer_id]);
        $this->assertSame(6000, (int) DB::table('gift_vouchers')->value('remaining'));

        // The $60 left doesn't cover a second piece, and no gateway is switched on to take the rest.
        $this->bag();
        $this->postJson('/api/store/payments/initiate', ['email' => 'guest@test.test', 'voucher_code' => $code])->assertStatus(503);
        $this->assertSame(6000, (int) DB::table('gift_vouchers')->value('remaining'));

        // Refunding the order puts its part back on the same voucher, once.
        \App\Services\OrderRefunds::refund($order->fresh());
        \App\Services\OrderRefunds::refund($order->fresh());
        $this->assertSame(15000, (int) DB::table('gift_vouchers')->value('remaining'));

        // Spent to nothing, it is used up — and says exactly what a wrong code says.
        GiftVouchers::spend($code, 15000, 'k-all');
        $this->assertSame('redeemed', DB::table('gift_vouchers')->value('status'));
        $this->assertSame($wrong, $this->postJson('/api/store/vouchers/check', ['code' => $code])->assertStatus(422)->json('error'));
        $this->bag();
        $this->postJson('/api/store/payments/initiate', ['email' => 'guest@test.test', 'voucher_code' => $code])->assertStatus(422)->assertJsonValidationErrors('voucher_code');
    }

    #[Test]
    public function a_voucher_part_comes_back_when_the_gateway_payment_fails_and_is_taken_again_if_it_then_succeeds(): void
    {
        $code = $this->voucher(4000);
        $session = PaymentSession::create(['id' => 'payses_v', 'reference' => 'BL-V', 'provider' => 'paynow', 'kind' => 'order', 'status' => 'pending', 'amount' => 5000, 'currency_code' => 'usd', 'email' => 'guest@test.test',
            'cart_snapshot' => ['subtotal' => 9000, 'total' => 9000, 'voucher_debited' => GiftVouchers::spend($code, 4000, 'order-BL-V', 'BL-V'), 'voucher_code' => $code,
                'items' => [['variant_id' => 'var_1', 'quantity' => 1, 'unit_price' => 9000, 'metadata' => null]]]]);
        $this->assertSame(0, (int) DB::table('gift_vouchers')->value('remaining'));

        PaymentOutcomes::apply($session, new StatusResult('BL-V', StatusResult::FAILED));
        PaymentOutcomes::apply($session->fresh(), new StatusResult('BL-V', StatusResult::FAILED));
        $this->assertSame([4000, 'active'], [(int) DB::table('gift_vouchers')->value('remaining'), DB::table('gift_vouchers')->value('status')]);

        // The shopper approved the prompt late: the order stands, so the voucher pays its part again.
        PaymentOutcomes::apply($session->fresh(), new StatusResult('BL-V', StatusResult::PAID));
        $this->assertSame(0, (int) DB::table('gift_vouchers')->value('remaining'));
        $this->assertSame(4000, Order::first()->metadata['voucher_debited']);
    }

    #[Test]
    public function a_refund_voucher_can_also_be_loaded_into_store_credit_for_what_is_left_on_it(): void
    {
        StoreCredit::setConfig(['enabled' => true]);
        $code = $this->voucher(9000);
        GiftVouchers::spend($code, 2500, 'k-part');

        $r = GiftVouchers::redeem(Customer::find('cust_1'), $code);
        $this->assertSame([true, 6500, 6500], [$r['ok'], $r['amount'], StoreCredit::balance('cust_1')]);
        // Loaded into credit, it can't also be spent at a checkout — nor given back to.
        $this->assertNull(GiftVouchers::spendable($code));
        GiftVouchers::giveBack($code, 2500, 'k-back');
        $this->assertSame('redeemed', DB::table('gift_vouchers')->value('status'));
    }
}
