<?php

namespace Tests\Feature;

use App\Models\ContentItem;
use App\Models\User;
use App\Services\Agents\Agents;
use App\Services\Agents\Publisher;
use App\Services\Agents\Stories;
use App\Services\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stories: a draft's picture full-screen on Facebook and Instagram for a day — as the
 * picture, or as a short clip of it with music that a person asked for and the budget paid.
 */
class StoriesTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** Every request, as "METHOD path", and what was sent with it. */
    private array $sent = [];
    private array $bodies = [];
    private bool $clipFails = false;
    private bool $reelsOff = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'app.url' => 'https://shop.test', 'services.google_ai.key' => 'k', 'services.meta_social.token' => 'sys-token', 'services.meta_social.page_id' => 'PAGE']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        \Illuminate\Support\Facades\Cache::forget('agents.connections');
        // ONE fake for the video model and Meta (Laravel runs every stub for each request).
        Http::fake(function (Sent $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->sent[] = $r->method() . ' ' . $path;
            $this->bodies[$r->method() . ' ' . $path] = $r->data();
            if (str_contains($r->url(), '/interactions')) {
                if ($r->method() === 'POST') return Http::response(['id' => 'job_1', 'status' => 'in_progress']);
                if ($this->clipFails) return Http::response(['id' => 'job_1', 'status' => 'failed', 'error' => ['message' => 'no']]);

                return Http::response(['id' => 'job_1', 'status' => 'completed', 'model' => 'gemini-omni-1.2-flash',
                    'usage' => ['total_input_tokens' => 1000, 'total_thought_tokens' => 0, 'output_tokens_by_modality' => [['modality' => 'video', 'tokens' => 34752]]],
                    'steps' => [['type' => 'model_output', 'content' => [['type' => 'video', 'mime_type' => 'video/mp4', 'data' => base64_encode('STORY-MP4')]]]]]);
            }

            return match (true) {
                $r->method() === 'GET' && str_ends_with($path, '/PAGE') => Http::response(['name' => 'BLESSLUXE', 'access_token' => 'page-token', 'instagram_business_account' => ['id' => 'IG1', 'username' => 'blessluxe']]),
                str_ends_with($path, '/PAGE/photos') => Http::response(['id' => 'PH1']),
                str_ends_with($path, '/PAGE/photo_stories') => Http::response(['success' => true, 'post_id' => 'STORY1']),
                str_ends_with($path, '/PAGE/video_stories') => Http::response(($r->data()['upload_phase'] ?? '') === 'start' ? ['video_id' => 'V9', 'upload_url' => 'https://rupload.facebook.com/video-upload/v25.0/V9'] : ['success' => true, 'post_id' => 'STORY2']),
                str_ends_with($path, '/PAGE/video_reels') => Http::response(($r->data()['upload_phase'] ?? '') === 'start' ? ($this->reelsOff ? ['error' => ['message' => 'not eligible']] : ['video_id' => 'R7', 'upload_url' => 'https://rupload.facebook.com/video-upload/v25.0/R7']) : ['success' => true], $this->reelsOff ? 400 : 200),
                str_ends_with($path, '/PAGE/videos') => Http::response(['id' => 'VID5']),
                str_ends_with($path, '/VID5') => Http::response(['permalink_url' => '/BLESSLUXE/videos/5/']),
                str_contains($r->url(), 'rupload.facebook.com') => Http::response(['success' => true]),
                str_ends_with($path, '/IG1/media') => Http::response(['id' => 'CONT1']),
                str_ends_with($path, '/CONT1') => Http::response(['status_code' => 'FINISHED']),
                str_ends_with($path, '/IG1/media_publish') => Http::response(['id' => 'MEDIA9']),
                str_ends_with($path, '/MEDIA9') => Http::response(['permalink' => 'https://instagram.test/s/9']),
                default => Http::response([], 404),
            };
        });
    }

    private function draft(string $status = 'approved', string $heading = 'Women'): ContentItem
    {
        $photo = Media::put('products', 'png', base64_decode(self::PNG));
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Piece 1', 'handle' => 'piece-1', 'status' => 'published', 'thumbnail' => $photo, 'description' => 'A long linen dress.', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 9000, 'created_at' => now()]);
        $link = 'https://shop.test/shop/piece-1';

        return ContentItem::create(['status' => $status, 'subject_type' => 'product', 'subject_id' => 'prod_1', 'product_id' => 'prod_1', 'title' => 'Piece 1',
            'caption' => 'Yours for $90.00.', 'link' => $link, 'image_url' => $photo, 'facts' => ['price' => '$90.00', 'price_cents' => 9000, 'link' => $link, 'department' => $heading],
            'variants' => ['instagram' => 'Yours for $90.00.', 'facebook' => "Yours for \$90.00.\n\n$link"]]);
    }

    private function staff(): static { return $this->actingAs(User::factory()->create(), 'web'); }

    #[Test]
    public function the_picture_goes_up_as_a_story_once_in_each_place_whole_on_a_phone_shaped_canvas(): void
    {
        $item = $this->draft();
        $this->staff();

        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook_story'])->assertOk()->assertJsonPath('result.status', 'posted')
            ->assertJsonPath('item.posts.facebook_story.status', 'posted');
        // An unpublished photo, then made a story — never a feed post.
        $this->assertSame('false', collect($this->bodies['POST /v25.0/PAGE/photos'])->firstWhere('name', 'published')['contents']);
        $this->assertContains('POST /v25.0/PAGE/photo_stories', $this->sent);

        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram_story'])->assertOk()->assertJsonPath('result.permalink', 'https://instagram.test/s/9');
        $made = $this->bodies['POST /v25.0/IG1/media'];
        $this->assertSame('STORIES', $made['media_type']);
        $d = getimagesizefromstring((string) Media::get(str_replace('https://shop.test', '', $made['image_url'])));
        $this->assertSame([1080, 1920], [$d[0], $d[1]]);

        // Pressed again: the same story, nothing sent twice.
        $posts = fn () => count(array_filter($this->sent, fn ($s) => str_starts_with($s, 'POST')));
        $before = $posts();
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook_story'])->assertOk()->assertJsonPath('result.status', 'posted');
        $this->assertSame($before, $posts());
        // A story never decides that the draft itself is "posted".
        $this->assertSame('approved', $item->fresh()->status);
    }

    #[Test]
    public function a_clip_with_music_is_made_on_a_press_paid_once_and_posted_as_the_story(): void
    {
        Agents::setConfig(['enabled' => true]);
        $item = $this->draft();
        $this->staff();

        $this->getJson('/api/admin/agents')->assertJsonPath('story_music.1.id', 'amapiano');
        $this->postJson("/api/admin/agents/items/{$item->id}/story", ['music' => 'amapiano'])->assertOk()->assertJsonPath('item.story_status', 'making');
        $asked = json_encode($this->bodies['POST /v1beta/interactions'] ?? collect($this->bodies)->first(fn ($b, $k) => str_contains($k, 'interactions')));
        $this->assertStringContainsString('amapiano instrumental', $asked);
        $this->assertStringContainsString('NO voice', $asked);
        // While it is being made the story can't go up half-done.
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook_story'])->assertStatus(422);

        $done = $this->getJson("/api/admin/agents/items/{$item->id}/story")->assertOk()->assertJsonPath('item.story_status', 'ready')->json('item');
        $this->assertSame('STORY-MP4', Media::get($done['story_url']));
        $cost = $item->fresh()->cost;
        $this->assertGreaterThan(0.3, $cost);
        $this->getJson("/api/admin/agents/items/{$item->id}/story")->assertOk();
        $this->assertSame($cost, $item->fresh()->cost);

        // Facebook: start, the bytes, finish — marked as made with AI.
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook_story'])->assertOk()->assertJsonPath('result.status', 'posted');
        $this->assertContains('POST /video-upload/v25.0/V9', $this->sent);
        $this->assertSame('true', $this->bodies['POST /v25.0/PAGE/video_stories']['is_ai_generated']);
        // Instagram fetches the clip itself.
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram_story'])->assertOk();
        $this->assertStringEndsWith('.mp4', $this->bodies['POST /v25.0/IG1/media']['video_url']);

        // "Use the picture instead" throws the clip away.
        $this->deleteJson("/api/admin/agents/items/{$item->id}/story")->assertOk()->assertJsonPath('item.story_status', null);
        $this->assertFalse(Media::exists($done['story_url']));
    }

    #[Test]
    public function a_drafts_reel_goes_to_facebook_as_a_reel_not_a_feed_video_between_black_bars(): void
    {
        $item = $this->draft();
        $item->update(['video_status' => 'ready', 'video_url' => Media::put('agents/reels', 'mp4', 'REEL-MP4')]);
        $this->staff();

        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertOk()->assertJsonPath('result.permalink', 'https://www.facebook.com/reel/R7');
        $this->assertContains('POST /video-upload/v25.0/R7', $this->sent);
        $this->assertNotContains('POST /v25.0/PAGE/videos', $this->sent);
        $finish = $this->bodies['POST /v25.0/PAGE/video_reels'];
        $this->assertSame(['finish', 'PUBLISHED', 'true'], [$finish['upload_phase'], $finish['video_state'], $finish['is_ai_generated']]);
        $this->assertStringContainsString('$90.00', $finish['description']);
    }

    #[Test]
    public function when_facebook_will_not_start_a_reel_it_is_still_posted_as_a_video(): void
    {
        $this->reelsOff = true;
        $item = $this->draft();
        $item->update(['video_status' => 'ready', 'video_url' => Media::put('agents/reels', 'mp4', 'REEL-MP4')]);
        $this->staff();

        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertOk()->assertJsonPath('result.status', 'posted');
        $this->assertContains('POST /v25.0/PAGE/videos', $this->sent);
    }

    #[Test]
    public function no_clip_while_off_or_for_children_and_a_failed_one_says_so(): void
    {
        $item = $this->draft('approved', 'Children');
        $this->staff();
        $this->postJson("/api/admin/agents/items/{$item->id}/story")->assertStatus(422);              // switched off
        Agents::setConfig(['enabled' => true]);
        $this->postJson("/api/admin/agents/items/{$item->id}/story")->assertStatus(422);              // a children's piece
        $this->assertNotContains('POST /v1beta/interactions', $this->sent);

        $item->update(['facts' => ['department' => 'Women'] + $item->facts]);
        $this->clipFails = true;
        $this->postJson("/api/admin/agents/items/{$item->id}/story")->assertOk();
        $this->getJson("/api/admin/agents/items/{$item->id}/story")->assertOk()->assertJsonPath('item.story_status', 'failed');
        $this->assertSame(0.0, (float) $item->fresh()->cost);
    }

    #[Test]
    public function ticked_stories_ride_on_the_approval_and_a_sold_out_piece_is_not_shown(): void
    {
        Agents::setConfig(['enabled' => true, 'auto_post' => ['facebook', 'facebook_story', 'instagram_story']]);
        $item = $this->draft('review');
        $this->staff();

        $this->assertSame(['facebook', 'facebook_story', 'instagram_story'], Publisher::dueOnApproval($item));
        $this->assertSame(['facebook', 'facebook_story', 'instagram_story'], Agents::settings()['auto_post']);

        // Taken down since: the story is refused at the door, with the reason.
        $item->update(['status' => 'approved']);
        DB::table('products')->where('id', 'prod_1')->update(['status' => 'draft']);
        $r = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook_story'])->assertStatus(422)->json('result');
        $this->assertStringContainsString('Not posted', $r['error']);
        $this->assertNotContains('POST /v25.0/PAGE/photo_stories', $this->sent);
    }
}
