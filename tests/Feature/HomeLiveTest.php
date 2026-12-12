<?php

namespace Tests\Feature;

use App\Services\HomeLive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The live panel beside the home page's hero: real activity only, and nobody's name.
 */
class HomeLiveTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): void
    {
        DB::table('products')->insert(['id' => 'p1', 'title' => 'Silk Gown', 'handle' => 'silk-gown', 'thumbnail' => '/storage/products/g.jpg', 'status' => 'published', 'sourcing' => 'local', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->insert(['id' => 'p2', 'title' => 'Linen Suit', 'handle' => 'linen-suit', 'thumbnail' => '/storage/products/s.jpg', 'status' => 'published', 'sourcing' => 'import', 'metadata' => json_encode(['created_by' => 'quick_series']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'v1', 'product_id' => 'p2', 'title' => '38', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customers')->insert(['id' => 'c1', 'email' => 'rudo@example.com', 'first_name' => 'Rudo', 'last_name' => 'Moyo', 'phone' => '0771234567', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customers')->insert(['id' => 'c2', 'email' => 'tari@example.com', 'first_name' => 'Tari', 'last_name' => 'Ncube', 'created_at' => now(), 'updated_at' => now()]);

        DB::table('pack_definitions')->insert(['id' => 'd1', 'product_id' => 'p2', 'title' => 'Linen Suit', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'k1', 'pack_definition_id' => 'd1', 'public_code' => 'SUIT1', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['38', 'paid', 'c1'], ['40', 'reserved', 'c2'], ['42', 'available', null]] as [$size, $status, $who]) {
            DB::table('pack_slots')->insert(['id' => 'slot_' . $size, 'pack_campaign_id' => 'k1', 'variant_id' => 'v1', 'size_label' => $size, 'status' => $status, 'customer_id' => $who, 'created_at' => now(), 'updated_at' => now()]);
        }

        DB::table('orders')->insert(['id' => 'o1', 'order_number' => 'BL-1', 'customer_id' => 'c1', 'email' => 'rudo@example.com', 'total' => 9000, 'subtotal' => 9000, 'status' => 'paid', 'payment_status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_line_items')->insert(['id' => 'l1', 'order_id' => 'o1', 'variant_id' => 'v0', 'product_id' => 'p1', 'title' => 'Silk Gown', 'quantity' => 3, 'unit_price' => 3000]);
        DB::table('orders')->insert(['id' => 'o2', 'order_number' => 'BL-2', 'customer_id' => 'c2', 'email' => 'tari@example.com', 'total' => 3000, 'subtotal' => 3000, 'status' => 'refunded', 'payment_status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_line_items')->insert(['id' => 'l2', 'order_id' => 'o2', 'variant_id' => 'v0', 'product_id' => 'p1', 'title' => 'Silk Gown', 'quantity' => 9, 'unit_price' => 3000]);

        DB::table('product_comments')->insert(['id' => 'r1', 'product_id' => 'p1', 'customer_id' => 'c1', 'body' => 'Heavier fabric than I expected, true to size.', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_comments')->insert(['id' => 'r2', 'product_id' => 'p1', 'customer_id' => 'c2', 'body' => 'A review staff hid from the page.', 'hidden_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_ratings')->insert(['id' => 'rt1', 'product_id' => 'p1', 'customer_id' => 'c1', 'stars' => 4, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('affiliates')->insert(['id' => 'a1', 'code' => 'SHINGI', 'first_name' => 'Shingi', 'last_name' => 'Zulu', 'email' => 'shingi@example.com', 'status' => 'active', 'storefront_title' => 'Shingi\'s Closet', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('affiliate_sales')->insert(['id' => 's1', 'affiliate_id' => 'a1', 'order_id' => 'o1', 'order_total' => 9000, 'base_total' => 9000, 'commission_amount' => 777, 'currency_code' => 'usd', 'status' => 'pending', 'created_at' => now()]);
        Cache::flush();
    }

    #[Test]
    public function a_quiet_shop_gets_no_panel_rather_than_a_padded_one(): void
    {
        $this->getJson('/api/store/home/live')->assertOk()->assertJsonPath('items', []);
    }

    #[Test]
    public function the_feed_is_the_shops_real_activity_and_names_nobody(): void
    {
        $this->shop();
        $items = collect($this->getJson('/api/store/home/live')->assertOk()->json('items'));
        $kind = fn (string $k) => $items->where('kind', $k)->values();

        // A size someone holds or has paid for shows two initials — a hold is how everyone joins now; an open one shows nothing.
        $this->assertEqualsCanonicalizing([['RM', '38', '/shop/series/SUIT1'], ['TN', '40', '/shop/series/SUIT1']], $kind('joined')->map(fn ($i) => [$i['who'], $i['size'], $i['to']])->all());
        // The series says what is true: two of three taken, one still open.
        $this->assertSame([2, 3, 1], [$kind('filling')[0]['paid'], $kind('filling')[0]['total'], $kind('filling')[0]['needs']]);
        // A review is shown as its own page shows it; a hidden one is not shown.
        $this->assertSame([['Rudo M.', 4, '/shop/silk-gown']], $kind('review')->map(fn ($i) => [$i['who'], $i['stars'], $i['to']])->all());
        // Top buyers: initials and a count — and a refunded order counts for nothing.
        $this->assertSame([['RM', 3, 1]], $kind('buyer')->map(fn ($i) => [$i['who'], $i['pieces'], $i['rank']])->all());
        // An affiliate is their shop's public name and its place — never a figure.
        $this->assertSame(['Shingi\'s Closet', '/affiliate/shop/SHINGI'], [$kind('affiliate')[0]['who'], $kind('affiliate')[0]['to']]);
        // What sold names the piece.
        $this->assertSame('Silk Gown', $kind('sold')[0]['title']);

        $all = json_encode($items);
        foreach (['Moyo', 'Ncube', 'Zulu', 'example.com', '0771234567', '777', 'c1', 'hid from'] as $private) $this->assertStringNotContainsString($private, $all);
    }
}
