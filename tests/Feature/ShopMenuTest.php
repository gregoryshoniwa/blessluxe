<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The shop's menus are built from what is really on sale: a sub-category with
 * nothing in it is not offered, and each one says how many pieces it holds —
 * the same rule the Series filters follow.
 */
class ShopMenuTest extends TestCase
{
    use RefreshDatabase;

    private function piece(string $id, array $catalogues, array $extra = []): void
    {
        DB::table('products')->insert(array_merge(['id' => $id, 'title' => $id, 'handle' => $id, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()], $extra));
        foreach ($catalogues as $c) DB::table('product_catalogue_map')->insert(['product_id' => $id, 'catalogue_id' => $c]);
    }

    #[Test]
    public function a_sub_category_with_nothing_on_sale_is_not_in_the_menu_and_the_rest_are_counted(): void
    {
        DB::table('headings')->insert([
            ['id' => 'h_men', 'name' => 'Men', 'handle' => 'men', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'h_kids', 'name' => 'Children', 'handle' => 'children', 'rank' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([['c_shirts', 'h_men', 'Shirts', 1], ['c_trousers', 'h_men', 'Trousers', 2], ['c_suits', 'h_men', 'Suits', 3], ['c_baby', 'h_kids', 'Baby', 1]] as [$id, $h, $name, $rank]) {
            DB::table('catalogues')->insert(['id' => $id, 'heading_id' => $h, 'name' => $name, 'handle' => strtolower($name), 'rank' => $rank, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->piece('suit-1', ['c_suits']);
        $this->piece('suit-2', ['c_suits', 'c_trousers']);                               // filed in two places: counted once for Men
        $this->piece('draft-shirt', ['c_shirts'], ['status' => 'draft']);                // not on sale
        $this->piece('series-shirt', ['c_shirts'], ['metadata' => json_encode(['created_by' => 'quick_series'])]);   // sold only as a series

        $menu = collect($this->getJson('/api/store/headings')->assertOk()->json('headings'))->keyBy('handle');

        // Men: Shirts has nothing a shopper could buy here, so it isn't offered; the others say what they hold.
        $this->assertSame([['Trousers', 1], ['Suits', 2]], array_map(fn ($c) => [$c['name'], $c['count']], $menu['men']['catalogues']));
        $this->assertSame(2, $menu['men']['count']);
        // A department with nothing in it stays (it is the shop's own structure) but offers no dead ends.
        $this->assertSame([[], 0], [$menu['children']['catalogues'], $menu['children']['count']]);

        // The moment a shirt is published, Shirts is back, in the shop's own order.
        DB::table('products')->where('id', 'draft-shirt')->update(['status' => 'published']);
        $this->assertSame(['Shirts', 'Trousers', 'Suits'], array_column(collect($this->getJson('/api/store/headings')->json('headings'))->firstWhere('handle', 'men')['catalogues'], 'name'));
    }
}
