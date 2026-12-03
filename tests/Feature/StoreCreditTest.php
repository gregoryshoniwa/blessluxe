<?php

namespace Tests\Feature;

use App\Mail\GiftVoucherMail;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentSession;
use App\Models\User;
use App\Services\GiftVouchers;
use App\Services\OrderRefunds;
use App\Services\PaymentOutcomes;
use App\Services\Payments\StatusResult;
use App\Services\StoreCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Store credit is money paid in advance: it goes in through a gateway or a
 * gift voucher, comes out only at this checkout, and never moves between
 * accounts or back out as cash. These tests pin that shape.
 */
class StoreCreditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paynow' => [], 'services.velocityafrica' => [], 'services.blessedpay' => []]);   // no gateway unless a test says so
        Mail::fake();
        foreach (['cust_1' => 'Rudo', 'cust_2' => 'Tendai'] as $id => $name) {
            DB::table('customers')->insert(['id' => $id, 'email' => "$id@test.test", 'password' => bcrypt('x'), 'first_name' => $name, 'last_name' => 'Moyo', 'loyalty_points' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Dress', 'handle' => 'dress', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'M', 'manage_inventory' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 4500, 'created_at' => now()]);
    }

    private function on(array $extra = []): void { StoreCredit::setConfig(['enabled' => true, 'vouchers' => true] + $extra); }

    private function as(string $id): static { Auth::forgetGuards(); return $this->actingAs(Customer::find($id), 'customer'); }

    private function pay(string $kind, int $amount, ?string $customerId, array $snap = []): PaymentSession
    {
        static $n = 0; $n++;

        return PaymentSession::create(['id' => "payses_$n", 'reference' => "BL-TEST-$n", 'provider' => 'paynow', 'kind' => $kind, 'status' => 'pending',
            'amount' => $amount, 'currency_code' => 'usd', 'email' => 'p@test.test', 'customer_id' => $customerId, 'cart_snapshot' => $snap + ['kind' => $kind]]);
    }

    private function paid(PaymentSession $s): void { PaymentOutcomes::apply($s, new StatusResult($s->reference, StatusResult::PAID)); }

    private function bag(): void { $this->postJson('/api/store/cart/line-items', ['variant_id' => 'var_1', 'quantity' => 1])->assertSuccessful(); }

    // ─── Off by default ────────────────────────────────────────────────────

    #[Test]
    public function it_ships_switched_off_and_nothing_works_until_staff_turn_it_on(): void
    {
        $this->assertFalse($this->getJson('/api/store/credit/options')->json('credit.enabled'));
        $this->as('cust_1')->postJson('/api/account/credit/topup', ['amount' => 1000])->assertStatus(422);
        $this->postJson('/api/store/vouchers', ['amount' => 2000, 'recipient_name' => 'T', 'recipient_email' => 't@test.test', 'buyer_name' => 'R', 'email' => 'r@test.test'])->assertStatus(422);

        // Credit that somehow exists still can't be spent while it's off.
        StoreCredit::credit('cust_1', 5000, 'topup', 'k1');
        $this->assertSame(0, StoreCredit::usable(Customer::find('cust_1'), 5000, 4500));
    }

    // ─── Getting it in ─────────────────────────────────────────────────────

    #[Test]
    public function a_paid_top_up_lands_once_however_often_the_gateway_says_so(): void
    {
        $this->on();
        $s = $this->pay(StoreCredit::TOPUP_KIND, 2000, 'cust_1');

        $this->paid($s);
        $this->paid($s->fresh());

        $this->assertSame(2000, StoreCredit::balance('cust_1'));
        $this->assertSame(1, DB::table('store_credit_ledger')->count());
        // Money in advance is not a sale: no order, no Bees.
        $this->assertSame(0, Order::count());
        $this->assertSame(0, (int) DB::table('customers')->where('id', 'cust_1')->value('loyalty_points'));
    }

    #[Test]
    public function a_top_up_is_held_to_the_limits_and_needs_an_account(): void
    {
        $this->on(['max_balance' => 10000, 'min_topup' => 500, 'max_topup' => 8000]);

        $this->postJson('/api/account/credit/topup', ['amount' => 1000])->assertStatus(401);
        $this->as('cust_1')->postJson('/api/account/credit/topup', ['amount' => 100])->assertStatus(422);
        $this->postJson('/api/account/credit/topup', ['amount' => 9000])->assertStatus(422);

        StoreCredit::credit('cust_1', 6000, 'topup', 'k1');
        $this->postJson('/api/account/credit/topup', ['amount' => 5000])->assertStatus(422)->assertJsonValidationErrors('amount');   // 6000 + 5000 > 10000
        // Inside every limit, the only thing missing is a gateway.
        $this->postJson('/api/account/credit/topup', ['amount' => 4000])->assertStatus(503);
    }

    // ─── Spending it ───────────────────────────────────────────────────────

    #[Test]
    public function credit_that_covers_the_whole_order_places_it_without_a_gateway(): void
    {
        $this->on();
        StoreCredit::credit('cust_1', 6000, 'topup', 'k1');
        $this->as('cust_1'); $this->bag();

        $r = $this->postJson('/api/store/payments/initiate', ['email' => 'cust_1@test.test', 'credit_to_use' => 99999, 'auth_name' => 'Rudo Moyo'])->assertOk();

        $this->assertTrue($r->json('paid'));
        $order = Order::first();
        $this->assertSame([4500, 'paid', 'store_credit', 4500], [$order->total, $order->payment_status, $order->payment_method, $order->metadata['credit_debited']]);
        $this->assertStringContainsString($order->order_number, $r->json('return_path'));
        $this->assertSame(1500, StoreCredit::balance('cust_1'));       // only what the order cost
        $this->assertSame(0, DB::table('cart_line_items')->count());
    }

    #[Test]
    public function part_credit_still_needs_a_gateway_and_takes_nothing_when_there_is_none(): void
    {
        $this->on();
        StoreCredit::credit('cust_1', 2000, 'topup', 'k1');
        $this->as('cust_1'); $this->bag();

        $this->postJson('/api/store/payments/initiate', ['email' => 'cust_1@test.test', 'credit_to_use' => 2000])->assertStatus(503);

        $this->assertSame(2000, StoreCredit::balance('cust_1'));
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function a_guest_has_no_credit_to_spend(): void
    {
        $this->on();
        $this->bag();

        // Asking for credit changes nothing: the whole amount still needs a gateway.
        $this->postJson('/api/store/payments/initiate', ['email' => 'g@test.test', 'credit_to_use' => 4500])->assertStatus(503);
        $this->getJson('/api/account/credit')->assertStatus(401);
    }

    #[Test]
    public function credit_put_towards_a_payment_that_fails_comes_back_once_and_is_taken_again_if_it_pays_late(): void
    {
        $this->on();
        StoreCredit::credit('cust_1', 2000, 'topup', 'k1');
        StoreCredit::debit('cust_1', 2000, 'order', 'order-X', 'X');
        $s = $this->pay('order', 2500, 'cust_1', ['items' => [['variant_id' => 'var_1', 'quantity' => 1, 'unit_price' => 4500, 'metadata' => null]], 'subtotal' => 4500, 'total' => 4500, 'credit_debited' => 2000]);

        PaymentOutcomes::apply($s, new StatusResult($s->reference, StatusResult::FAILED));
        PaymentOutcomes::apply($s->fresh(), new StatusResult($s->reference, StatusResult::FAILED));
        $this->assertSame(2000, StoreCredit::balance('cust_1'));

        $this->paid($s->fresh());                                       // the shopper approved the prompt after all
        $this->assertSame(0, StoreCredit::balance('cust_1'));
        $this->assertSame(4500, Order::first()->total);                 // the order is worth the goods, not the gateway's share
    }

    #[Test]
    public function refunding_an_order_sends_its_credit_back_to_credit_once(): void
    {
        $this->on();
        StoreCredit::credit('cust_1', 5000, 'topup', 'k1');
        $this->as('cust_1'); $this->bag();
        $this->postJson('/api/store/payments/initiate', ['email' => 'cust_1@test.test', 'credit_to_use' => 4500])->assertOk();
        $this->assertSame(500, StoreCredit::balance('cust_1'));

        OrderRefunds::refund(Order::first(), 'changed mind');
        OrderRefunds::refund(Order::first()->fresh(), 'changed mind');

        $this->assertSame(5000, StoreCredit::balance('cust_1'));
    }

    // ─── Gift vouchers ─────────────────────────────────────────────────────

    private function voucher(int $amount = 3000): object
    {
        $id = GiftVouchers::create(['amount' => $amount, 'recipient_name' => 'Tendai', 'recipient_email' => 'cust_2@test.test', 'message' => 'Happy birthday', 'buyer_name' => 'Rudo', 'buyer_email' => 'cust_1@test.test'], 'cust_1');
        $s = $this->pay(GiftVouchers::SESSION_KIND, $amount, 'cust_1', ['voucher_id' => $id]);
        $this->paid($s); $this->paid($s->fresh());

        return DB::table('gift_vouchers')->where('id', $id)->first();
    }

    #[Test]
    public function a_paid_voucher_goes_live_and_is_emailed_to_the_recipient_and_the_buyer_once(): void
    {
        $this->on();
        $v = $this->voucher();

        $this->assertSame('active', $v->status);
        $this->assertMatchesRegularExpression('/^BL-[2-9A-Z]{4}-[2-9A-Z]{4}-[2-9A-Z]{4}$/', $v->code);
        Mail::assertSent(GiftVoucherMail::class, 2);
        Mail::assertSent(GiftVoucherMail::class, fn ($m) => $m->hasTo('cust_2@test.test') && ! $m->forBuyer);
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function an_unpaid_voucher_is_worth_nothing(): void
    {
        $this->on();
        $id = GiftVouchers::create(['amount' => 3000, 'recipient_name' => 'T', 'recipient_email' => 't@test.test', 'buyer_name' => 'R', 'buyer_email' => 'r@test.test'], null);
        $code = DB::table('gift_vouchers')->where('id', $id)->value('code');

        $this->as('cust_2')->postJson('/api/account/credit/redeem', ['code' => $code])->assertStatus(422);
        $this->assertSame(0, StoreCredit::balance('cust_2'));
    }

    #[Test]
    public function a_voucher_becomes_credit_on_one_account_exactly_once(): void
    {
        $this->on();
        $v = $this->voucher(3000);

        // Typed sloppily: lower case, spaces, no dashes.
        $typed = strtolower(str_replace('-', ' ', $v->code));
        $this->as('cust_2')->postJson('/api/account/credit/redeem', ['code' => $typed])->assertOk()->assertJsonPath('balance', 3000);

        $again = $this->postJson('/api/account/credit/redeem', ['code' => $v->code])->assertStatus(422)->json('error');
        $wrong = $this->postJson('/api/account/credit/redeem', ['code' => 'BL-AAAA-BBBB-CCCC'])->assertStatus(422)->json('error');
        $this->assertSame($again, $wrong);                              // a guesser learns nothing about which codes exist
        $this->as('cust_1')->postJson('/api/account/credit/redeem', ['code' => $v->code])->assertStatus(422);

        $this->assertSame([3000, 0], [StoreCredit::balance('cust_2'), StoreCredit::balance('cust_1')]);
    }

    #[Test]
    public function a_voucher_that_would_break_the_cap_is_refused_and_keeps(): void
    {
        $this->on(['max_balance' => 5000]);
        $v = $this->voucher(3000);
        StoreCredit::credit('cust_2', 4000, 'topup', 'k2');

        $this->as('cust_2')->postJson('/api/account/credit/redeem', ['code' => $v->code])->assertStatus(422);

        $this->assertSame('active', DB::table('gift_vouchers')->where('id', $v->id)->value('status'));
        $this->assertSame(4000, StoreCredit::balance('cust_2'));
    }

    // ─── The shape that keeps it lawful ────────────────────────────────────

    #[Test]
    public function there_is_no_way_to_send_credit_to_someone_or_take_it_out(): void
    {
        $uris = collect(Route::getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($u) => str_contains($u, 'credit') || str_contains($u, 'voucher'))->values()->all();
        sort($uris);

        // Adding a route here is a legal decision, not a feature. See App\Services\StoreCredit.
        $this->assertSame([
            'api/account/credit', 'api/account/credit/redeem', 'api/account/credit/topup',
            'api/admin/store-credit', 'api/store/credit/options', 'api/store/vouchers',
            // Reads what a typed code is worth at checkout (Dec 2026). It moves nothing:
            // a voucher is spent only as part of paying for an order here.
            'api/store/vouchers/check',
        ], array_values(array_unique($uris)));

        // And a voucher can only be bought through a gateway — never with credit or Bees.
        $this->on();
        StoreCredit::credit('cust_1', 9000, 'topup', 'k1');
        $this->as('cust_1')->postJson('/api/store/vouchers', ['amount' => 2000, 'recipient_name' => 'T', 'recipient_email' => 't@test.test', 'buyer_name' => 'R', 'email' => 'r@test.test', 'credit_to_use' => 2000])->assertStatus(503);
        $this->assertSame(9000, StoreCredit::balance('cust_1'));
        $this->assertSame(0, DB::table('gift_vouchers')->count());       // the unpaid voucher was cleared away
    }

    #[Test]
    public function staff_set_the_limits_inside_fixed_bounds_and_see_what_is_owed(): void
    {
        $this->on();
        $v = $this->voucher(3000);
        StoreCredit::credit('cust_1', 1500, 'topup', 'k1');
        Auth::forgetGuards();
        $admin = $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => bcrypt('secret')]), 'web');

        $admin->getJson('/api/admin/store-credit')->assertOk()->assertJsonPath('outstanding.credit', 1500)->assertJsonPath('outstanding.vouchers', 3000);
        $admin->putJson('/api/admin/store-credit', ['max_balance' => 99999999])->assertStatus(422);
        $admin->putJson('/api/admin/store-credit', ['max_balance' => 30000, 'enabled' => false])->assertOk()->assertJsonPath('settings.max_balance', 30000)->assertJsonPath('settings.enabled', false);
    }
}
