<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Agents\YouTube;
use App\Services\AI\ShopKnowledge;
use App\Services\Media;
use App\Services\TutorialLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The library's videos on YouTube and Facebook, the catalogue that fills uploads in, and the links LUXE gives. */
class TutorialLibraryLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'filesystems.default' => 'local', 'app.url' => 'https://shop.test',
            'services.youtube.client_id' => 'yt-id', 'services.youtube.client_secret' => 'yt-secret']);
        // ONE fake: Google's sign-in and YouTube's resumable upload.
        Http::fake(function (Sent $r) {
            $u = $r->url();
            if (str_contains($u, 'oauth2.googleapis.com/token')) return Http::response(['access_token' => 'yt-access', 'refresh_token' => 'yt-refresh', 'expires_in' => 3600, 'scope' => implode(' ', YouTube::SCOPES)]);
            if (str_contains($u, '/youtube/v3/channels')) return Http::response(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'BLESSLUXE', 'customUrl' => '@blessluxe']]]]);
            if (str_contains($u, 'upload/youtube/v3/videos') && $r->method() === 'POST') return Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=abc']);
            if (str_contains($u, 'upload_id=abc')) return Http::response(['id' => 'short123'], 201);

            return Http::response(['error' => ['message' => 'unexpected ' . $u]], 500);
        });
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
    }

    private function item(string $audience = 'customers', array $extra = []): string
    {
        $id = (string) Str::ulid();
        DB::table('tutorial_library')->insert($extra + ['id' => $id, 'title' => 'How to hold a size', 'about' => 'Holding a size without paying', 'audience' => $audience,
            'url' => Media::put('tutorials/library', 'mp4', 'MP4-BYTES'), 'format' => 'portrait', 'seconds' => 20, 'bytes' => 9, 'source' => 'upload',
            'active' => true, 'sent' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function connectYouTube(): void
    {
        $go = $this->get('/api/admin/agents/youtube/connect');
        parse_str((string) parse_url($go->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->get('/api/admin/agents/youtube/callback?code=c&state=' . $q['state']);
    }

    #[Test]
    public function a_video_goes_to_youtube_once_as_a_short_with_who_can_see_it_chosen_by_the_person(): void
    {
        $id = $this->item();
        $this->connectYouTube();

        // Nothing is pre-chosen: no privacy, no upload.
        $this->postJson("/api/admin/tutorial-library/$id/publish", ['platform' => 'youtube'])->assertStatus(422);
        $this->assertCount(0, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'upload/youtube')));

        $this->postJson("/api/admin/tutorial-library/$id/publish", ['platform' => 'youtube', 'privacy' => 'public'])
            ->assertOk()->assertJsonPath('item.youtube_url', 'https://www.youtube.com/shorts/short123');
        $start = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => str_contains($r->url(), 'upload/youtube') && $r->method() === 'POST');
        $this->assertTrue($start['status']['containsSyntheticMedia']);
        $this->assertStringContainsString('Voice made with AI', $start['snippet']['description']);

        // A second press answers with the same link and uploads nothing more.
        $this->postJson("/api/admin/tutorial-library/$id/publish", ['platform' => 'youtube', 'privacy' => 'public'])->assertOk();
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'upload_id=abc')));
    }

    #[Test]
    public function a_pasted_link_must_be_that_platforms_own_address(): void
    {
        $id = $this->item();
        $this->putJson("/api/admin/tutorial-library/$id", ['youtube_url' => 'https://evil.example/shorts/abc'])->assertStatus(422);
        $this->putJson("/api/admin/tutorial-library/$id", ['facebook_url' => 'https://www.facebook.com/reel/123456'])->assertOk()
            ->assertJsonPath('item.facebook_url', 'https://www.facebook.com/reel/123456');
        $this->putJson("/api/admin/tutorial-library/$id", ['facebook_url' => null])->assertOk()->assertJsonPath('item.facebook_url', null);
    }

    #[Test]
    public function luxe_is_given_the_links_on_every_channel_but_never_a_staff_guide_or_a_switched_off_one(): void
    {
        $this->item('customers', ['youtube_url' => 'https://www.youtube.com/shorts/aaa111']);
        $this->item('staff', ['title' => 'Staff: drafts', 'youtube_url' => 'https://www.youtube.com/shorts/staff11']);
        $this->item('customers', ['title' => 'Off one', 'active' => false, 'youtube_url' => 'https://www.youtube.com/shorts/off111']);
        $k = ShopKnowledge::block();
        $this->assertStringContainsString('https://www.youtube.com/shorts/aaa111', $k);
        $this->assertStringNotContainsString('staff11', $k);
        $this->assertStringNotContainsString('off111', $k);
    }

    #[Test]
    public function the_catalogue_names_every_library_video_once_and_an_upload_keeps_its_file_name(): void
    {
        $cat = TutorialLibrary::catalogue();
        $this->assertArrayHasKey('hold-a-size.mp4', $cat);
        $this->assertArrayHasKey('what-is-a-series.mp4', $cat);
        foreach ($cat as $name => $c) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+\.mp4$/', $name);
            $this->assertArrayHasKey($c['audience'], TutorialLibrary::AUDIENCES);
            $this->assertGreaterThanOrEqual(10, mb_strlen($c['about']), $name);
            $this->assertLessThanOrEqual(300, mb_strlen($c['about']), $name);
            $this->assertLessThanOrEqual(120, mb_strlen($c['title']), $name);
        }
        $this->assertSame('customers', $this->getJson('/api/admin/tutorial-library')->assertOk()->json('catalogue')['hold-a-size.mp4']['audience']);

        $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 2000);
        $c = $cat['hold-a-size.mp4'];
        $fields = ['title' => $c['title'], 'about' => $c['about'], 'audience' => $c['audience']];
        $this->post('/api/admin/tutorial-library', $fields + ['file' => UploadedFile::fake()->createWithContent('hold-a-size.mp4', $mp4)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('item.file_name', 'hold-a-size.mp4');
        // The same file twice is refused, so "Add many" can be run again safely.
        $this->post('/api/admin/tutorial-library', $fields + ['file' => UploadedFile::fake()->createWithContent('hold-a-size.mp4', $mp4)], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }
}
