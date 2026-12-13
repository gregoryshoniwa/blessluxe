<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\PaymentSession;
use App\Services\AffiliatePricing;
use App\Services\PaymentOutcomes;
use App\Services\Payments\StatusResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What an affiliate earns on BLESSLUXE's own pieces and series (the owner's rule, Dec 2026):
 *
 *     profit         = base price − what the piece cost us
 *     commission     = profit × the affiliate's rate
 *     affiliate gets = commission + their own markup
 *
 * on single pieces and on series sizes alike. No cost on record = no known profit = no commission.
 */
class AffiliateProfitShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paynow' => [], 'services.velocityafrica' => [], 'services.blessedpay' => []]);
        Mail::fake();
        DB::table('products')->insert([
            ['id' => 'prod_1', 'title' => 'Silk Gown', 'handle' => 'silk-gown', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'prod_2', 'title' => 'Old Coat', 'handle' => 'old-coat', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // The gown costs us $60 and sells at $90: $30 profit. The coat has no cost on record.
        DB::table('product_variants')->insert([
            ['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'M', 'cost_price' => 6000, 'manage_inventory' => false, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'var_2', 'product_id' => 'prod_2', 'title' => 'M', 'cost_price' => null, 'manage_inventory' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('variant_prices')->insert([
            ['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 9000, 'created_at' => now()],
            ['id' => 'vp_2', 'variant_id' => 'var_2', 'currency_code' => 'usd', 'amount' => 5000, 'created_at' => now()],
        ]);
        Affiliate::create(['id' => 'aff_1', 'code' => 'JANE10', 'email' => 'jane@example.test', 'first_name' => 'Jane', 'commission_rate' => 20, 'status' => 'active']);
    }

    /** Pay for what is in this browser's bag through a gateway. */
    private function pay(string $n): void
    {
        $lines = DB::table('cart_line_items')->get();
        $items = $lines->map(fn ($l) => ['variant_id' => $l->variant_id, 'quantity' => (int) $l->quantity, 'unit_price' => (int) $l->unit_price, 'metadata' => json_decode((string) $l->metadata, true)])->all();
        $total = (int) $lines->sum(fn ($l) => $l->unit_price * $l->quantity);
        $session = PaymentSession::create(['id' => "payses_$n", 'reference' => "BL-PS-$n", 'provider' => 'paynow', 'kind' => 'order', 'status' => 'pending',
            'amount' => $total, 'currency_code' => 'usd', 'email' => 'buyer@test.test',
            'cart_snapshot' => ['cart_id' => $lines->first()->cart_id, 'subtotal' => $total, 'discount_total' => 0, 'total' => $total, 'contact' => ['name' => 'Tendai Ncube'], 'items' => $items]]);
        PaymentOutcomes::apply($session, new StatusResult($session->reference, StatusResult::PAID));
        DB::table('cart_line_items')->delete();
    }

    #[Test]
    public function the_share_is_of_the_profit_never_of_the_price(): void
    {
        $this->assertSame(3000, AffiliatePricing::profitOn(9000, 6000));
        $this->assertSame(6000, AffiliatePricing::profitOn(9000, 6000, 2));
        $this->assertSame(0, AffiliatePricing::profitOn(9000, null), 'no cost on record: the profit is not known');
        $this->assertSame(0, AffiliatePricing::profitOn(5000, 6000), 'sold under cost: nothing, never a negative');
        $this->assertSame(600, AffiliatePricing::commissionOn(3000, 20));
    }

    #[Test]
    public function a_piece_sold_in_her_shop_pays_her_share_of_its_profit_plus_her_markup(): void
    {
        DB::table('affiliate_products')->insert(['id' => 'ap_1', 'affiliate_id' => 'aff_1', 'product_id' => 'prod_1', 'markup_type' => 'amount', 'markup_value' => 500, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/store/affiliate/resolve', ['code' => 'JANE10'])->assertOk();
        $this->postJson('/api/store/cart/line-items', ['variant_id' => 'var_1', 'quantity' => 2])->assertOk();
        $this->pay('a');

        // 2 × ($90 − $60) = $60 profit → 20% = $12, plus her $5 markup twice = $22. Never 20% of $180.
        $sale = DB::table('affiliate_sales')->first();
        $this->assertSame([18000, 1000, 2200], [(int) $sale->base_total, (int) $sale->markup_total, (int) $sale->commission_amount]);
        $this->assertSame(['profit_total' => 6000, 'rate' => 20, 'commission' => 1200], array_map('intval', json_decode($sale->metadata, true)));
        $this->assertSame(2200, (int) Affiliate::find('aff_1')->total_earnings);
    }

    #[Test]
    public function a_piece_with_no_cost_on_record_pays_no_commission(): void
    {
        $this->postJson('/api/store/affiliate/resolve', ['code' => 'JANE10'])->assertOk();
        $this->postJson('/api/store/cart/line-items', ['variant_id' => 'var_2', 'quantity' => 1])->assertOk();
        $this->pay('b');

        $this->assertSame(0, DB::table('affiliate_sales')->count());
        $this->assertSame(0, (int) Affiliate::find('aff_1')->total_earnings);
    }

    #[Test]
    public function a_series_size_taken_in_her_shop_earns_her_the_same_share(): void
    {
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'prod_1', 'title' => 'Gown run', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'GOWN1', 'status' => 'open', 'expires_at' => now()->addDays(3), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_slots')->insert(['id' => 'slot_M', 'pack_campaign_id' => 'camp_1', 'variant_id' => 'var_1', 'size_label' => 'M', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_slots')->insert(['id' => 'slot_L', 'pack_campaign_id' => 'camp_1', 'variant_id' => 'var_1', 'size_label' => 'L', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);

        // A curated shop lists no series until she picks the series' piece; then it lists that one.
        $this->postJson('/api/store/affiliate/resolve', ['code' => 'JANE10'])->assertOk();
        Affiliate::where('id', 'aff_1')->update(['storefront_mode' => 'curated']);
        $this->getJson('/api/store/series')->assertOk()->assertJsonPath('hidden_by_storefront', true)->assertJsonCount(0, 'packs');
        // …and the header's Series link follows the same count, so it never opens an empty page.
        $this->getJson('/api/store/affiliate/active')->assertOk()->assertJsonPath('affiliate.series_count', 0);
        DB::table('affiliate_products')->insert(['id' => 'ap_1', 'affiliate_id' => 'aff_1', 'product_id' => 'prod_1', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/api/store/series')->assertOk()->assertJsonCount(1, 'packs');
        $this->getJson('/api/store/affiliate/active')->assertOk()->assertJsonPath('affiliate.series_count', 1);

        $this->takeSize('GOWN1', 'slot_M');
        $meta = json_decode(DB::table('cart_line_items')->value('metadata'), true);
        $this->assertSame(['JANE10', 9000], [$meta['affiliate_code'], $meta['base_price']]);
        $this->pay('c');

        // $30 profit on the size → 20% = $6. A series has no markup.
        $sale = DB::table('affiliate_sales')->first();
        $this->assertSame([0, 600], [(int) $sale->markup_total, (int) $sale->commission_amount]);

        // Taken outside any affiliate's shop, a size is nobody's.
        $this->postJson('/api/store/affiliate/clear')->assertOk();
        $this->takeSize('GOWN1', 'slot_L');
        $this->assertArrayNotHasKey('affiliate_code', json_decode(DB::table('cart_line_items')->where('metadata->pack_slot_id', 'slot_L')->value('metadata'), true));
    }
}
