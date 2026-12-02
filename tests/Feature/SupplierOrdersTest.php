<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Products are linked to the supplier they come from, and staff get one list
 * of PAID pieces per supplier to check and confirm.
 */
class SupplierOrdersTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => bcrypt('secret')]);
    }

    private function product(string $id, ?string $supplierId): void
    {
        DB::table('products')->insert(['id' => $id, 'title' => ucfirst($id), 'handle' => $id, 'status' => 'published', 'supplier_id' => $supplierId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => "{$id}_M", 'product_id' => $id, 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function line(string $id, string $productId, string $payment = 'paid', string $status = 'completed', int $qty = 1): void
    {
        DB::table('orders')->insert(['id' => "order_$id", 'order_number' => strtoupper("o-$id"), 'email' => "$id@test.test", 'payment_status' => $payment, 'status' => $status,
            'subtotal' => 5000, 'total' => 5000, 'currency_code' => 'usd', 'metadata' => json_encode(['contact' => ['name' => 'Rudo Moyo']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_line_items')->insert(['id' => "line_$id", 'order_id' => "order_$id", 'variant_id' => "{$productId}_M", 'product_id' => $productId,
            'title' => ucfirst($productId), 'variant_title' => 'M', 'quantity' => $qty, 'unit_price' => 5000, 'unit_cost' => 3000]);
    }

    private function suppliers(): void
    {
        DB::table('suppliers')->insert([
            ['id' => 'sup_vol', 'name' => 'Volonete', 'phone' => '+90 555 000', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'sup_shin', 'name' => 'Shin', 'phone' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    #[Test]
    public function paid_pieces_are_listed_under_the_supplier_they_come_from(): void
    {
        $this->suppliers();
        $this->product('suit', 'sup_vol');
        $this->product('gown', 'sup_shin');
        $this->product('tote', null);
        $this->line('a', 'suit', qty: 2);
        $this->line('b', 'gown');
        $this->line('c', 'tote');
        $this->line('d', 'suit', payment: 'pending');                       // never paid
        $this->line('e', 'suit', payment: 'refunded', status: 'refunded');  // money went back

        $groups = collect($this->actingAs($this->admin(), 'web')->getJson('/api/admin/suppliers/orders')->assertOk()->json('groups'));

        $vol = $groups->firstWhere('supplier.name', 'Volonete');
        $this->assertSame([2, 6000, 2], [$vol['pieces'], $vol['cost'], $vol['to_confirm']]);
        $this->assertSame(['line_a'], array_column($vol['lines'], 'id'));
        $this->assertSame('Rudo Moyo', $vol['lines'][0]['customer']);
        $this->assertSame(['line_b'], array_column($groups->firstWhere('supplier.name', 'Shin')['lines'], 'id'));
        // Nothing is silently left off: an unlinked product has its own list.
        $this->assertSame(['line_c'], array_column($groups->firstWhere('supplier', null)['lines'], 'id'));

        $only = $this->getJson('/api/admin/suppliers/orders?supplier=sup_shin')->json('groups');
        $this->assertCount(1, $only);
    }

    #[Test]
    public function a_piece_can_be_ticked_as_confirmed_and_unticked(): void
    {
        $this->suppliers();
        $this->product('suit', 'sup_vol');
        $this->line('a', 'suit');
        $this->actingAs($this->admin(), 'web');

        $this->putJson('/api/admin/suppliers/order-lines/line_a', ['confirmed' => true])->assertOk()->assertJsonPath('confirmed_by', 'Admin');
        $this->assertSame([], $this->getJson('/api/admin/suppliers/orders')->json('groups'));
        $this->assertCount(1, $this->getJson('/api/admin/suppliers/orders?state=confirmed')->json('groups'));

        $this->putJson('/api/admin/suppliers/order-lines/line_a', ['confirmed' => false])->assertOk()->assertJsonPath('confirmed_at', null);
        $this->assertCount(1, $this->getJson('/api/admin/suppliers/orders')->json('groups'));
    }

    #[Test]
    public function a_product_is_linked_to_a_supplier_from_its_editor(): void
    {
        $this->suppliers();
        $this->product('suit', null);
        $this->actingAs($this->admin(), 'web');

        $this->putJson('/api/admin/products/suit', ['supplier_id' => 'sup_shin'])->assertOk()->assertJsonPath('product.supplier_id', 'sup_shin');
        $this->putJson('/api/admin/products/suit', ['supplier_id' => 'sup_nobody'])->assertStatus(422);

        $this->postJson('/api/admin/suppliers', ['name' => 'shin'])->assertStatus(422);          // already on file, whatever the case
        $this->postJson('/api/admin/suppliers', ['name' => 'Mario Casas'])->assertOk()->assertJsonPath('supplier.name', 'Mario Casas');
    }

    #[Test]
    public function a_sub_category_is_made_under_a_department_from_the_quick_form(): void
    {
        DB::table('headings')->insert([
            ['id' => 'head_men', 'name' => 'Men', 'handle' => 'men', 'rank' => 1, 'is_sale' => false, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'head_women', 'name' => 'Women', 'handle' => 'women', 'rank' => 2, 'is_sale' => false, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'head_sale', 'name' => 'Sale', 'handle' => 'sale', 'rank' => 9, 'is_sale' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->actingAs($this->admin(), 'web');

        $a = $this->postJson('/api/admin/quick/catalogues', ['heading_id' => 'head_men', 'name' => ' Track  Suits '])->assertOk();
        $this->assertSame('Men › Track Suits', $a->json('catalogue.label'));
        $this->assertDatabaseHas('catalogues', ['heading_id' => 'head_men', 'name' => 'Track Suits', 'handle' => 'track-suits']);

        // Asking again hands back the same one; the same name under Women gets its own address.
        $again = $this->postJson('/api/admin/quick/catalogues', ['heading_id' => 'head_men', 'name' => 'track suits'])->assertOk();
        $this->assertSame($a->json('catalogue.id'), $again->json('catalogue.id'));
        $this->postJson('/api/admin/quick/catalogues', ['heading_id' => 'head_women', 'name' => 'Track Suits'])->assertOk();
        $this->assertDatabaseHas('catalogues', ['heading_id' => 'head_women', 'handle' => 'women-track-suits']);

        $this->postJson('/api/admin/quick/catalogues', ['heading_id' => 'head_sale', 'name' => 'Shoes'])->assertStatus(422);   // Sale isn't a place
    }
}
