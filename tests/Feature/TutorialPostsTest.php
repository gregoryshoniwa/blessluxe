<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Agents\Tutorials;
use App\Services\Agents\YouTube;
use App\Services\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A finished tutorial video goes to the shop's channels on a press: once each, labelled as AI, with the platform's own reason on a refusal. */
class TutorialPostsTest extends TestCase
{
    use RefreshDatabase;

    private bool $youtubeRefuses = false;
    private string $tiktokStatus = 'PUBLISH_COMPLETE';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'app.url' => 'https://shop.test',
            'services.meta_social.token' => 'meta-token', 'services.meta_social.page_id' => '111',
            'services.youtube.client_id' => 'yt-id', 'services.youtube.client_secret' => 'yt-secret',
            'services.tiktok.client_key' => 'tt-key', 'services.tiktok.client_secret' => 'tt-secret']);
        // ONE fake for every platform (Laravel runs every stub for each request).
        Http::fake(function (Sent $r) {
            $u = $r->url();
            // Google / YouTube
            if (str_contains($u, 'oauth2.googleapis.com/token')) return Http::response(['access_token' => 'yt-access', 'refresh_token' => 'yt-refresh', 'expires_in' => 3600, 'scope' => implode(' ', YouTube::SCOPES)]);
            if (str_contains($u, '/youtube/v3/channels')) return Http::response(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'BLESSLUXE', 'customUrl' => '@blessluxe']]]]);
            if (str_contains($u, 'upload/youtube/v3/videos') && $r->method() === 'POST') {
                return $this->youtubeRefuses ? Http::response(['error' => ['message' => 'no', 'errors' => [['reason' => 'accessNotConfigured']]]], 403)
                    : Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=abc']);
            }
            if (str_contains($u, 'upload_id=abc')) return Http::response(['id' => 'vid123'], 201);
            // TikTok
            if (str_contains($u, 'creator_info/query')) return Http::response(['data' => ['creator_username' => 'blessluxe', 'creator_nickname' => 'BLESSLUXE', 'privacy_level_options' => ['PUBLIC_TO_EVERYONE', 'SELF_ONLY']], 'error' => ['code' => 'ok']]);
            if (str_contains($u, 'publish/video/init')) return Http::response(['data' => ['publish_id' => 'pub1', 'upload_url' => 'https://upload.tiktok.test/put'], 'error' => ['code' => 'ok']]);
            if (str_contains($u, 'upload.tiktok.test')) return Http::response('', 201);
            if (str_contains($u, 'publish/status/fetch')) return Http::response(['data' => ['status' => $this->tiktokStatus, 'publicaly_available_post_id' => ['777']], 'error' => ['code' => 'ok']]);
            // Meta
            if (str_contains($u, 'graph-video.facebook.com')) return Http::response(['id' => 'fbvid']);
            if (str_contains($u, '/fbvid')) return Http::response(['permalink_url' => '/reel/fbvid']);
            if (str_contains($u, 'graph.facebook.com') && str_contains($u, '/111')) return Http::response(['name' => 'BLESSLUXE Page', 'access_token' => 'page-token', 'instagram_business_account' => ['id' => '222', 'username' => 'blessluxe']]);

            return Http::response(['error' => ['message' => 'unexpected ' . $u]], 500);
        });
        $this->actingAs(User::factory()->create(), 'web');
    }

    private function video(string $format = 'portrait'): string
    {
        $t = Tutorials::all()[0];
        $id = 'tv_' . $format;
        DB::table('tutorial_videos')->insert(['id' => $id, 'tutorial_id' => $t['id'], 'format' => $format, 'style' => 'presenter', 'status' => 'ready', 'stage' => 1, 'seconds' => 22,
            'url' => Media::put('agents/tutorials', 'mp4', 'MP4-BYTES'), 'cost' => 1.5, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function sent(string $needle): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => str_contains($r->url(), $needle))->values()->all();
    }

    #[Test]
    public function youtube_is_connected_by_a_person_and_a_portrait_video_goes_up_as_a_short_marked_as_ai(): void
    {
        $id = $this->video();
        // Not connected: refused before anything is sent.
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'youtube', 'caption' => 'How a series works', 'privacy' => 'public'])->assertStatus(422);
        $this->assertCount(0, $this->sent('upload/youtube'));

        // The sign-in: our own single-use state, then Google's code.
        $go = $this->get('/api/admin/agents/youtube/connect')->assertRedirect();
        parse_str((string) parse_url($go->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame('https://shop.test/api/admin/agents/youtube/callback', $q['redirect_uri']);
        $this->get('/api/admin/agents/youtube/callback?state=wrong&code=c')->assertRedirect();
        $this->assertFalse(YouTube::connection()['connected']);
        // Pressed on the agents' page, so that is where the person comes back to — never an address from the request.
        $go = $this->get('/api/admin/agents/youtube/connect?from=agents');
        parse_str((string) parse_url($go->headers->get('Location'), PHP_URL_QUERY), $q);
        $back = $this->get('/api/admin/agents/youtube/callback?code=c&state=' . $q['state'])->assertRedirect();
        $this->assertStringContainsString('/admin/agents?youtube=connected', (string) $back->headers->get('Location'));
        $this->assertTrue(YouTube::connection()['connected']);
        $go = $this->get('/api/admin/agents/youtube/connect?from=https://evil.example');
        parse_str((string) parse_url($go->headers->get('Location'), PHP_URL_QUERY), $q);
        $back = $this->get('/api/admin/agents/youtube/callback?code=c&state=' . $q['state'])->assertRedirect();
        $this->assertStringContainsString('/admin/tutorials?youtube=', (string) $back->headers->get('Location'));
        // The tokens are kept encrypted, never in the clear.
        $this->assertStringNotContainsString('yt-refresh', (string) DB::table('settings')->where('key', YouTube::KEY)->value('value'));

        // Who can see it is the person's choice — nothing is assumed.
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'youtube', 'caption' => 'How a series works'])->assertStatus(422);

        $r = $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'youtube', 'caption' => 'How a series works', 'title' => 'What is a <series>?', 'privacy' => 'unlisted'])->assertOk();
        $r->assertJsonPath('posts.youtube.status', 'posted')->assertJsonPath('posts.youtube.permalink', 'https://www.youtube.com/shorts/vid123');
        $start = $this->sent('uploadType=resumable')[0];
        $this->assertSame('What is a series?', $start['snippet']['title']);
        $this->assertStringContainsString('#Shorts', $start['snippet']['description']);
        $this->assertSame(['privacyStatus' => 'unlisted', 'selfDeclaredMadeForKids' => false, 'containsSyntheticMedia' => true], $start['status']);
        $this->assertSame('MP4-BYTES', $this->sent('upload_id=abc')[0]->body());

        // Once: a second press sends nothing more.
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'youtube', 'caption' => 'x', 'privacy' => 'public'])->assertOk();
        $this->assertCount(1, $this->sent('upload_id=abc'));
    }

    #[Test]
    public function a_refusal_keeps_the_platforms_reason_and_can_be_tried_again(): void
    {
        $id = $this->video('landscape');
        $go = $this->get('/api/admin/agents/youtube/connect');
        parse_str((string) parse_url($go->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->get('/api/admin/agents/youtube/callback?code=c&state=' . $q['state']);

        $this->youtubeRefuses = true;
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'youtube', 'caption' => 'Delivery', 'privacy' => 'public'])
            ->assertStatus(422)->assertJsonPath('posts.youtube.status', 'failed');
        $this->assertStringContainsString('YouTube Data API v3 is not switched on', (string) DB::table('tutorial_posts')->value('error'));

        $this->youtubeRefuses = false;
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'youtube', 'caption' => 'Delivery', 'privacy' => 'public'])
            ->assertOk()->assertJsonPath('posts.youtube.permalink', 'https://www.youtube.com/watch?v=vid123');   // landscape: an ordinary video
        $this->assertSame(1, DB::table('tutorial_posts')->count());
    }

    #[Test]
    public function facebook_gets_the_bytes_with_the_ai_line_and_tiktok_needs_every_choice(): void
    {
        $id = $this->video();
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'facebook', 'caption' => 'How a series works'])
            ->assertOk()->assertJsonPath('posts.facebook.permalink', 'https://www.facebook.com/reel/fbvid');
        $this->assertStringContainsString('Video made with AI.', json_encode($this->sent('graph-video')[0]->data()));

        // Instagram fetches the clip itself, so it can never work from a laptop — and says so.
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'instagram', 'caption' => 'How a series works'])->assertStatus(422);
        $this->assertNotEmpty(DB::table('tutorial_posts')->where('platform', 'instagram')->value('error'));

        // TikTok is never one of the plain posts: its screen's choices are required.
        $this->postJson("/api/admin/tutorials/videos/$id/post", ['platform' => 'tiktok', 'caption' => 'x'])->assertStatus(422);
        $this->postJson("/api/admin/tutorials/videos/$id/tiktok", ['caption' => 'x', 'privacy' => 'SELF_ONLY'])->assertStatus(422);     // no consent
        $this->assertCount(0, $this->sent('publish/video/init'));

        // Connected, with every choice made.
        DB::table('settings')->insert(['key' => 'agents.tiktok', 'value' => json_encode(\Illuminate\Support\Facades\Crypt::encryptString(json_encode([
            'access_token' => 'tt-a', 'refresh_token' => 'tt-r', 'display_name' => 'BLESSLUXE', 'access_expires_at' => now()->addHour()->toIso8601String(), 'refresh_expires_at' => now()->addYear()->toIso8601String()]))), 'updated_at' => now()]);
        $this->postJson("/api/admin/tutorials/videos/$id/tiktok", ['caption' => 'How a series works', 'privacy' => 'SELF_ONLY', 'comment' => true, 'consent' => true])
            ->assertOk()->assertJsonPath('post.status', 'posted')->assertJsonPath('post.permalink', 'https://www.tiktok.com/@blessluxe/video/777');
        $init = $this->sent('publish/video/init')[0];
        $this->assertTrue($init['post_info']['is_aigc']);
        $this->assertTrue($init['post_info']['disable_duet']);
        $this->assertFalse($init['post_info']['disable_comment']);

        // The page lists where it went, and deleting the video forgets the rows.
        $this->getJson('/api/admin/tutorials')->assertJsonPath('channels.youtube.connected', false);
        $this->deleteJson("/api/admin/tutorials/videos/$id")->assertOk();
        $this->assertSame(0, DB::table('tutorial_posts')->count());
    }
}
