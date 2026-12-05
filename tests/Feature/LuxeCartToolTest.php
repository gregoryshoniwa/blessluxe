<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Services\AI\AgentContext;
use App\Services\AI\Tools\ManageCartTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * LUXE's bag tool. It once wrote an ORDER line's columns into a bag line,
 * so every "add it to my bag" failed and LUXE apologised for a glitch.
 * It must follow the Add to Bag button's rules, not be a way round them.
 */
class LuxeCartToolTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $id, array $product = [], int $stock = 3): void
    {
        DB::table('products')->insert(['id' => $id, 'title' => ucfirst($id), 'handle' => $id, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()] + $product);
        DB::table('product_variants')->insert(['id' => "{$id}_M", 'product_id' => $id, 'title' => 'M', 'manage_inventory' => true, 'inventory_quantity' => $stock, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => "{$id}_p", 'variant_id' => "{$id}_M", 'currency_code' => 'usd', 'amount' => 4500, 'created_at' => now()]);
    }

    private function bag(array $params, ?Cart $cart = null): array
    {
        $cart ??= Cart::firstOrCreate(['id' => 'cart_1']);

        return (new ManageCartTool())->execute($params, new AgentContext(sessionId: 'sess_1', customer: null, cart: $cart));
    }

    #[Test]
    public function it_adds_a_piece_to_the_bag_and_can_say_what_is_in_it(): void
    {
        $this->product('gown');

        $this->assertTrue($this->bag(['action' => 'add', 'variant_id' => 'gown_M', 'quantity' => 1])['success']);
        $this->assertTrue($this->bag(['action' => 'add', 'handle' => 'gown'])['success']);          // the same size again rolls up

        $this->assertDatabaseHas('cart_line_items', ['cart_id' => 'cart_1', 'variant_id' => 'gown_M', 'quantity' => 2, 'unit_price' => 4500]);
        $view = $this->bag(['action' => 'view'])['data'];
        $this->assertSame(['Gown', 'M', 2, '$90.00'], [$view['items'][0]['title'], $view['items'][0]['variant_title'], $view['count'], $view['subtotal_label']]);
    }

    #[Test]
    public function it_will_not_add_more_than_there_is_and_says_why(): void
    {
        $this->product('gown', stock: 1);

        $r = $this->bag(['action' => 'add', 'variant_id' => 'gown_M', 'quantity' => 2]);

        $this->assertFalse($r['success']);
        $this->assertStringContainsString('Only 1 left', $r['error']);
        $this->assertSame(0, DB::table('cart_line_items')->count());
    }

    #[Test]
    public function a_piece_sold_only_as_a_series_cannot_be_put_in_the_bag(): void
    {
        $this->product('suit', ['metadata' => json_encode(['created_by' => 'quick_series'])]);

        $r = $this->bag(['action' => 'add', 'variant_id' => 'suit_M']);

        $this->assertFalse($r['success']);
        $this->assertStringContainsString('series', $r['error']);
        $this->assertSame(0, DB::table('cart_line_items')->count());
    }

    #[Test]
    public function luxe_finds_what_is_only_sold_in_series_and_never_takes_no_single_pieces_for_not_sold(): void
    {
        // The shop as it really was: men's suits sold singly, women's pieces ONLY in series.
        DB::table('headings')->insert([
            ['id' => 'h_m', 'name' => 'Men', 'handle' => 'men', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'h_w', 'name' => 'Women', 'handle' => 'women', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('catalogues')->insert([
            ['id' => 'c_suits', 'heading_id' => 'h_m', 'name' => 'Suits', 'handle' => 'suits', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'c_dresses', 'heading_id' => 'h_w', 'name' => 'Dresses', 'handle' => 'dresses', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->product('suit');
        DB::table('product_catalogue_map')->insert(['product_id' => 'suit', 'catalogue_id' => 'c_suits']);
        $this->product('maxi', ['title' => 'Pleated Maxi Dress', 'metadata' => json_encode(['created_by' => 'quick_series'])]);
        DB::table('product_catalogue_map')->insert(['product_id' => 'maxi', 'catalogue_id' => 'c_dresses']);
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'maxi', 'title' => 'Pleated Maxi Dress', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['camp_a', 'MAXI-A', 'open'], ['camp_b', 'MAXI-B', 'open'], ['camp_x', 'MAXI-X', 'closed']] as [$id, $code, $status]) {
            DB::table('pack_campaigns')->insert(['id' => $id, 'pack_definition_id' => 'def_1', 'public_code' => $code, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
            foreach (['38', '40'] as $size) DB::table('pack_slots')->insert(['id' => "{$id}_{$size}", 'pack_campaign_id' => $id, 'variant_id' => 'maxi_M', 'size_label' => $size, 'status' => $id === 'camp_b' && $size === '38' ? 'paid' : 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
        $search = fn (array $params) => (new \App\Services\AI\Tools\SearchProductsTool())->execute($params, new AgentContext(sessionId: 's', customer: null, cart: null))['data'];

        // "Women": nothing to buy singly — and a series, said as a series, with its page, price and open sizes.
        $women = $search(['category' => 'women']);
        $this->assertSame([0, 1], [$women['count'], $women['series_count']]);          // two size runs of one piece = one answer
        $this->assertSame(['MAXI-B', '/shop/series/MAXI-B', '$45.00', ['40'], '1 of 2'],   // the run nearest to shipping; never the closed one
            [$women['series'][0]['code'], $women['series'][0]['path'], $women['series'][0]['price_label'], $women['series'][0]['sizes_open'], $women['series'][0]['claimed']]);
        // Whatever was searched for, she is told what each department really has.
        $this->assertSame(['Men' => ['single_pieces' => 1, 'open_series' => 0], 'Women' => ['single_pieces' => 0, 'open_series' => 2]], $search(['query' => 'kimono'])['on_offer']);

        // Found by the piece's name and by the catalogue it is filed under; the series piece is never offered as a single.
        $this->assertSame('MAXI-B', $search(['query' => 'pleated'])['series'][0]['code']);
        $this->assertSame('MAXI-B', $search(['query' => 'dresses'])['series'][0]['code']);
        $this->assertSame(['suit'], array_column($search([])['products'], 'handle'));
        $this->assertSame([], $search(['category' => 'men'])['series']);

        // On WhatsApp her own link to a series stands alone: the pieces a search turned up aren't tacked on after it.
        $suits = $search([])['products'];
        $this->assertStringNotContainsString('/shop/suit', \App\Services\WhatsApp::reply('Our women\'s pieces are in series: /shop/series/MAXI-B', $suits));
        $this->assertStringContainsString('/shop/suit', \App\Services\WhatsApp::reply('Here are some suits for you.', $suits));
    }
}
