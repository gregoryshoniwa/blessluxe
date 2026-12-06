<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\QuickSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin → Quick process → Series: one form from a supplier's post to a live series. */
class QuickSeriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        DB::table('headings')->insert(['id' => 'head_m', 'name' => 'Men', 'handle' => 'men', 'rank' => 2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insert(['id' => 'cat_suits', 'heading_id' => 'head_m', 'name' => 'Suits', 'handle' => 'suits', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::factory()->create(), 'web');
    }

    private function publish(array $over = [])
    {
        return $this->post('/api/admin/quick/series', array_merge([
            'title' => 'Three-Piece Check Suit', 'description' => 'Super 200 wool.',
            'cost' => '60', 'margin' => '40', 'single_price' => '85',
            'supplier' => json_encode(['name' => 'Mario casas mens wear', 'phone' => '+90 555 000 0000']),
            'origin' => 'TR', 'open_days' => '14', 'publish' => '1', 'ai_cost' => '0.0019',
            'size_runs' => json_encode([['48', '46', '50'], ['50', '52', '54']]),
            'catalogue_ids' => json_encode(['cat_suits']),
            'images' => [UploadedFile::fake()->image('a.jpg', 600, 800), UploadedFile::fake()->image('b.jpg', 600, 800)],
        ], $over), ['Accept' => 'application/json']);
    }

    #[Test]
    public function a_post_becomes_a_product_and_one_open_series_per_size_run(): void
    {
        $r = $this->publish()->assertOk()->json();
        $this->assertCount(2, $r['codes']);
        $this->assertSame(8400, $r['price']);                                  // $60 + 40% = $84

        $p = DB::table('products')->where('id', $r['product_id'])->first();
        $this->assertSame(['import', 'published', 'TR'], [$p->sourcing, $p->status, $p->origin_country]);
        $this->assertSame(85, json_decode($p->metadata, true)['supplier_single_price']);
        $this->assertSame(0.0019, json_decode($p->metadata, true)['ai_cost']);         // kept with the product
        $this->assertSame(2, DB::table('product_images')->where('product_id', $p->id)->count());
        $this->assertTrue(DB::table('product_catalogue_map')->where(['product_id' => $p->id, 'catalogue_id' => 'cat_suits'])->exists());

        // One variant per distinct size, in size order, no stock tracked, cost and price set.
        $v = DB::table('product_variants')->where('product_id', $p->id)->get();
        $this->assertEqualsCanonicalizing(['46', '48', '50', '52', '54'], $v->pluck('title')->all());
        $this->assertSame([0], $v->pluck('manage_inventory')->unique()->values()->all());
        $this->assertSame([6000], $v->pluck('cost_price')->unique()->values()->all());

        // Each run is its own open series, with a deadline; "50" sits in both.
        $camps = DB::table('pack_campaigns')->whereIn('public_code', $r['codes'])->get();
        $this->assertSame(['open'], $camps->pluck('status')->unique()->values()->all());
        $this->assertNotNull($camps[0]->expires_at);
        $this->assertSame(6, DB::table('pack_slots')->whereIn('pack_campaign_id', $camps->pluck('id'))->count());

        // The admin table shows both, with cost, price and fill; search finds them by supplier.
        $rows = $this->getJson('/api/admin/quick/series?q=mario')->assertOk()->json('rows');
        $this->assertCount(2, $rows);
        $this->assertSame([6000, 8400, 0, 3], [$rows[0]['cost'], $rows[0]['price'], $rows[0]['paid'], $rows[0]['slots']]);
        $this->assertSame(0, $this->getJson('/api/admin/quick/series?status=cancelled')->json('total'));

        // The series is on the public listing.
        $this->getJson('/api/store/series/' . $r['codes'][0])->assertOk();

        // The supplier is kept once and found again by name; the margin is remembered.
        $this->publish(['title' => 'Double-Breasted Suit', 'supplier' => json_encode(['name' => 'MARIO CASAS MENS WEAR'])])->assertOk();
        $this->assertSame(1, DB::table('suppliers')->count());
        $this->assertSame('+90 555 000 0000', DB::table('suppliers')->value('phone'));
        $this->assertSame(40, QuickSeries::settings()['margin']);
    }

    #[Test]
    public function a_draft_opens_no_series_and_publishing_needs_a_photo_and_two_sizes(): void
    {
        $this->publish(['images' => []])->assertStatus(422)->assertJsonValidationErrors('images');
        $this->publish(['size_runs' => json_encode([['M']])])->assertStatus(422);

        $r = $this->publish(['publish' => '0', 'images' => []])->assertOk()->json();
        $this->assertSame([], $r['codes']);
        $this->assertSame('draft', DB::table('products')->where('id', $r['product_id'])->value('status'));
        $this->assertSame(0, DB::table('pack_campaigns')->count());
    }

    #[Test]
    public function the_reader_turns_the_ai_answer_into_a_checked_draft_and_saves_nothing(): void
    {
        config(['services.google_ai.key' => 'test']);
        putenv('GOOGLE_AI_API_KEY=test');
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'title' => 'Sheer Cape Dress', 'description' => 'Flowing.', 'cost' => 36, 'single_price' => null, 'currency' => 'USD',
            'supplier_name' => 'Volonte Rose', 'supplier_phone' => '+90 536 239 00 91', 'origin' => 'TR',
            'size_runs' => [['44', '38', '40', '42'], ['44', '46', '48', '50'], ['XL']], 'catalogue_id' => 'not-a-real-id',
            'reference' => null, 'colours' => [], 'confidence_note' => null,
        ])]]]]], 'usageMetadata' => ['promptTokenCount' => 2000, 'candidatesTokenCount' => 300, 'thoughtsTokenCount' => 100]])]);

        $d = $this->post('/api/admin/quick/series/read', ['shots' => [UploadedFile::fake()->image('post.png')]], ['Accept' => 'application/json'])
            ->assertOk()->json('draft');

        $this->assertSame([['38', '40', '42', '44'], ['44', '46', '48', '50'], ['XL']], $d['size_runs']);   // sorted; a one-size run is shown, not dropped
        $this->assertSame([], $d['catalogue_ids']);                                                 // an id it made up is ignored
        $this->assertSame(['Volonte Rose', null], [$d['supplier']['name'], $d['supplier']['id']]);
        $this->assertSame(0, DB::table('products')->count());

        // What the read really cost, from Google's token counts: 2000 in × $0.30/M + 400 out × $2.50/M.
        $this->assertEqualsWithDelta((2000 * \App\Services\AI\GeminiService::PRICE_IN_PER_M + 400 * \App\Services\AI\GeminiService::PRICE_OUT_PER_M) / 1e6, $d['ai_cost'], 0.00001);            // priced from the token counts, at the current list prices
        $this->assertEqualsWithDelta((2000 * \App\Services\AI\GeminiService::PRICE_IN_PER_M + 400 * \App\Services\AI\GeminiService::PRICE_OUT_PER_M) / 1e6, (float) DB::table('ai_usage_logs')->where('surface', 'quick_series')->value('cost'), 0.00001);
    }

    #[Test]
    public function a_single_product_keeps_stock_per_size_when_local_and_none_when_imported(): void
    {
        $base = [
            'title' => 'Sheer Cape Dress', 'cost' => '36', 'margin' => '50', 'publish' => '1',
            'supplier' => json_encode(['name' => 'Volonte Rose']), 'origin' => 'TR',
            'catalogue_ids' => json_encode(['cat_suits']),
            'images' => [UploadedFile::fake()->image('a.jpg', 600, 800)],
        ];
        $local = $this->post('/api/admin/quick/products', $base + [
            'sourcing' => 'local', 'sizes' => json_encode(['M', 'S', 'L']), 'stock' => json_encode(['S' => 2, 'M' => 3, 'L' => 0]),
        ], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(5400, $local['price']);                                // $36 + 50%

        // A fixed profit is honoured by the server, not just the form: $36 + 0% + $12 = $48.
        $fixed = $this->post('/api/admin/quick/products', array_merge($base, ['title' => 'Fixed Profit Dress', 'margin' => '0', 'fixed' => '12']) + [
            'sourcing' => 'import', 'sizes' => json_encode(['M']),
        ], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(4800, $fixed['price']);
        DB::table('products')->where('id', $fixed['product_id'])->delete();

        $v = DB::table('product_variants')->where('product_id', $local['product_id'])->pluck('inventory_quantity', 'title')->all();
        $this->assertEquals(['S' => 2, 'M' => 3, 'L' => 0], $v);
        $this->assertSame('local', DB::table('products')->where('id', $local['product_id'])->value('sourcing'));

        $import = $this->post('/api/admin/quick/products', array_merge($base, ['title' => 'Pleated Top']) + [
            'sourcing' => 'import', 'sizes' => json_encode([]),
        ], ['Accept' => 'application/json'])->assertOk()->json();
        $iv = DB::table('product_variants')->where('product_id', $import['product_id'])->get();
        $this->assertSame(['One Size'], $iv->pluck('title')->all());               // no sizes = one size
        $this->assertSame(0, (int) $iv[0]->manage_inventory);

        // A series' own product never shows in the Products table; filters work.
        $this->publish()->assertOk();
        $rows = $this->getJson('/api/admin/quick/products')->assertOk()->json('rows');
        $this->assertEqualsCanonicalizing(['Sheer Cape Dress', 'Pleated Top'], array_column($rows, 'title'));
        $byTitle = array_column($rows, null, 'title');
        $this->assertSame([5, null], [$byTitle['Sheer Cape Dress']['stock'], $byTitle['Pleated Top']['stock']]);
        $this->assertSame('Men › Suits', $byTitle['Pleated Top']['where']);
        $this->assertSame(1, $this->getJson('/api/admin/quick/products?sourcing=import')->json('total'));
        $this->assertSame(2, $this->getJson('/api/admin/quick/products?heading=head_m')->json('total'));
        $this->assertSame(0, $this->getJson('/api/admin/quick/products?heading=head_nope')->json('total'));
        $this->assertSame(2, $this->getJson('/api/admin/quick/series?heading=head_m&origin=TR&per=10')->json('total'));
        $this->assertSame(0, $this->getJson('/api/admin/quick/series?origin=CN')->json('total'));
    }

    #[Test]
    public function a_series_piece_never_sells_singly_in_the_shop(): void
    {
        $r = $this->publish()->assertOk()->json();
        \Illuminate\Support\Facades\Auth::forgetGuards();

        // Not in the grid, its page sends you to the series, and the bag refuses it.
        $this->assertSame([], $this->getJson('/api/store/products')->assertOk()->json('products'));
        $this->getJson("/api/store/products/{$r['handle']}")->assertOk()->assertJsonPath('redirect', "/shop/series/{$r['codes'][0]}");
        $variant = DB::table('product_variants')->where('product_id', $r['product_id'])->value('id');
        $this->postJson('/api/store/cart/line-items', ['variant_id' => $variant])->assertStatus(422);

        // A shop product that ALSO runs as a series still sells on its own.
        DB::table('products')->where('id', $r['product_id'])->update(['metadata' => json_encode(['created_by' => 'admin'])]);
        $this->assertCount(1, $this->getJson('/api/store/products')->json('products'));
    }

    #[Test]
    public function a_photo_is_improved_only_on_request_previewed_then_kept_and_its_cost_counted(): void
    {
        $r = $this->publish()->assertOk()->json();
        $img = DB::table('product_images')->where('product_id', $r['product_id'])->orderBy('rank')->first();
        $png = base64_encode(UploadedFile::fake()->image('x.png', 30, 40)->getContent());
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => $png]]]]]],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 1290]])]);

        $this->getJson("/api/admin/products/{$r['product_id']}/enhance")->assertOk()->assertJsonStructure(['estimate', 'spent']);
        $p = $this->postJson("/api/admin/products/{$r['product_id']}/images/{$img->id}/enhance", ['clean' => true])->assertOk()->json();
        $this->assertEqualsWithDelta((1000 * \App\Services\AI\GeminiService::PRICE_IN_PER_M + 1290 * \App\Services\AI\GeminiService::IMAGE_OUT_PER_M) / 1e6, $p['cost'], 0.0001);   // input tokens at the text rate, image tokens at the image rate
        $this->assertSame($img->url, DB::table('product_images')->where('id', $img->id)->value('url'));   // nothing replaced yet

        // Only this product's own preview can be kept.
        $this->postJson("/api/admin/products/{$r['product_id']}/images/{$img->id}/enhance/keep", ['url' => 'https://evil.example/x.png'])->assertStatus(422);
        $this->postJson("/api/admin/products/{$r['product_id']}/images/{$img->id}/enhance/keep", ['url' => $p['url']])->assertOk();
        $this->assertSame($p['url'], DB::table('product_images')->where('id', $img->id)->value('url'));
        $this->assertSame($p['url'], DB::table('products')->where('id', $r['product_id'])->value('thumbnail'));   // it was the cover

        // A second try that's thrown away still counts — the money was spent.
        $p2 = $this->postJson("/api/admin/products/{$r['product_id']}/images/{$img->id}/enhance")->assertOk()->json();
        $this->postJson("/api/admin/products/{$r['product_id']}/enhance/discard", ['url' => $p2['url']])->assertOk();
        $meta = json_decode(DB::table('products')->where('id', $r['product_id'])->value('metadata'), true);
        $this->assertEqualsWithDelta(0.0019 + (1000 * \App\Services\AI\GeminiService::PRICE_IN_PER_M + 1290 * \App\Services\AI\GeminiService::IMAGE_OUT_PER_M) / 1e6 * 2, $meta['ai_cost'], 0.0001);
    }

    #[Test]
    public function a_series_piece_takes_one_video_a_clip_or_a_youtube_link_and_the_form_is_told_the_real_limit(): void
    {
        // What the form checks a clip against before a long upload: never more than the 100 MB the endpoint allows.
        $max = $this->getJson('/api/admin/quick/series/options')->assertOk()->json('video_max_bytes');
        $this->assertGreaterThan(0, $max);
        $this->assertLessThanOrEqual(100 * 1048576, $max);

        // The Quick form attaches the clip to the piece it just made, through the product's own video endpoint.
        $r = $this->publish()->assertOk()->json();
        $this->postJson("/api/admin/products/{$r['product_id']}/video", ['youtube_url' => 'https://youtu.be/dQw4w9WgXcQ'])->assertOk()->assertJsonPath('video.kind', 'youtube');
        $this->post("/api/admin/products/{$r['product_id']}/video", ['video' => \Illuminate\Http\UploadedFile::fake()->create('clip.mp4', 500, 'video/mp4')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('video.kind', 'upload');
        // One video per piece: the clip replaced the link.
        $this->assertSame(1, DB::table('product_media')->where('product_id', $r['product_id'])->where('media_type', 'video')->count());
        $this->postJson("/api/admin/products/{$r['product_id']}/video", ['youtube_url' => 'https://example.com/watch'])->assertStatus(422);
    }

    #[Test]
    public function a_supplier_who_also_sells_singly_gets_a_single_sale_twin_and_each_page_offers_the_other(): void
    {
        // Without the tick nothing changes: one product, the series only.
        $plain = $this->publish(['title' => 'Plain Suit'])->assertOk()->json();
        $this->assertNull($plain['single']);

        // Ticked: their single price ($85) plus its own markup ($5 fixed) → $90, beside the series at $84.
        $r = $this->publish(['single_too' => '1', 'single_margin' => '0', 'single_fixed' => '5'])->assertOk()->json();
        $this->assertSame([8400, 9000], [$r['price'], $r['single']['price']]);
        $one = DB::table('products')->where('id', $r['single']['product_id'])->first();
        $this->assertSame(['published', 'import', 'quick_product'], [$one->status, $one->sourcing, json_decode($one->metadata, true)['created_by']]);
        // Every size of every run, each bought to order, costed at the single price.
        $variants = DB::table('product_variants')->where('product_id', $one->id)->get();
        $this->assertEqualsCanonicalizing(['46', '48', '50', '52', '54'], $variants->pluck('title')->all());
        $this->assertSame([8500], $variants->pluck('cost_price')->unique()->values()->all());
        $this->assertSame([9000], DB::table('variant_prices')->whereIn('variant_id', $variants->pluck('id'))->pluck('amount')->unique()->values()->all());
        // Its own copies of the photos — deleting one product's picture can't blank the other's.
        $mine = DB::table('product_images')->where('product_id', $one->id)->pluck('url');
        $this->assertCount(2, $mine);
        $this->assertSame([], array_intersect($mine->all(), DB::table('product_images')->where('product_id', $r['product_id'])->pluck('url')->all()));
        foreach ($mine as $u) $this->assertTrue(\App\Services\Media::exists($u));

        // The series page offers the single piece…
        $series = $this->getJson('/api/store/series/' . $r['codes'][0])->assertOk()->json('campaign.single');
        $this->assertSame(['single', '/shop/' . $one->handle, '$90.00'], [$series['kind'], $series['path'], $series['price_label']]);
        // …the single piece is an ordinary product that can go in a bag, and offers the series back.
        $page = $this->getJson('/api/store/products/' . $one->handle)->assertOk()->json();
        $this->assertSame($one->id, $page['product']['id']);
        $this->assertSame(['series', '$84.00'], [$page['series_offer']['kind'], $page['series_offer']['price_label']]);
        $this->assertStringStartsWith('/shop/series', $page['series_offer']['path']);
        $this->postJson('/api/store/cart/line-items', ['variant_id' => $variants->first()->id, 'quantity' => 1])->assertSuccessful();

        // Hidden, it is no longer offered; and with no series open the product stops offering one.
        DB::table('products')->where('id', $one->id)->update(['status' => 'draft']);
        $this->assertNull($this->getJson('/api/store/series/' . $r['codes'][0])->json('campaign.single'));
        DB::table('products')->where('id', $one->id)->update(['status' => 'published']);
        DB::table('pack_campaigns')->update(['status' => 'filled']);
        $this->assertNull($this->getJson('/api/store/products/' . $one->handle)->json('series_offer'));

        // The tick without their single price is refused, and nothing is made.
        $before = DB::table('products')->count();
        $this->publish(['single_too' => '1', 'single_price' => ''])->assertStatus(422)->assertJsonValidationErrors('single_price');
        $this->assertSame($before, DB::table('products')->count());
    }

    // ─── Colours ───────────────────────────────────────────────────────────

    private const TWO_COLOURS = '[{"name":"black","photo":0},{"name":"Navy / blue","photo":1},{"name":"BLACK","photo":1}]';

    #[Test]
    public function when_a_run_is_one_colour_each_colour_is_its_own_series_with_its_own_picture(): void
    {
        $r = $this->publish(['colours' => self::TWO_COLOURS, 'colour_mode' => 'series'])->assertOk()->json();

        // Two runs × two colours (the repeated "BLACK" is one colour; a "/" can't be in a name).
        $this->assertCount(4, $r['codes']);
        $series = DB::table('pack_campaigns')->orderBy('title')->get();
        $this->assertSame(['Three-Piece Check Suit · Black · sizes 46–50', 'Three-Piece Check Suit · Black · sizes 50–54', 'Three-Piece Check Suit · Navy Blue · sizes 46–50', 'Three-Piece Check Suit · Navy Blue · sizes 50–54'], $series->pluck('title')->all());
        $photos = DB::table('product_images')->where('product_id', $r['product_id'])->orderBy('rank')->pluck('url')->all();
        $this->assertSame([$photos[0], $photos[0], $photos[1], $photos[1]], $series->pluck('cover_url')->all());

        // Every size is that colour's variant, so the colour is on whatever is ordered.
        $navy = $series[2];
        $titles = DB::table('pack_slots as s')->join('product_variants as v', 'v.id', '=', 's.variant_id')->where('s.pack_campaign_id', $navy->id)->pluck('v.title')->all();
        $this->assertEqualsCanonicalizing(['46 / Navy Blue', '48 / Navy Blue', '50 / Navy Blue'], $titles);
        $this->assertSame(10, DB::table('product_variants')->where('product_id', $r['product_id'])->count());      // 5 sizes × 2 colours

        // The listing and the page show the colour's own picture, and nobody is asked to choose.
        // Searched for, because browsing shows one card per piece-and-colour (see below).
        $card = collect($this->getJson('/api/store/series?q=Navy')->json('packs'))->firstWhere('public_code', $navy->public_code);
        $this->assertSame([$photos[1], 'Navy Blue', []], [$card['thumbnail'], $card['colour'], $card['colours']]);
        $page = $this->getJson('/api/store/series/' . $navy->public_code)->json('campaign');
        $this->assertSame([$photos[1], 'Navy Blue', []], [$page['product']['images'][0], $page['colour'], $page['colours']]);
        $slot = DB::table('pack_slots')->where('pack_campaign_id', $navy->id)->where('size_label', '48')->value('id');
        $this->postJson("/api/store/series/{$navy->public_code}/slots/{$slot}/reserve")->assertOk();
        $this->assertSame('48 / Navy Blue', DB::table('cart_line_items as l')->join('product_variants as v', 'v.id', '=', 'l.variant_id')->value('v.title'));
    }

    #[Test]
    public function when_a_run_can_be_any_colour_the_buyer_picks_one_and_it_is_what_they_are_charged_for(): void
    {
        $r = $this->publish(['colours' => self::TWO_COLOURS, 'colour_mode' => 'pick', 'single_too' => '1'])->assertOk()->json();

        $this->assertCount(2, $r['codes']);                                     // one per size run, not per colour
        $page = $this->getJson('/api/store/series/' . $r['codes'][0])->json();
        $this->assertSame(['Black', 'Navy Blue'], array_column($page['campaign']['colours'], 'name'));
        $this->assertNotNull($page['campaign']['colours'][1]['cover']);
        $this->assertNull($page['campaign']['colour']);
        $slot = collect($page['slots'])->firstWhere('size_label', '48');
        $this->assertNull($slot['colour']);                                     // nobody has chosen yet

        // No colour, or one that isn't offered: refused, and the size stays open.
        $url = "/api/store/series/{$r['codes'][0]}/slots/{$slot['id']}/reserve";
        $this->postJson($url)->assertStatus(422)->assertJson(['needs' => 'colour']);
        $this->postJson($url, ['colour' => 'Pink'])->assertStatus(422);
        $this->assertSame('available', DB::table('pack_slots')->where('id', $slot['id'])->value('status'));

        $this->postJson($url, ['colour' => 'Navy Blue'])->assertOk();
        $line = fn () => DB::table('cart_line_items as l')->join('product_variants as v', 'v.id', '=', 'l.variant_id')->where('l.metadata->pack_slot_id', $slot['id'])->value('v.title');
        $this->assertSame('48 / Navy Blue', $line());
        $mine = collect($this->getJson('/api/store/series/' . $r['codes'][0])->json('slots'))->firstWhere('id', $slot['id']);
        $this->assertSame(['reserved', 'Navy Blue', true], [$mine['status'], $mine['colour'], $mine['is_mine']]);
        // Changed their mind before paying: the same hold, the other colour, still one line in the bag.
        $this->postJson($url, ['colour' => 'Black'])->assertOk();
        $this->assertSame('48 / Black', $line());
        $this->assertSame(1, DB::table('cart_line_items')->count());

        // The single-sale twin offers every size in every colour, and is chosen on its own page.
        $this->assertSame(10, DB::table('product_variants')->where('product_id', $r['single']['product_id'])->count());
        $grid = collect($this->getJson('/api/store/products')->json('products'))->firstWhere('id', $r['single']['product_id']);
        $this->assertSame([], $grid['sizes']);
    }

    #[Test]
    public function the_reader_names_the_colour_each_photo_shows_and_saves_nothing(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['colours' => [
            ['photo' => 0, 'name' => 'black'], ['photo' => 1, 'name' => 'Navy'], ['photo' => 2, 'name' => 'Black'],      // the same colour twice: the first photo is its picture
            ['photo' => 9, 'name' => 'Ghost'], ['photo' => 3, 'name' => ''],                                              // a photo that isn't there, and no name
        ]])]]]]], 'usageMetadata' => ['promptTokenCount' => 3000, 'candidatesTokenCount' => 100]])]);

        $r = $this->post('/api/admin/quick/series/colours', ['photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg'), UploadedFile::fake()->image('c.jpg'), UploadedFile::fake()->image('d.jpg')]], ['Accept' => 'application/json'])->assertOk()->json();

        $this->assertSame([['name' => 'Black', 'photo' => 0], ['name' => 'Navy', 'photo' => 1]], $r['colours']);
        $this->assertGreaterThan(0, $r['ai_cost']);
        $this->assertSame(0, DB::table('products')->count());
    }

    #[Test]
    public function browsing_shows_one_card_per_piece_and_a_search_shows_every_size_run(): void
    {
        $r = $this->publish()->assertOk()->json();                              // one piece, two size runs
        $other = $this->publish(['title' => 'Linen Shirt', 'size_runs' => json_encode([['S', 'M', 'L']])])->assertOk()->json();

        // Browsing: the suit once, saying it comes in two runs — not the same picture twice.
        $browse = collect($this->getJson('/api/store/series')->assertOk()->json('packs'));
        $this->assertCount(2, $browse);
        $suit = $browse->first(fn ($p) => in_array($p['public_code'], $r['codes'], true));
        $this->assertSame(2, $suit['runs']);
        $this->assertContains($suit['sizes'], ['46–50', '50–54']);
        $this->assertSame(['S–L', 1], [$browse->firstWhere('public_code', $other['codes'][0])['sizes'], $browse->firstWhere('public_code', $other['codes'][0])['runs']]);

        // The one shown is the one nearest to shipping.
        $second = DB::table('pack_campaigns')->where('public_code', $r['codes'][1])->value('id');
        DB::table('pack_slots')->where('pack_campaign_id', $second)->limit(1)->update(['status' => 'paid']);
        $shown = collect($this->getJson('/api/store/series')->json('packs'))->first(fn ($p) => in_array($p['public_code'], $r['codes'], true));
        $this->assertSame($r['codes'][1], $shown['public_code']);

        // Searching: both runs, so the exact one can be found.
        $found = array_column($this->getJson('/api/store/series?q=Check Suit')->json('packs'), 'public_code');
        $this->assertEqualsCanonicalizing($r['codes'], $found);

        // And each series page leads to the piece's other run.
        $page = $this->getJson('/api/store/series/' . $r['codes'][0])->json('campaign.other_runs');
        $this->assertSame([['code' => $r['codes'][1], 'sizes' => '50–54', 'needs' => 2]], $page);
        $this->assertSame([], $this->getJson('/api/store/series/' . $other['codes'][0])->json('campaign.other_runs'));
    }

    #[Test]
    public function the_shuffle_is_fixed_by_its_seed_so_paging_never_repeats_or_skips(): void
    {
        foreach (range(1, 7) as $n) $this->publish(['title' => "Piece $n", 'size_runs' => json_encode([['S', 'M']])])->assertOk();

        $pages = fn (int $seed) => array_merge(...array_map(fn ($page) => array_column($this->getJson("/api/store/series?limit=3&seed=$seed&page=$page")->json('packs'), 'public_code'), [1, 2, 3]));
        $a = $pages(11);
        $this->assertCount(7, array_unique($a));                               // every series once across the pages
        $this->assertSame($a, $pages(11));                                     // the same visit sees the same order
        // A different visit is very likely a different order; newest-first is never shuffled.
        $newest = array_column($this->getJson('/api/store/series?sort=newest&seed=11')->json('packs'), 'public_code');
        $this->assertSame($newest, array_column($this->getJson('/api/store/series?sort=newest&seed=99')->json('packs'), 'public_code'));
    }

    // ─── Going back to one: Edit and Duplicate ─────────────────────────────

    private function editPayload(string $productId, array $over = []): array
    {
        $f = $this->getJson("/api/admin/quick/form/$productId")->assertOk()->json('form');

        return array_merge([
            'title' => $f['title'], 'description' => $f['description'], 'cost' => (string) $f['cost'], 'margin' => (string) $f['margin'], 'fixed' => (string) ($f['fixed'] ?: 0),
            'single_price' => (string) ($f['single_price'] ?: ''), 'origin' => $f['origin'], 'supplier' => json_encode($f['supplier']), 'catalogue_ids' => json_encode($f['catalogue_ids']),
            'photo_order' => json_encode(array_map(fn ($u) => ['url' => $u], $f['photos'])),
        ], $over);
    }

    #[Test]
    public function the_form_opens_filled_in_and_colours_forgotten_at_first_can_be_added_later(): void
    {
        $r = $this->publish()->assertOk()->json();                              // no colours: the mistake being put right

        $f = $this->getJson("/api/admin/quick/form/{$r['product_id']}")->assertOk()->json('form');
        $this->assertSame(['series', 'Three-Piece Check Suit', 60, 40, [['46', '48', '50'], ['50', '52', '54']], [], 'Mario casas mens wear'],
            [$f['mode'], $f['title'], $f['cost'], $f['margin'], $f['size_runs'], $f['colours'], $f['supplier']['name']]);
        $this->assertCount(2, $f['photos']);
        $this->assertCount(2, $f['series']);

        // Someone is already holding a size when the colours are added.
        $slots = DB::table('pack_slots as s')->join('pack_campaigns as c', 'c.id', '=', 's.pack_campaign_id')->where('c.public_code', $r['codes'][0])->orderBy('s.size_label')->get(['s.id', 's.size_label']);
        $this->postJson("/api/store/series/{$r['codes'][0]}/slots/{$slots[0]->id}/reserve")->assertOk();

        $this->post("/api/admin/quick/edit/{$r['product_id']}", $this->editPayload($r['product_id'], [
            'title' => 'Three-Piece Suit', 'cost' => '62', 'margin' => '0', 'fixed' => '5',
            'colours' => json_encode([['name' => 'Navy', 'photo' => 1], ['name' => 'Burgundy', 'photo' => null]]), 'colour_mode' => 'pick',
        ]), ['Accept' => 'application/json'])->assertOk()->assertJsonPath('price', 6700);

        // Both series now ask for a colour, are renamed, and cost the new price; nothing was duplicated.
        $series = DB::table('pack_campaigns')->orderBy('title')->get();
        $this->assertSame(['Three-Piece Suit · sizes 46–50', 'Three-Piece Suit · sizes 50–54'], $series->pluck('title')->all());
        $photos = DB::table('product_images')->where('product_id', $r['product_id'])->orderBy('rank')->pluck('url')->all();
        $this->assertSame([['name' => 'Navy', 'cover' => $photos[1]], ['name' => 'Burgundy', 'cover' => null]], json_decode($series[0]->colours, true));
        $this->assertSame([6700], DB::table('variant_prices as vp')->join('product_variants as v', 'v.id', '=', 'vp.variant_id')->where('v.product_id', $r['product_id'])->pluck('vp.amount')->unique()->values()->all());
        $this->assertSame(15, DB::table('product_variants')->where('product_id', $r['product_id'])->count());   // 5 sizes, plain + 2 colours

        // The size that was being held is untouched; an open one can now be taken in Navy.
        $this->assertSame('reserved', DB::table('pack_slots')->where('id', $slots[0]->id)->value('status'));
        $this->postJson("/api/store/series/{$r['codes'][0]}/slots/{$slots[1]->id}/reserve")->assertStatus(422)->assertJson(['needs' => 'colour']);
        $this->postJson("/api/store/series/{$r['codes'][0]}/slots/{$slots[1]->id}/reserve", ['colour' => 'Navy'])->assertOk();
        $this->assertSame("{$slots[1]->size_label} / Navy", DB::table('product_variants')->where('id', DB::table('pack_slots')->where('id', $slots[1]->id)->value('variant_id'))->value('title'));

        // A colour someone is on can't be taken off; one nobody chose can.
        $this->post("/api/admin/quick/edit/{$r['product_id']}", $this->editPayload($r['product_id'], ['colours' => json_encode([['name' => 'Burgundy', 'photo' => null]])]), ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/admin/quick/edit/{$r['product_id']}", $this->editPayload($r['product_id'], ['colours' => json_encode([['name' => 'Navy', 'photo' => null]])]), ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(['Navy'], array_column($this->getJson("/api/admin/quick/form/{$r['product_id']}")->json('form.colours'), 'name'));
    }

    #[Test]
    public function an_edit_can_swap_the_photos_and_keeps_the_single_sale_twin_in_step(): void
    {
        $r = $this->publish(['single_too' => '1', 'single_margin' => '0', 'single_fixed' => '5'])->assertOk()->json();
        $before = DB::table('product_images')->where('product_id', $r['product_id'])->orderBy('rank')->pluck('url')->all();

        // Drop the first photo, keep the second, add a new one in front; rename; move the single price.
        $this->post("/api/admin/quick/edit/{$r['product_id']}", $this->editPayload($r['product_id'], [
            'title' => 'Check Suit', 'single_price' => '90', 'single_margin' => '0', 'single_fixed' => '10',
            'photo_order' => json_encode([['file' => 0], ['url' => $before[1]], ['url' => 'https://evil.test/x.jpg']]),
            'images' => [UploadedFile::fake()->image('new.jpg', 600, 800)],
        ]), ['Accept' => 'application/json'])->assertOk()->assertJsonPath('single.price', 10000);

        $after = DB::table('product_images')->where('product_id', $r['product_id'])->orderBy('rank')->pluck('url')->all();
        $this->assertCount(2, $after);                                          // an address that isn't this piece's own is ignored
        $this->assertSame($before[1], $after[1]);
        $this->assertSame($after[0], DB::table('products')->where('id', $r['product_id'])->value('thumbnail'));
        $this->assertFalse(\App\Services\Media::exists($before[0]));           // the removed picture's file went with it
        $twin = DB::table('products')->where('id', $r['single']['product_id'])->first();
        $this->assertSame('Check Suit', $twin->title);
        $this->assertSame([10000], DB::table('variant_prices as vp')->join('product_variants as v', 'v.id', '=', 'vp.variant_id')->where('v.product_id', $twin->id)->pluck('vp.amount')->unique()->values()->all());

        // A piece on sale can't be left with no picture.
        $this->post("/api/admin/quick/edit/{$r['product_id']}", $this->editPayload($r['product_id'], ['photo_order' => '[]']), ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertCount(2, DB::table('product_images')->where('product_id', $r['product_id'])->get());
    }

    #[Test]
    public function when_each_colour_is_its_own_series_a_colour_added_later_opens_new_series(): void
    {
        $r = $this->publish(['colours' => '[{"name":"Black","photo":0}]', 'colour_mode' => 'series'])->assertOk()->json();
        $this->assertSame('series', $this->getJson("/api/admin/quick/form/{$r['product_id']}")->json('form.colour_mode'));

        $new = $this->post("/api/admin/quick/edit/{$r['product_id']}", $this->editPayload($r['product_id'], ['colours' => json_encode([['name' => 'Black', 'photo' => 0], ['name' => 'Grey', 'photo' => 1]])]), ['Accept' => 'application/json'])->assertOk()->json('codes');

        $this->assertCount(2, $new);                                            // Grey, in each of the two size runs
        $this->assertSame(4, DB::table('pack_campaigns')->count());
        $grey = DB::table('pack_campaigns')->where('colour', 'Grey')->orderBy('title')->get();
        $this->assertSame(['Three-Piece Check Suit · Grey · sizes 46–50', 'Three-Piece Check Suit · Grey · sizes 50–54'], $grey->pluck('title')->all());
        $this->assertSame(['open', 'open'], $grey->pluck('status')->all());
        $this->assertEqualsCanonicalizing(['46 / Grey', '48 / Grey', '50 / Grey'], DB::table('pack_slots as s')->join('product_variants as v', 'v.id', '=', 's.variant_id')->where('s.pack_campaign_id', $grey[0]->id)->pluck('v.title')->all());
    }

    #[Test]
    public function a_duplicate_is_a_new_series_with_its_own_copies_of_the_photos(): void
    {
        $r = $this->publish()->assertOk()->json();
        $f = $this->getJson("/api/admin/quick/form/{$r['product_id']}")->json('form');

        // What the form sends for a duplicate: no uploads, the pictures named by address — plus one nobody owns.
        $copy = $this->post('/api/admin/quick/series', [
            'title' => 'Three-Piece Check Suit in Linen', 'cost' => '70', 'margin' => '10', 'publish' => '1', 'origin' => 'TR', 'open_days' => '14',
            'size_runs' => json_encode($f['size_runs']), 'supplier' => json_encode($f['supplier']), 'catalogue_ids' => json_encode($f['catalogue_ids']),
            'photo_order' => json_encode(array_merge(array_map(fn ($u) => ['url' => $u], $f['photos']), [['url' => '/storage/products/not-a-real-photo.jpg']])),
        ], ['Accept' => 'application/json'])->assertOk()->json();

        $this->assertNotSame($r['product_id'], $copy['product_id']);
        $mine = DB::table('product_images')->where('product_id', $copy['product_id'])->pluck('url')->all();
        $this->assertCount(2, $mine);
        $this->assertSame([], array_intersect($mine, $f['photos']));             // copies, so deleting one piece's photo can't blank the other's
        foreach (array_merge($mine, $f['photos']) as $u) $this->assertTrue(\App\Services\Media::exists($u));
        $this->assertSame(4, DB::table('pack_campaigns')->count());              // the original's two, and the copy's two
        // With neither an upload nor a picture to copy, publishing is still refused.
        $this->post('/api/admin/quick/series', ['title' => 'X', 'cost' => '70', 'margin' => '10', 'publish' => '1', 'size_runs' => json_encode($f['size_runs'])], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('images');
    }

    #[Test]
    public function a_product_sold_singly_can_be_edited_too_gaining_sizes_and_stock(): void
    {
        $p = $this->post('/api/admin/quick/products', ['title' => 'Linen Shirt', 'cost' => '20', 'margin' => '50', 'sourcing' => 'local', 'publish' => '1',
            'sizes' => json_encode(['S', 'M']), 'stock' => json_encode(['S' => 2, 'M' => 3]), 'images' => [UploadedFile::fake()->image('a.jpg', 600, 800)]], ['Accept' => 'application/json'])->assertOk()->json();

        $f = $this->getJson("/api/admin/quick/form/{$p['product_id']}")->json('form');
        $this->assertSame(['product', ['S', 'M'], ['S' => 2, 'M' => 3], 'local', 20, 50], [$f['mode'], $f['sizes'], $f['stock'], $f['sourcing'], $f['cost'], $f['margin']]);

        $this->post("/api/admin/quick/edit/{$p['product_id']}", $this->editPayload($p['product_id'], ['sizes' => json_encode(['S', 'L']), 'stock' => json_encode(['S' => 5, 'L' => 4]), 'cost' => '22']), ['Accept' => 'application/json'])->assertOk()->assertJsonPath('price', 3300);

        // L is new; M was left off the list but is never deleted here (orders may point at it).
        $stock = DB::table('product_variants')->where('product_id', $p['product_id'])->pluck('inventory_quantity', 'title')->all();
        $this->assertEquals(['S' => 5, 'M' => 3, 'L' => 4], $stock);
        $this->assertSame([2200], DB::table('product_variants')->where('product_id', $p['product_id'])->pluck('cost_price')->unique()->values()->all());
    }

    #[Test]
    public function shipping_is_each_buyers_share_of_the_run_paid_up_front_in_the_price_with_no_markup(): void
    {
        // $60 + $5 profit, and a 1.5 kg suit at $15 a kilo: $22.50 each — a run of three costs $67.50 to bring in.
        $r = $this->publish(['margin' => '0', 'fixed' => '5', 'weight' => '1.5', 'ship_rate' => '15', 'single_too' => '1'])->assertOk()->json();
        $this->assertSame(6500 + 2250, $r['price']);

        $p = DB::table('products')->where('id', $r['product_id'])->first();
        $quick = json_decode($p->metadata, true)['quick'];
        $this->assertSame([1.5, 15, 2250], [$quick['weight'], $quick['ship_rate'], $quick['shipping']]);
        // What we pay the supplier is still the cost; shipping is kept apart from it.
        $this->assertSame([6000], DB::table('product_variants')->where('product_id', $p->id)->pluck('cost_price')->unique()->values()->all());

        // The single-sale twin weighs the same bought alone: its own price, plus the same shipping.
        $this->assertSame(9000 + 2250, $r['single']['price']);                 // $85 + $5 + $22.50

        // The buyer is told how much of the price is shipping, that it is shared, and that nothing more is due.
        $page = $this->getJson('/api/store/series/' . $r['codes'][0])->assertOk()->json('campaign');
        $this->assertSame(['share' => 2250, 'share_label' => '$22.50'], $page['shipping']);
        $this->assertSame(['included', '$22.50'], [$page['reputation']['sourcing']['shipping'], $page['reputation']['sourcing']['shipping_label']]);
        $this->assertStringContainsString('Shipping ($22.50) is included in the price', $page['reputation']['sourcing']['note']);
        $twin = $this->getJson('/api/store/products/' . $r['single']['handle'])->assertOk()->json('product.sourcing');
        $this->assertSame('included', $twin['shipping']);

        // The rate is the next series' default; the form reopens with what was typed.
        $this->assertSame(15.0, (float) \App\Services\QuickSeries::settings()['ship_rate']);
        $form = $this->getJson("/api/admin/quick/form/{$r['product_id']}")->assertOk()->json('form');
        $this->assertSame([1.5, 15], [$form['weight'], $form['ship_rate']]);

        // Editing the weight re-prices it for the next buyer.
        $this->post("/api/admin/quick/edit/{$r['product_id']}", ['title' => 'Three-Piece Check Suit', 'cost' => '60', 'margin' => '0', 'fixed' => '5', 'weight' => '2', 'ship_rate' => '15',
            'supplier' => json_encode(['name' => 'Mario casas mens wear']), 'origin' => 'TR', 'catalogue_ids' => json_encode(['cat_suits']),
            'photo_order' => json_encode(array_map(fn ($u) => ['url' => $u], $form['photos']))], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('$30.00', $this->getJson('/api/store/series/' . $r['codes'][0])->json('campaign.shipping.share_label'));

        // A piece listed with no weight has no shipping in its price — and says it is paid on collection.
        $plain = $this->publish(['title' => 'Plain Suit'])->assertOk()->json();
        $this->assertSame(8400, $plain['price']);
        $page = $this->getJson('/api/store/series/' . $plain['codes'][0])->json('campaign');
        $this->assertNull($page['shipping']);
        $this->assertSame('on_collection', $page['reputation']['sourcing']['shipping']);
        $this->assertStringContainsString('Shipping will be paid on collection.', $page['reputation']['sourcing']['note']);
    }

    #[Test]
    public function the_ai_gives_a_rough_weight_to_check_and_the_reader_fills_it_in(): void
    {
        // One fake for the whole test: stacked fakes answer in the order they were registered.
        $answer = '{"weight_kg": 1.55, "why": "A three-piece wool suit."}';
        Http::fake(function () use (&$answer) {
            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $answer]]]]], 'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 30]]);
        });

        $r = $this->postJson('/api/admin/quick/series/weight', ['title' => 'Three-Piece Check Suit', 'description' => 'Super 200 wool.'])->assertOk()->json();
        $this->assertSame([1.55, 'A three-piece wool suit.'], [$r['weight'], $r['why']]);
        $this->assertGreaterThan(0, $r['ai_cost']);
        $this->postJson('/api/admin/quick/series/weight', ['title' => ''])->assertStatus(422);
        $this->assertSame(0, DB::table('products')->count());                 // an estimate saves nothing

        // A nonsense answer is refused in words, not saved as a 400 kg dress.
        $answer = '{"weight_kg": 400}';
        $this->postJson('/api/admin/quick/series/weight', ['title' => 'Maxi Dress'])->assertStatus(422);
    }

    #[Test]
    public function pieces_listed_before_shipping_was_in_the_price_can_be_given_it_in_one_sitting(): void
    {
        $answer = '{"weight_kg": 1.5, "why": "A three-piece suit."}';
        Http::fake(function () use (&$answer) {
            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $answer]]]]], 'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 30]]);
        });
        $old = $this->publish(['margin' => '0', 'fixed' => '5', 'single_too' => '1'])->assertOk()->json();     // $65, and a twin at $90: no weight
        $done = $this->publish(['title' => 'Already Weighed', 'weight' => '1', 'ship_rate' => '15'])->assertOk()->json();

        // Only the pieces with no shipping in their price are listed — the series piece and its single-sale twin.
        $rows = collect($this->getJson('/api/admin/quick/shipping')->assertOk()->json('rows'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$old['product_id'], $old['single']['product_id']], $rows->keys()->all());
        $this->assertSame(['series', 6500, 2], [$rows[$old['product_id']]['kind'], $rows[$old['product_id']]['price'], $rows[$old['product_id']]['open_series']]);

        // AI gives each a rough weight; nothing is changed by asking.
        $est = $this->postJson('/api/admin/quick/shipping/estimate', ['ids' => $rows->keys()->all()])->assertOk()->json();
        $this->assertSame(1.5, $est['estimates'][$old['product_id']]['weight']);
        $this->assertSame(6500, (int) DB::table('variant_prices')->whereIn('variant_id', DB::table('product_variants')->where('product_id', $old['product_id'])->pluck('id'))->min('amount'));

        // Applying adds weight × rate to every size's price, and the page now says shipping is included.
        $r = $this->postJson('/api/admin/quick/shipping/apply', ['ship_rate' => 15, 'items' => [['id' => $old['product_id'], 'weight' => 1.5]]])->assertOk()->json();
        $this->assertSame([6500, 8750, 2250], [$r['updated'][0]['was'], $r['updated'][0]['now'], $r['updated'][0]['shipping']]);
        $this->assertSame([8750], DB::table('variant_prices')->whereIn('variant_id', DB::table('product_variants')->where('product_id', $old['product_id'])->pluck('id'))->pluck('amount')->unique()->values()->all());
        $this->assertSame('$22.50', $this->getJson('/api/store/series/' . $old['codes'][0])->json('campaign.shipping.share_label'));
        $this->assertCount(1, $r['rows']);                                       // the twin is still waiting; the series piece has left the list

        // Correcting the weight never stacks: the old shipping comes off before the new goes on.
        $r = $this->postJson('/api/admin/quick/shipping/apply', ['ship_rate' => 15, 'items' => [['id' => $old['product_id'], 'weight' => 2]]])->json();
        $this->assertSame([8750, 9500], [$r['updated'][0]['was'], $r['updated'][0]['now']]);

        // The quick form still opens on it, with its profit as it was and the weight filled in.
        $form = $this->getJson("/api/admin/quick/form/{$old['product_id']}")->assertOk()->json('form');
        $this->assertSame([60, 0, 5, 2], [$form['cost'], $form['margin'], $form['fixed'], $form['weight']]);

        // A weight of nothing, or a piece that doesn't exist, changes nothing.
        $this->postJson('/api/admin/quick/shipping/apply', ['ship_rate' => 15, 'items' => [['id' => $old['product_id'], 'weight' => 0]]])->assertStatus(422);
        $this->assertSame([], $this->postJson('/api/admin/quick/shipping/apply', ['ship_rate' => 15, 'items' => [['id' => 'prod_nope', 'weight' => 1]]])->json('updated'));
    }

    #[Test]
    public function the_markup_on_many_pieces_is_changed_at_once_and_shipping_is_left_alone(): void
    {
        $a = $this->publish(['margin' => '40', 'weight' => '1.5', 'ship_rate' => '15'])->assertOk()->json();      // $60 + 40% + $22.50 = $106.50
        $b = $this->publish(['title' => 'Plain Suit', 'margin' => '40'])->assertOk()->json();                       // $60 + 40% = $84
        DB::table('products')->insert(['id' => 'prod_nocost', 'title' => 'No Cost', 'handle' => 'no-cost', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'var_nc', 'product_id' => 'prod_nocost', 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_nc', 'variant_id' => 'var_nc', 'currency_code' => 'usd', 'amount' => 5000, 'created_at' => now()]);
        $priceOf = fn (string $id) => DB::table('variant_prices')->whereIn('variant_id', DB::table('product_variants')->where('product_id', $id)->pluck('id'))->pluck('amount')->unique()->values()->all();

        // The list says what each costs, sells for and leaves — shipping kept apart from the profit.
        $rows = collect($this->getJson('/api/admin/quick/prices')->assertOk()->json('rows'))->keyBy('id');
        $this->assertSame([6000, 10650, 2250, 2400, 40], [$rows[$a['product_id']]['cost'], $rows[$a['product_id']]['price'], $rows[$a['product_id']]['shipping'], $rows[$a['product_id']]['profit'], $rows[$a['product_id']]['margin']]);
        $this->assertNull($rows['prod_nocost']['profit']);

        // Cost plus five dollars on the ticked pieces: the shipping in one of them is untouched.
        $r = $this->postJson('/api/admin/quick/prices', ['ids' => [$a['product_id'], $b['product_id'], 'prod_nocost', 'prod_missing'], 'margin' => 0, 'fixed' => 5])->assertOk()->json();
        $this->assertSame(2, $r['skipped']);                                     // nothing to mark up on one; the other isn't there
        $this->assertSame([[10650, 8750, 500], [8400, 6500, 500]], array_map(fn ($u) => [$u['was'], $u['now'], $u['profit']], $r['updated']));
        $this->assertSame([[8750], [6500], [5000]], [$priceOf($a['product_id']), $priceOf($b['product_id']), $priceOf('prod_nocost')]);
        $this->assertSame('$22.50', $this->getJson('/api/store/series/' . $a['codes'][0])->json('campaign.shipping.share_label'));

        // The quick form opens on the new markup; a percentage is worked to the cent ($60 + 5% = $63).
        $this->assertSame([0, 5], [$this->getJson("/api/admin/quick/form/{$a['product_id']}")->json('form.margin'), $this->getJson("/api/admin/quick/form/{$a['product_id']}")->json('form.fixed')]);
        $this->postJson('/api/admin/quick/prices', ['ids' => [$b['product_id']], 'margin' => 5])->assertOk();
        $this->assertSame([6300], $priceOf($b['product_id']));

        $this->postJson('/api/admin/quick/prices', ['ids' => [], 'margin' => 5])->assertStatus(422);
        $this->postJson('/api/admin/quick/prices', ['ids' => [$b['product_id']], 'margin' => 900])->assertStatus(422);
    }

    #[Test]
    public function the_bag_says_how_much_of_its_prices_is_shipping_without_adding_it_again(): void
    {
        $r = $this->publish(['margin' => '0', 'fixed' => '5', 'weight' => '1.5', 'ship_rate' => '15', 'single_too' => '1'])->assertOk()->json();
        $twin = DB::table('product_variants')->where('product_id', $r['single']['product_id'])->value('id');
        \Illuminate\Support\Facades\Auth::guard('web')->logout();

        $this->postJson('/api/store/cart/line-items', ['variant_id' => $twin, 'quantity' => 2])->assertSuccessful();
        $cart = $this->getJson('/api/store/cart')->assertOk()->json('cart');
        $this->assertSame(2 * (9000 + 2250), $cart['subtotal']);              // the price already holds it…
        $this->assertSame(4500, $cart['shipping']['included_total']);        // …and the bag says how much of it is shipping
        $this->assertFalse($cart['shipping']['on_collection']);
    }
}
