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
}
