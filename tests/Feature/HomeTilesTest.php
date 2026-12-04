<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HomeTiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The home page's tile pictures: uploaded only, ordered by staff, capped, and public to read. */
class HomeTilesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function staff_give_a_tile_several_pictures_and_put_them_in_order(): void
    {
        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        DB::table('headings')->insert(['id' => 'head_w', 'name' => 'Women', 'handle' => 'women', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::factory()->create(), 'web');

        $keys = array_column($this->getJson('/api/admin/home-tiles')->assertOk()->json('tiles'), 'key');
        $this->assertSame(['series', 'hive', 'heading:head_w'], $keys);

        foreach (['a', 'b', 'c'] as $n) {
            $this->post('/api/admin/home-tiles/images', ['key' => 'series', 'image' => UploadedFile::fake()->image("$n.jpg", 600, 800)], ['Accept' => 'application/json'])->assertOk();
        }
        [$a, $b, $c] = HomeTiles::all()['series'];

        // Re-order and drop one; a URL that was never on the tile can't be slipped in.
        $this->putJson('/api/admin/home-tiles', ['key' => 'series', 'images' => [$c, 'https://evil.example/x.jpg', $a]])->assertOk();
        $this->assertSame([$c, $a], HomeTiles::all()['series']);
        Storage::disk('public')->assertMissing(ltrim(str_replace('/storage/', '', parse_url($b, PHP_URL_PATH)), '/'));

        // Unknown tiles are refused; so is a seventh picture.
        $this->post('/api/admin/home-tiles/images', ['key' => 'heading:nope', 'image' => UploadedFile::fake()->image('x.jpg')], ['Accept' => 'application/json'])->assertStatus(422);
        for ($i = 0; $i < 4; $i++) $this->post('/api/admin/home-tiles/images', ['key' => 'series', 'image' => UploadedFile::fake()->image("m$i.jpg")], ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/admin/home-tiles/images', ['key' => 'series', 'image' => UploadedFile::fake()->image('over.jpg')], ['Accept' => 'application/json'])->assertStatus(422);

        Auth::forgetGuards();
        $this->assertCount(HomeTiles::MAX, $this->getJson('/api/store/home-tiles')->assertOk()->json('tiles.series'));
        $this->putJson('/api/admin/home-tiles', ['key' => 'series', 'images' => []])->assertUnauthorized();
    }

    #[Test]
    public function an_ai_picture_is_made_on_request_kept_in_the_library_and_reused_without_paying_again(): void
    {
        Storage::fake('public');
        config(['filesystems.default' => 'local', 'services.google_ai.key' => 'test']);
        DB::table('headings')->insert(['id' => 'head_w', 'name' => 'Women', 'handle' => 'women', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::factory()->create(), 'web');
        $this->app->bind(\App\Services\AI\GeminiService::class, fn () => new \App\Services\AI\GeminiService('test-key'));

        $png = base64_encode(UploadedFile::fake()->image('x.png', 30, 40)->getContent());
        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent, $png) {
            $sent[] = $request->data();

            return \Illuminate\Support\Facades\Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => $png]]]]]],
                'usageMetadata' => ['promptTokenCount' => 200, 'candidatesTokenCount' => 1290]]);
        });

        // Nothing made yet; the page is told the price before anyone presses.
        $this->getJson('/api/admin/site-pictures?shape=3:4')->assertOk()->assertJson(['pictures' => [], 'ready' => true])->assertJsonStructure(['estimate', 'spent']);
        $this->postJson('/api/admin/site-pictures', ['prompt' => 'short', 'shape' => '3:4'])->assertStatus(422);
        $this->postJson('/api/admin/site-pictures', ['prompt' => 'A woman in a gold dress at sunset', 'shape' => '1:1'])->assertStatus(422);
        $this->assertSame([], $sent);

        $pic = $this->postJson('/api/admin/site-pictures', ['prompt' => 'A woman in a gold dress at sunset', 'shape' => '3:4'])->assertOk()->json('picture');
        $this->assertCount(1, $sent);
        $this->assertSame('3:4', $sent[0]['generationConfig']['imageConfig']['aspectRatio']);
        $asked = $sent[0]['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('A woman in a gold dress at sunset', $asked);
        $this->assertStringContainsString('Never show a child', $asked);                 // the shop's standing rule rides on every request
        $this->assertGreaterThan(0, $pic['cost']);
        $this->assertNull($pic['used_on']);

        // On two tiles from ONE render: the browser names it by id, and no second call is made.
        $this->postJson("/api/admin/site-pictures/{$pic['id']}/tile", ['key' => 'series'])->assertOk();
        $this->postJson("/api/admin/site-pictures/{$pic['id']}/tile", ['key' => 'heading:head_w'])->assertOk();
        $this->postJson("/api/admin/site-pictures/{$pic['id']}/tile", ['key' => 'series'])->assertStatus(422);       // already there
        $this->postJson("/api/admin/site-pictures/{$pic['id']}/tile", ['key' => 'heading:nope'])->assertStatus(422);
        $this->postJson('/api/admin/site-pictures/nope/tile', ['key' => 'series'])->assertStatus(404);
        $this->assertCount(1, $sent);
        $this->assertSame([$pic['url']], HomeTiles::all()['series']);
        $this->assertSame($pic['url'], $this->getJson('/api/store/home-tiles')->json('tiles.heading:head_w.0'));
        $this->assertSame('Series tile', $this->getJson('/api/admin/site-pictures')->json('pictures.0.used_on'));

        // While the home page shows it, it can't be deleted from the library…
        $this->deleteJson("/api/admin/site-pictures/{$pic['id']}")->assertStatus(422);
        // …and taking it off a tile keeps the file: it was paid for and is still on Women.
        $file = ltrim(str_replace('/storage/', '', parse_url($pic['url'], PHP_URL_PATH)), '/');
        $this->putJson('/api/admin/home-tiles', ['key' => 'series', 'images' => []])->assertOk();
        $this->putJson('/api/admin/home-tiles', ['key' => 'heading:head_w', 'images' => []])->assertOk();
        Storage::disk('public')->assertExists($file);
        $this->assertCount(1, $this->getJson('/api/admin/site-pictures?shape=3:4')->json('pictures'));
        $this->assertSame([], $this->getJson('/api/admin/site-pictures?shape=16:9')->json('pictures'));

        // Only when staff delete it from the library does it go.
        $this->deleteJson("/api/admin/site-pictures/{$pic['id']}")->assertOk();
        Storage::disk('public')->assertMissing($file);
        $this->assertSame([], $this->getJson('/api/admin/site-pictures')->json('pictures'));
    }

    #[Test]
    public function picture_ideas_are_written_from_what_is_in_that_section_and_only_search_online_when_asked(): void
    {
        DB::table('headings')->insert([
            ['id' => 'head_m', 'name' => 'Men', 'handle' => 'men', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'head_k', 'name' => 'Children', 'handle' => 'children', 'rank' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('catalogues')->insert(['id' => 'c_suits', 'heading_id' => 'head_m', 'name' => 'Suits', 'handle' => 'suits', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['p_suit', 'Checked Three-Piece Suit', 'published', true], ['p_draft', 'Unreleased Tuxedo', 'draft', true], ['p_dress', 'Satin Peplum Dress', 'published', false]] as [$id, $title, $status, $men]) {
            DB::table('products')->insert(['id' => $id, 'title' => $title, 'handle' => $id, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
            if ($men) DB::table('product_catalogue_map')->insert(['product_id' => $id, 'catalogue_id' => 'c_suits']);
        }
        $this->actingAs(User::factory()->create(), 'web');
        $this->app->bind(\App\Services\AI\GeminiService::class, fn () => new \App\Services\AI\GeminiService('test-key'));

        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent) {
            $sent[] = $request->data();
            $searching = isset($request->data()['tools']);

            return \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => "Here you go:\n1. **A man** in a checked three-piece suit stands in a bright atrium, morning light across the lapels. [1]\n2. A man in a cream linen suit walks a jacaranda-lined street at dusk, jacket over one shoulder.\n3. A man adjusts his cuff beside a tall window, charcoal wool catching soft grey daylight."]]],
                    'groundingMetadata' => $searching ? ['webSearchQueries' => ['menswear trends', 'occasion wear colours']] : [],
                ]],
                'usageMetadata' => ['promptTokenCount' => 500, 'candidatesTokenCount' => 200],
            ]);
        });

        // The Men tile: written from the pieces really on sale there — not a draft, not another department's.
        $r = $this->postJson('/api/admin/site-pictures/ideas', ['shape' => '3:4', 'key' => 'heading:head_m'])->assertOk()->json();
        $this->assertCount(3, $r['ideas']);
        $this->assertSame('A man in a checked three-piece suit stands in a bright atrium, morning light across the lapels.', $r['ideas'][0]);   // markdown and citation marks removed
        $this->assertSame([1, 0], [$r['based_on'], $r['searched']]);
        $asked = $sent[0]['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('Checked Three-Piece Suit', $asked);
        $this->assertStringNotContainsString('Unreleased Tuxedo', $asked);
        $this->assertStringNotContainsString('Satin Peplum Dress', $asked);
        $this->assertArrayNotHasKey('tools', $sent[0]);                                    // no search unless asked
        $plain = $r['cost'];

        // Asked to look online: the search tool is switched on, and each search is counted in the cost.
        $r = $this->postJson('/api/admin/site-pictures/ideas', ['shape' => '16:9', 'trends' => true])->assertOk()->json();
        $this->assertArrayHasKey('google_search', $sent[1]['tools'][0]);
        $this->assertSame(2, $r['searched']);
        $this->assertEqualsWithDelta($plain + 2 * \App\Services\AI\GeminiService::SEARCH_PER_QUERY, $r['cost'], 0.0002);
        $this->assertSame(2, $r['based_on']);                                              // the hero draws on the whole shop

        // A children's section is told to describe the clothes, never a child.
        $this->postJson('/api/admin/site-pictures/ideas', ['shape' => '3:4', 'key' => 'heading:head_k'])->assertOk();
        $this->assertStringContainsString('never describe a child', $sent[2]['system_instruction']['parts'][0]['text']);
        $this->assertStringNotContainsString('never describe a child', $sent[0]['system_instruction']['parts'][0]['text']);

        // Nothing here renders a picture or saves anything.
        $this->assertSame(0, DB::table('site_pictures')->count());
        $this->postJson('/api/admin/site-pictures/ideas', ['shape' => '3:4', 'key' => 'heading:nope'])->assertStatus(422);
    }
}
