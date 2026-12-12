<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentSession;
use App\Models\User;
use App\Services\AffiliateOwn;
use App\Services\OrderRefunds;
use App\Services\PaymentOutcomes;
use App\Services\Payments\StatusResult;
use App\Services\StoreCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An affiliate's OWN pieces: listed with the quick form, shown in their shop only, sold
 * through our checkout, and the whole sale is theirs — on payment for an import, on the
 * buyer's collection reference for a piece in Zimbabwe. No commission, no Bees.
 */
class AffiliateOwnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'services.paynow' => [], 'services.velocityafrica' => [], 'services.blessedpay' => [], 'services.google_ai.key' => 'k']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        Mail::fake();
        foreach (['cust_jane' => 'Jane', 'cust_buyer' => 'Rudo'] as $id => $name) {
            DB::table('customers')->insert(['id' => $id, 'email' => "$id@test.test", 'password' => bcrypt('x'), 'first_name' => $name, 'last_name' => 'Moyo', 'loyalty_points' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        Affiliate::create(['id' => 'aff_1', 'code' => 'JANE10', 'email' => 'cust_jane@test.test', 'first_name' => 'Jane', 'commission_rate' => 20, 'status' => 'active', 'customer_id' => 'cust_jane']);
        Affiliate::create(['id' => 'aff_2', 'code' => 'TOM20', 'email' => 'tom@test.test', 'first_name' => 'Tom', 'commission_rate' => 20, 'status' => 'active']);
        DB::table('headings')->insert(['id' => 'h_w', 'name' => 'Women', 'handle' => 'women', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insert(['id' => 'c_w', 'heading_id' => 'h_w', 'name' => 'Dresses', 'handle' => 'dresses', 'created_at' => now(), 'updated_at' => now()]);
        AffiliateOwn::setConfig(['enabled' => true, 'ai_cents' => 10]);
    }

    private function jane(): static { Auth::forgetGuards(); return $this->actingAs(Customer::find('cust_jane'), 'customer'); }

    /** Jane lists a piece of her own with the quick form. */
    private function listPiece(string $sourcing = 'local', array $extra = []): string
    {
        return $this->jane()->post('/api/account/affiliate/own/quick/products', $extra + [
            'title' => 'Ankara Wrap Dress', 'cost' => 20, 'margin' => 50, 'sourcing' => $sourcing, 'publish' => '1',
            'sizes' => json_encode(['M']), 'stock' => json_encode(['M' => 3]), 'catalogue_ids' => json_encode(['c_w']),
            'supplier' => json_encode(['name' => 'Mbare Fabrics', 'phone' => '0771000000']),
            'images' => [UploadedFile::fake()->image('a.jpg', 600, 800)],
        ], ['Accept' => 'application/json'])->assertOk()->json('product_id');
    }

    private function pay(string $n, ?string $customerId = null): Order
    {
        $lines = DB::table('cart_line_items')->get();
        $items = $lines->map(fn ($l) => ['variant_id' => $l->variant_id, 'quantity' => (int) $l->quantity, 'unit_price' => (int) $l->unit_price, 'metadata' => json_decode((string) $l->metadata, true)])->all();
        $total = (int) $lines->sum(fn ($l) => $l->unit_price * $l->quantity);
        $session = PaymentSession::create(['id' => "payses_$n", 'reference' => "BL-PS-$n", 'provider' => 'paynow', 'kind' => 'order', 'status' => 'pending',
            'amount' => $total, 'currency_code' => 'usd', 'email' => 'buyer@test.test', 'customer_id' => $customerId,
            'cart_snapshot' => ['cart_id' => $lines->first()->cart_id, 'subtotal' => $total, 'discount_total' => 0, 'total' => $total, 'contact' => ['name' => 'Rudo Moyo'], 'items' => $items]]);
        PaymentOutcomes::apply($session, new StatusResult($session->reference, StatusResult::PAID));
        DB::table('cart_line_items')->delete();

        return Order::find($session->fresh()->order_id);
    }

    #[Test]
    public function her_own_piece_is_hers_live_in_her_shop_only_with_her_supplier_kept_apart(): void
    {
        $id = $this->listPiece();

        $p = DB::table('products')->where('id', $id)->first();
        $this->assertSame(['aff_1', 'published'], [$p->owner_affiliate_id, $p->status]);
        $this->assertSame('aff_1', DB::table('suppliers')->where('id', $p->supplier_id)->value('affiliate_id'));
        // Staff's own supplier list doesn't pick hers up; her form lists only hers.
        $opts = $this->jane()->getJson('/api/account/affiliate/own/quick/series/options')->assertOk()->json();
        $this->assertSame(['Mbare Fabrics'], array_column($opts['suppliers'], 'name'));
        $this->assertTrue($opts['reader'], 'the form must be told the AI reader is there, or it hides every AI button');

        // Not in the main shop…
        Auth::forgetGuards();
        $this->app['auth']->guard('customer')->logout();
        $this->flushSession();
        $this->assertNotContains($id, $this->getJson('/api/store/products')->assertOk()->json('products.*.id'));
        // …nor in another affiliate's, but in hers — at her price, with nobody's markup on it.
        $this->postJson('/api/store/affiliate/resolve', ['code' => 'TOM20'])->assertOk();
        $this->assertNotContains($id, $this->getJson('/api/store/products')->json('products.*.id'));
        $this->postJson('/api/store/affiliate/resolve', ['code' => 'JANE10'])->assertOk();
        $this->assertContains($id, $this->getJson('/api/store/products')->json('products.*.id'));
    }

    #[Test]
    public function a_piece_in_zimbabwe_is_hers_when_she_enters_the_buyers_collection_reference(): void
    {
        $id = $this->listPiece('local');
        $variant = DB::table('product_variants')->where('product_id', $id)->value('id');
        Auth::forgetGuards(); $this->app['auth']->guard('customer')->logout();
        $this->postJson('/api/store/affiliate/resolve', ['code' => 'JANE10'])->assertOk();
        $this->postJson('/api/store/cart/line-items', ['variant_id' => $variant, 'quantity' => 2])->assertOk();
        $order = $this->pay('a', 'cust_buyer');

        // $20 + 50% = $30 a piece; two = $60, all of it hers — but not yet.
        $sale = DB::table('affiliate_own_sales')->first();
        $this->assertSame([6000, 'awaiting_collection'], [(int) $sale->amount, $sale->status]);
        $this->assertSame(0, (int) Affiliate::find('aff_1')->total_earnings);
        $this->assertSame(0, DB::table('affiliate_sales')->count(), 'no commission is worked out on her own piece');
        // The buyer earns no Bees on it, and holds the reference on their order line.
        $this->assertSame(0, (int) Customer::find('cust_buyer')->loyalty_points);
        $this->assertSame($sale->collection_code, json_decode(DB::table('order_line_items')->where('order_id', $order->id)->value('metadata'), true)['collection_code']);

        // The desk shows her the piece and its size before anything is hers; looking is not claiming.
        $this->jane()->postJson('/api/account/affiliate/own/collect/find', ['code' => '000000'])->assertStatus(422);
        $found = $this->jane()->postJson('/api/account/affiliate/own/collect/find', ['code' => $sale->collection_code])->assertOk();
        $this->assertSame(['own', 'Ankara Wrap Dress', 'M', 2, 'waiting', 'Rudo'], [$found->json('item.kind'), $found->json('item.title'), $found->json('item.size'), $found->json('item.quantity'), $found->json('item.state'), $found->json('item.buyer.name')]);
        $this->assertSame(0, (int) Affiliate::find('aff_1')->total_earnings);
        $desk = $this->jane()->getJson('/api/account/affiliate/own/collect')->assertOk()->assertJsonPath('waiting_count', 1);
        $this->assertStringNotContainsString($sale->collection_code, $desk->getContent(), 'the desk never lists a reference');
        // A wrong reference does nothing; the right one pays her, once.
        $this->jane()->postJson('/api/account/affiliate/own/claim', ['code' => '000000'])->assertStatus(422);
        $this->assertSame(0, (int) Affiliate::find('aff_1')->total_earnings);
        $this->jane()->postJson('/api/account/affiliate/own/claim', ['code' => $sale->collection_code])->assertOk()->assertJsonPath('sale.status', 'earned');
        $this->jane()->postJson('/api/account/affiliate/own/claim', ['code' => $sale->collection_code])->assertStatus(422);
        $this->assertSame(6000, (int) Affiliate::find('aff_1')->total_earnings);
        $this->assertSame(6000, (int) DB::table('affiliate_sales')->where('affiliate_id', 'aff_1')->value('commission_amount'));

        // Refunding the order takes it back.
        OrderRefunds::refund($order->fresh());
        $this->assertSame('refunded', DB::table('affiliate_own_sales')->value('status'));
        $this->assertSame(0, (int) Affiliate::find('aff_1')->total_earnings);
    }

    #[Test]
    public function an_import_is_hers_on_payment_and_an_open_issue_holds_a_sale(): void
    {
        $id = $this->listPiece('import');
        $variant = DB::table('product_variants')->where('product_id', $id)->value('id');
        Auth::forgetGuards(); $this->app['auth']->guard('customer')->logout();
        $this->postJson('/api/store/cart/line-items', ['variant_id' => $variant, 'quantity' => 1])->assertOk();   // by its link, outside any shop
        $this->pay('b');

        $this->assertSame('earned', DB::table('affiliate_own_sales')->value('status'));
        $this->assertSame(3000, (int) Affiliate::find('aff_1')->total_earnings);

        // A second, local sale with an issue open on it can't be claimed until staff close it.
        $local = $this->listPiece('local', ['title' => 'Kitenge Skirt']);
        Auth::forgetGuards(); $this->app['auth']->guard('customer')->logout();
        $this->postJson('/api/store/cart/line-items', ['variant_id' => DB::table('product_variants')->where('product_id', $local)->value('id'), 'quantity' => 1])->assertOk();
        $this->pay('c');
        $sale = DB::table('affiliate_own_sales')->where('product_id', $local)->first();
        $this->jane()->postJson('/api/account/affiliate/own/issues', ['sale_id' => $sale->id, 'kind' => 'return', 'note' => 'The buyer says it is too small.'])->assertOk()->assertJsonPath('issues.0.status', 'open');
        $this->jane()->postJson('/api/account/affiliate/own/claim', ['code' => $sale->collection_code])->assertStatus(422);

        Auth::forgetGuards();
        $admin = $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => bcrypt('secret')]), 'web');
        $issue = $admin->getJson('/api/admin/affiliate-own')->assertOk()->assertJsonPath('open', 1)->json('issues.0.id');
        $admin->putJson("/api/admin/affiliate-issues/$issue", ['outcome' => 'refunded', 'note' => 'Refunded the buyer.'])->assertOk()->assertJsonPath('open', 0);
        $this->assertSame('refunded', DB::table('affiliate_own_sales')->where('id', $sale->id)->value('status'));
        $this->assertSame(3000, (int) Affiliate::find('aff_1')->total_earnings);
    }

    #[Test]
    public function the_ai_helpers_are_paid_from_her_store_credit_and_given_back_when_they_fail(): void
    {
        $ok = true;
        Http::fake(function () use (&$ok) {
            return $ok ? Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['weight_kg' => 0.6, 'why' => 'a light dress'])]]]]], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20]])
                : Http::response(['error' => ['message' => 'no']], 500);
        });
        $ask = fn () => $this->jane()->postJson('/api/account/affiliate/own/quick/series/weight', ['title' => 'Ankara Wrap Dress']);

        // No credit: nothing is asked of the AI.
        StoreCredit::setConfig(['enabled' => true]);
        $ask()->assertStatus(402)->assertJsonPath('needs', 'funds');
        Http::assertNothingSent();

        StoreCredit::credit('cust_jane', 100, 'topup', 'test:1');
        $ask()->assertOk();
        $this->assertSame(90, StoreCredit::balance('cust_jane'));

        $ok = false;
        $ask()->assertStatus(422);
        $this->assertSame(90, StoreCredit::balance('cust_jane'));
    }

    #[Test]
    public function her_free_ai_credit_pays_for_the_helpers_first_even_while_store_credit_is_off(): void
    {
        Http::fake(fn () => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['weight_kg' => 0.6, 'why' => 'a light dress'])]]]]], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20]]));
        DB::table('customers')->where('id', 'cust_jane')->update(['email_verified_at' => now()]);
        $price = \App\Services\AffiliateOwn::settings()['ai_cents'];

        $r = $this->jane()->postJson('/api/account/affiliate/own/quick/series/weight', ['title' => 'Ankara Wrap Dress'])->assertOk();
        // What the AI cost us is not hers to see.
        $this->assertArrayNotHasKey('ai_cost', $r->json());
        $this->assertSame(100 - $price, \App\Services\AiCredit::balance('cust_jane'));
        $this->assertSame(0, StoreCredit::balance('cust_jane'));
        $this->jane()->getJson('/api/account/affiliate/own')->assertJsonPath('ai.free', 100 - $price);
    }

    #[Test]
    public function it_ships_off_and_only_an_affiliate_can_use_it(): void
    {
        AffiliateOwn::setConfig(['enabled' => false]);
        $this->jane()->getJson('/api/account/affiliate/own/quick/series/options')->assertStatus(403);
        $this->jane()->getJson('/api/account/affiliate/own')->assertOk()->assertJsonPath('enabled', false);

        Auth::forgetGuards();
        $this->actingAs(Customer::find('cust_buyer'), 'customer')->getJson('/api/account/affiliate/own')->assertStatus(404);
    }
}
