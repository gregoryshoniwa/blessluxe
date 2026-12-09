<?php

namespace Tests\Feature;

use App\Models\ContentItem;
use App\Models\User;
use App\Services\Agents\Agents;
use App\Services\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Lookbooks: several approved drafts' pictures as one Facebook album / Instagram carousel.
 * The Director only chooses and writes a line; the pieces, prices and links are the shop's.
 */
class LookbooksTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private array $sent = [];
    private array $bodies = [];
    /** What the Director answers. */
    private array $answer = ['pieces' => ['l3', 'l1', 'l2', 'l9'], 'title' => 'Sunday best', 'intro' => 'Three easy pieces for a slow Sunday in the city.'];
    private int $photos = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'app.url' => 'https://shop.test', 'services.google_ai.key' => 'k', 'services.meta_social.token' => 'sys-token', 'services.meta_social.page_id' => 'PAGE']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        \Illuminate\Support\Facades\Cache::forget('agents.connections');
        Http::fake(function (Sent $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->sent[] = $r->method() . ' ' . $path;
            $this->bodies[$r->method() . ' ' . $path][] = $r->data();
            if (str_contains($r->url(), ':generateContent')) {
                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->answer)]]]]], 'usageMetadata' => ['promptTokenCount' => 400, 'candidatesTokenCount' => 60]]);
            }

            return match (true) {
                $r->method() === 'GET' && str_ends_with($path, '/PAGE') => Http::response(['name' => 'BLESSLUXE', 'access_token' => 'page-token', 'instagram_business_account' => ['id' => 'IG1', 'username' => 'blessluxe']]),
                str_ends_with($path, '/PAGE/photos') => Http::response(['id' => 'PH' . (++$this->photos)]),
                str_ends_with($path, '/PAGE/feed') => Http::response(['id' => 'PAGE_77']),
                str_ends_with($path, '/PAGE_77') => Http::response(['permalink_url' => 'https://facebook.test/posts/77']),
                str_ends_with($path, '/IG1/media') => Http::response(['id' => ($r->data()['media_type'] ?? '') === 'CAROUSEL' ? 'CAR1' : 'CH' . (++$this->photos)]),
                str_ends_with($path, '/CAR1') => Http::response(['status_code' => 'FINISHED']),
                str_ends_with($path, '/IG1/media_publish') => Http::response(['id' => 'MEDIA9']),
                str_ends_with($path, '/MEDIA9') => Http::response(['permalink' => 'https://instagram.test/p/9']),
                default => Http::response([], 404),
            };
        });
        Agents::setConfig(['enabled' => true]);
    }

    private function draft(int $n, int $cents, string $status = 'approved'): ContentItem
    {
        $photo = Media::put('products', 'png', base64_decode(self::PNG));
        DB::table('products')->insert(['id' => "prod_$n", 'title' => "Piece $n", 'handle' => "piece-$n", 'status' => 'published', 'thumbnail' => $photo, 'description' => 'A dress.', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => "var_$n", 'product_id' => "prod_$n", 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => "vp_$n", 'variant_id' => "var_$n", 'currency_code' => 'usd', 'amount' => $cents, 'created_at' => now()]);
        $link = "https://shop.test/shop/piece-$n";
        $price = '$' . number_format($cents / 100, 2);

        return ContentItem::create(['status' => $status, 'subject_type' => 'product', 'subject_id' => "prod_$n", 'product_id' => "prod_$n", 'title' => "Piece $n",
            'caption' => "Yours for $price.", 'link' => $link, 'image_url' => $photo, 'image_ai' => true, 'facts' => ['price' => $price, 'price_cents' => $cents, 'link' => $link, 'department' => 'Women'],
            'variants' => ['instagram' => "Yours for $price.", 'facebook' => "Yours for $price."], 'created_at' => now()->subMinutes(10 - $n)]);
    }

    private function staff(): static { return $this->actingAs(User::factory()->create(), 'web'); }

    #[Test]
    public function the_director_chooses_from_approved_drafts_and_the_prices_are_written_by_the_shop(): void
    {
        $this->draft(1, 9000); $this->draft(2, 4550); $this->draft(3, 12000);
        $this->draft(4, 3000, 'review');                       // not approved: never offered
        $this->staff();

        $this->getJson('/api/admin/agents/lookbooks')->assertOk()->assertJsonPath('ready', 3);
        $made = $this->postJson('/api/admin/agents/lookbooks')->assertOk()->assertJsonPath('lookbook.status', 'review')->assertJsonPath('lookbook.title', 'Sunday best')->json('lookbook');

        // The model was shown references and names — never a price, an id or a link.
        $asked = json_encode(collect($this->bodies)->first(fn ($b, $k) => str_contains($k, 'generateContent')));
        $this->assertStringNotContainsString('90.00', $asked);
        $this->assertStringNotContainsString('prod_1', $asked);

        // An invented reference (l9) is dropped; the pieces are the real three, with LIVE prices and links.
        $this->assertCount(3, $made['pieces']);
        $fb = $made['captions']['facebook'];
        $this->assertStringContainsString('Piece 1 — $90.00', $fb);
        $this->assertStringContainsString('https://shop.test/shop/piece-2?utm_source=facebook', $fb);
        $this->assertStringContainsString('Image styled with AI', $fb);
        $this->assertStringNotContainsString('https://', $made['captions']['instagram']);
        $this->assertStringContainsString('#BLESSLUXE', $made['captions']['instagram']);

        // A price change before posting is simply what the caption says.
        DB::table('variant_prices')->where('id', 'vp_1')->update(['amount' => 9500]);
        $this->assertStringContainsString('Piece 1 — $95.00', $this->getJson('/api/admin/agents/lookbooks')->json('lookbooks.0.captions.facebook'));
    }

    #[Test]
    public function a_line_that_names_a_price_or_a_promise_is_not_kept_and_too_few_drafts_is_said(): void
    {
        $this->draft(1, 9000); $this->draft(2, 4550);
        $this->staff();
        $this->postJson('/api/admin/agents/lookbooks')->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'at least 3'));

        $this->draft(3, 12000);
        $this->answer = ['pieces' => ['l1', 'l2', 'l3'], 'title' => 'All under $50', 'intro' => 'Free delivery on every piece this week!'];
        $made = $this->postJson('/api/admin/agents/lookbooks')->assertOk()->json('lookbook');
        $this->assertSame('This week at BLESSLUXE', $made['title']);
        $this->assertSame('', $made['intro']);

        // Staff typing one in can't approve it either.
        $this->putJson("/api/admin/agents/lookbooks/{$made['id']}", ['intro' => 'Everything at a discount'])->assertOk()->assertJsonPath('lookbook.issues.0', fn ($i) => str_contains($i, 'discount'));
        $this->putJson("/api/admin/agents/lookbooks/{$made['id']}", ['status' => 'approved'])->assertStatus(422);
    }

    #[Test]
    public function it_is_posted_only_once_approved_as_one_album_and_one_carousel_once_each(): void
    {
        $this->draft(1, 9000); $this->draft(2, 4550); $this->draft(3, 12000);
        $this->staff();
        $id = $this->postJson('/api/admin/agents/lookbooks')->json('lookbook.id');

        // Not approved: nothing goes anywhere.
        $this->postJson("/api/admin/agents/lookbooks/$id/publish", ['platform' => 'facebook'])->assertOk()->assertJsonPath('result.status', 'failed');
        $this->assertNotContains('POST /v25.0/PAGE/feed', $this->sent);

        $this->putJson("/api/admin/agents/lookbooks/$id", ['status' => 'approved'])->assertOk()->assertJsonPath('lookbook.status', 'approved');
        $this->postJson("/api/admin/agents/lookbooks/$id/publish", ['platform' => 'facebook'])->assertOk()->assertJsonPath('result.permalink', 'https://facebook.test/posts/77')->assertJsonPath('lookbook.status', 'posted');
        // Three unpublished photos, attached to ONE feed post.
        $this->assertCount(3, $this->bodies['POST /v25.0/PAGE/photos']);
        $feed = $this->bodies['POST /v25.0/PAGE/feed'][0];
        $this->assertCount(3, $feed['attached_media']);
        $this->assertStringContainsString('media_fbid', $feed['attached_media'][0]);
        $this->assertStringContainsString('Piece 3 — $120.00', $feed['message']);

        $this->postJson("/api/admin/agents/lookbooks/$id/publish", ['platform' => 'instagram'])->assertOk()->assertJsonPath('result.permalink', 'https://instagram.test/p/9');
        $ig = $this->bodies['POST /v25.0/IG1/media'];
        $this->assertCount(4, $ig);                                     // three children and the carousel over them
        $this->assertSame('true', $ig[0]['is_carousel_item']);
        $this->assertSame('CAROUSEL', $ig[3]['media_type']);
        $this->assertCount(3, explode(',', $ig[3]['children']));

        // Pressed again: nothing is sent twice.
        $before = count($this->sent);
        $this->postJson("/api/admin/agents/lookbooks/$id/publish", ['platform' => 'facebook'])->assertOk()->assertJsonPath('result.status', 'posted');
        $this->assertSame(0, count(array_filter(array_slice($this->sent, $before), fn ($s) => str_starts_with($s, 'POST'))));
    }

    #[Test]
    public function a_piece_taken_off_sale_is_left_out_and_with_too_few_left_it_is_refused(): void
    {
        foreach ([1, 2, 3, 4] as $n) $this->draft($n, 5000 + $n * 100);
        $this->answer['pieces'] = ['l1', 'l2', 'l3', 'l4'];
        $this->staff();
        $id = $this->postJson('/api/admin/agents/lookbooks')->assertJsonCount(4, 'lookbook.pieces')->json('lookbook.id');
        $this->putJson("/api/admin/agents/lookbooks/$id", ['status' => 'approved'])->assertOk();

        DB::table('products')->where('id', 'prod_2')->update(['status' => 'draft']);
        $this->getJson('/api/admin/agents/lookbooks')->assertJsonPath('lookbooks.0.dropped', 1)->assertJsonCount(3, 'lookbooks.0.pieces');
        $this->postJson("/api/admin/agents/lookbooks/$id/publish", ['platform' => 'facebook'])->assertJsonPath('result.status', 'posted');
        $this->assertStringNotContainsString('Piece 2', $this->bodies['POST /v25.0/PAGE/feed'][0]['message']);
        $this->assertCount(3, $this->bodies['POST /v25.0/PAGE/photos']);

        DB::table('products')->where('id', 'prod_3')->update(['status' => 'draft']);
        $this->postJson("/api/admin/agents/lookbooks/$id/publish", ['platform' => 'instagram'])->assertJsonPath('result.status', 'failed')->assertJsonPath('result.error', fn ($e) => str_contains($e, 'can still be bought'));
        $this->assertArrayNotHasKey('POST /v25.0/IG1/media', $this->bodies);
    }
}
