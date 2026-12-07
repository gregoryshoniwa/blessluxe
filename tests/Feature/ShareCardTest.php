<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** What a link shows when it is pasted into WhatsApp, Facebook or a message. */
class ShareCardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function pages_use_the_made_share_card_not_the_wide_transparent_logo(): void
    {
        config(['app.url' => 'https://shop.test']);
        $html = $this->get('/shop/series')->assertOk()->getContent();
        $this->assertStringContainsString('<meta property="og:image" content="https://shop.test/share.jpg">', $html);
        $this->assertStringContainsString('<meta property="og:image:width" content="1200">', $html);
        $this->assertStringNotContainsString('logo.png"', $html);
        $this->assertFileExists(public_path('share.jpg'));
        $this->assertSame([1200, 630], array_slice(getimagesize(public_path('share.jpg')), 0, 2));
    }

    #[Test]
    public function a_series_link_shows_its_own_piece_its_price_and_how_full_it_is(): void
    {
        config(['app.url' => 'https://shop.test']);
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Gown', 'handle' => 'gown', 'status' => 'published', 'thumbnail' => '/storage/products/gown.jpg', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'prod_1', 'title' => 'Satin Gown', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'GOWN1', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['M' => 'paid', 'L' => 'available'] as $size => $status) {
            DB::table('product_variants')->insert(['id' => "var_$size", 'product_id' => 'prod_1', 'title' => $size, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('variant_prices')->insert(['id' => "vp_$size", 'variant_id' => "var_$size", 'currency_code' => 'usd', 'amount' => 7800, 'created_at' => now()]);
            DB::table('pack_slots')->insert(['id' => "slot_$size", 'pack_campaign_id' => 'camp_1', 'variant_id' => "var_$size", 'size_label' => $size, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }

        $html = $this->get('/shop/series/gown1')->assertOk()->getContent();
        $this->assertStringContainsString('content="https://shop.test/storage/products/gown.jpg"', $html);
        $this->assertStringContainsString('<meta property="og:title" content="Satin Gown · Series — BLESSLUXE">', $html);
        $this->assertStringContainsString('1 of 2 sizes claimed · $78.00 each', $html);
        // The old spelling of the link shows the same card.
        $this->assertStringContainsString('content="https://shop.test/storage/products/gown.jpg"', $this->get('/shop/packs/GOWN1')->getContent());
    }
}
