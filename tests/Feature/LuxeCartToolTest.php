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
}
