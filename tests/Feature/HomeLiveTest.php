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

    #[Test]
    public function a_shop_with_stock_but_no_buyers_still_has_a_panel_made_of_what_the_shop_did(): void
    {
        DB::table('products')->insert(['id' => 'ps', 'title' => 'Linen Suit', 'handle' => 'linen-suit', 'thumbnail' => '/storage/products/s.jpg', 'status' => 'published', 'sourcing' => 'import', 'metadata' => json_encode(['created_by' => 'quick_series']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'vs', 'product_id' => 'ps', 'title' => '38', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vps', 'variant_id' => 'vs', 'currency_code' => 'usd', 'amount' => 9450, 'created_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'ds', 'product_id' => 'ps', 'title' => 'Linen Suit', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        // A new series, an older one, one whose own deadline is in three days, a run that opened by itself, an affiliate's, and one with no size left.
        $series = fn (string $id, array $more = []) => DB::table('pack_campaigns')->insert($more + ['id' => $id, 'pack_definition_id' => 'ds', 'public_code' => strtoupper($id), 'title' => 'Suit ' . $id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['pt', 'pu'] as $id) DB::table('products')->insert(['id' => $id, 'title' => 'Series piece ' . $id, 'handle' => 'series-' . $id, 'thumbnail' => '/storage/products/x.jpg', 'status' => 'published', 'metadata' => json_encode(['created_by' => 'quick_series']), 'created_at' => now()->subDays(40), 'updated_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'dt', 'product_id' => 'pt', 'title' => 'Other', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'du', 'product_id' => 'pu', 'title' => 'Third', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $series('new1');
        $series('old1', ['pack_definition_id' => 'dt', 'created_at' => now()->subDays(40)]);
        $series('soon1', ['pack_definition_id' => 'du', 'created_at' => now()->subDays(40), 'expires_at' => now()->addDays(3)]);
        $series('run2', ['run_of' => 'new1', 'run_no' => 2]);
        $series('aff1', ['owner_affiliate_id' => 'a9']);
        $series('full1');
        foreach (['new1', 'old1', 'soon1', 'run2', 'aff1'] as $id) {
            foreach (['40', '38'] as $size) DB::table('pack_slots')->insert(['id' => "$id-$size", 'pack_campaign_id' => $id, 'variant_id' => 'vs', 'size_label' => $size, 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('pack_slots')->insert(['id' => 'full1-38', 'pack_campaign_id' => 'full1', 'variant_id' => 'vs', 'size_label' => '38', 'status' => 'paid', 'updated_at' => now()->subDays(60), 'created_at' => now()]);
        // A piece sold singly that just came in, and one that came in long ago.
        DB::table('products')->insert(['id' => 'pn', 'title' => 'Wrap Dress', 'handle' => 'wrap-dress', 'thumbnail' => '/storage/products/w.jpg', 'status' => 'published', 'sourcing' => 'local', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'vn', 'product_id' => 'pn', 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vpn', 'variant_id' => 'vn', 'currency_code' => 'usd', 'amount' => 6800, 'created_at' => now()]);
        DB::table('products')->insert(['id' => 'po', 'title' => 'Old Coat', 'handle' => 'old-coat', 'thumbnail' => '/storage/products/o.jpg', 'status' => 'published', 'created_at' => now()->subDays(90), 'updated_at' => now()]);
        Cache::flush();

        $r = $this->getJson('/api/store/home/live')->assertOk()->json();
        $items = collect($r['items']);
        $of = fn (string $k) => $items->where('kind', $k)->values();
        $this->assertSame('https://t.me/blessluxe_series', $r['telegram']);
        $this->assertSame([['Suit new1', '38–40', 2, '$94.50', '/shop/series/NEW1']], $of('opened')->map(fn ($i) => [$i['title'], $i['sizes'], $i['open'], $i['price'], $i['to']])->all());
        $this->assertEqualsCanonicalizing(['Suit old1', 'Suit soon1'], $of('open')->pluck('title')->all());
        $this->assertSame(['Suit soon1'], $of('closing')->pluck('title')->all());
        $this->assertNotNull($of('closing')[0]['closes']);
        $this->assertSame([['Wrap Dress', '$68.00', true, '/shop/wrap-dress']], $of('arrived')->map(fn ($i) => [$i['title'], $i['price'], $i['local'], $i['to']])->all());
        // Never: a run that opened by itself, an affiliate's series, a series with nothing left to take, a series-only piece as a piece.
        foreach (['RUN2', 'AFF1', 'FULL1', 'linen-suit', 'old-coat'] as $absent) $this->assertStringNotContainsString($absent, json_encode($r['items']));
    }
}
