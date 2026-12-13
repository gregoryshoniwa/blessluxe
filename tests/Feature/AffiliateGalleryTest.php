<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The affiliate's "Pick from BLESSLUXE" gallery filters like the shop: department and
 * category, series or single, where it ships from, in my shop or not, price, and sort.
 */
class AffiliateGalleryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('customers')->insert(['id' => 'cust_jane', 'email' => 'jane@test.test', 'password' => bcrypt('x'), 'first_name' => 'Jane', 'last_name' => 'Moyo', 'loyalty_points' => 0, 'created_at' => now(), 'updated_at' => now()]);
        Affiliate::create(['id' => 'aff_1', 'code' => 'JANE10', 'email' => 'jane@test.test', 'first_name' => 'Jane', 'commission_rate' => 20, 'status' => 'active', 'customer_id' => 'cust_jane']);
        Affiliate::create(['id' => 'aff_2', 'code' => 'TOM20', 'email' => 'tom@test.test', 'first_name' => 'Tom', 'commission_rate' => 20, 'status' => 'active']);
        DB::table('headings')->insert([
            ['id' => 'h_w', 'name' => 'Women', 'handle' => 'women', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'h_m', 'name' => 'Men', 'handle' => 'men', 'rank' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'h_k', 'name' => 'Children', 'handle' => 'kids', 'rank' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('catalogues')->insert([
            ['id' => 'c_dress', 'heading_id' => 'h_w', 'name' => 'Dresses', 'handle' => 'dresses', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'c_suit', 'heading_id' => 'h_m', 'name' => 'Suits', 'handle' => 'suits', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'c_empty', 'heading_id' => 'h_k', 'name' => 'Empty', 'handle' => 'empty', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->piece('maxi', 4500, 'c_dress', ['sourcing' => 'local'], 3);
        $this->piece('suit', 9000, 'c_suit', ['sourcing' => 'import'], 2);
        $this->piece('seri', 6000, 'c_dress', ['sourcing' => 'import', 'metadata' => json_encode(['created_by' => 'quick_series'])], 1);
        $this->piece('toms', 1000, 'c_dress', ['owner_affiliate_id' => 'aff_2']);
        DB::table('affiliate_products')->insert(['id' => 'ap_1', 'affiliate_id' => 'aff_1', 'product_id' => 'suit', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function piece(string $id, int $price, string $cat, array $extra, int $daysAgo = 0): void
    {
        DB::table('products')->insert(['id' => $id, 'title' => ucfirst($id), 'handle' => $id, 'status' => 'published', 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()] + $extra);
        DB::table('product_variants')->insert(['id' => "{$id}_M", 'product_id' => $id, 'title' => 'M', 'manage_inventory' => false, 'inventory_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => "{$id}_p", 'variant_id' => "{$id}_M", 'currency_code' => 'usd', 'amount' => $price, 'created_at' => now()]);
        DB::table('product_catalogue_map')->insert(['product_id' => $id, 'catalogue_id' => $cat]);
    }

    private function ids(string $query = ''): array
    {
        return array_column($this->actingAs(Customer::find('cust_jane'), 'customer')
            ->getJson('/api/account/affiliate/gallery' . ($query ? "?$query" : ''))->assertOk()->json('products'), 'id');
    }

    #[Test]
    public function it_filters_and_sorts_like_the_shop_and_never_lists_another_affiliates_own_piece(): void
    {
        $this->assertSame(['seri', 'suit', 'maxi'], $this->ids(), 'newest first; Tom\'s own piece is his');
        $this->assertSame(['seri'], $this->ids('kind=series'));
        $this->assertEqualsCanonicalizing(['suit', 'maxi'], $this->ids('kind=single'));
        $this->assertEqualsCanonicalizing(['seri', 'suit'], $this->ids('where=import'));
        $this->assertSame(['maxi'], $this->ids('where=local'));
        $this->assertSame(['suit'], $this->ids('picked=mine'));
        $this->assertEqualsCanonicalizing(['seri', 'maxi'], $this->ids('picked=not'));
        $this->assertSame(['seri'], $this->ids('min_price=5000&max_price=8000'));
        $this->assertSame(['suit'], $this->ids('heading=h_m'));
        $this->assertSame(['maxi'], $this->ids('catalogue=c_dress&where=local'));
        $this->assertSame(['maxi', 'seri', 'suit'], $this->ids('sort=price-asc'));
        $this->assertSame(['suit', 'seri', 'maxi'], $this->ids('sort=price-desc'));
    }

    #[Test]
    public function it_offers_only_departments_and_categories_that_hold_something(): void
    {
        $res = $this->actingAs(Customer::find('cust_jane'), 'customer')->getJson('/api/account/affiliate/gallery')->assertOk();

        $this->assertSame(1, $res->json('picked'));
        $this->assertSame(['Women', 'Men'], array_column($res->json('headings'), 'name'));
        $this->assertSame([['id' => 'c_dress', 'name' => 'Dresses', 'count' => 2]], $res->json('headings.0.catalogues'), 'Tom\'s own piece is not counted');
    }
}
