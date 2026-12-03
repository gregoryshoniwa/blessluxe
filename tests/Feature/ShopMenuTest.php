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

    #[Test]
    public function a_department_without_a_picture_wears_its_newest_piece(): void
    {
        DB::table('headings')->insert([
            ['id' => 'h_men', 'name' => 'Men', 'handle' => 'men', 'rank' => 1, 'image_url' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'h_women', 'name' => 'Women', 'handle' => 'women', 'rank' => 2, 'image_url' => '/storage/headings/women.jpg', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'h_kids', 'name' => 'Children', 'handle' => 'children', 'rank' => 3, 'image_url' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([['c_suits', 'h_men'], ['c_dresses', 'h_women']] as [$id, $h]) {
            DB::table('catalogues')->insert(['id' => $id, 'heading_id' => $h, 'name' => $id, 'handle' => $id, 'rank' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->piece('old-suit', ['c_suits'], ['thumbnail' => '/storage/products/old.jpg', 'created_at' => now()->subDay()]);
        $this->piece('new-suit', ['c_suits'], ['thumbnail' => '/storage/products/new.jpg']);
        $this->piece('draft-suit', ['c_suits'], ['thumbnail' => '/storage/products/draft.jpg', 'status' => 'draft', 'created_at' => now()->addDay()]);
        $this->piece('dress', ['c_dresses'], ['thumbnail' => '/storage/products/dress.jpg']);
        DB::table('catalogues')->insert(['id' => 'c_girls', 'heading_id' => 'h_kids', 'name' => 'Girls', 'handle' => 'girls', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->piece('series-frock', ['c_girls'], ['thumbnail' => '/storage/products/frock.jpg', 'metadata' => json_encode(['created_by' => 'quick_series'])]);

        $menu = collect($this->getJson('/api/store/headings')->assertOk()->json('headings'))->keyBy('handle');

        $this->assertSame('/storage/products/new.jpg', $menu['men']['image_url']);        // newest published piece, never a draft
        $this->assertSame('/storage/headings/women.jpg', $menu['women']['image_url']);    // staff's own picture wins
        $this->assertNull($menu['children']['image_url']);                                // only a series piece, which isn't bought here: stays plain
    }
}
