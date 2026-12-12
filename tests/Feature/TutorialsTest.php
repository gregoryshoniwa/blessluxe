<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Agents\Agents;
use App\Services\Agents\Tutorials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Tutorial adverts: written scripts staff can change, made into portrait and landscape videos on a press. */
class TutorialsTest extends TestCase
{
    use RefreshDatabase;

    private int $polls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'app.url' => 'https://shop.test', 'services.google_ai.key' => 'k']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        // One callback: a job id for every start, then a finished clip for every ask.
        Http::fake(function (Sent $r) {
            if ($r->method() === 'POST') return Http::response(['id' => 'job_' . (++$this->polls), 'status' => 'in_progress']);

            return Http::response(['id' => 'job_x', 'status' => 'completed', 'model' => 'gemini-omni-1.2-flash',
                'usage' => ['total_input_tokens' => 1000, 'output_tokens_by_modality' => [['modality' => 'video', 'tokens' => 40000]]],
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'video', 'mime_type' => 'video/mp4', 'data' => base64_encode('MP4')]]]]]);
        });
        $this->actingAs(User::factory()->create(), 'web');
    }

    private function starts(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => $r->method() === 'POST')->map(fn (Sent $r) => $r->data())->values()->all();
    }

    #[Test]
    public function every_tutorial_is_written_out_and_a_change_can_be_undone(): void
    {
        $list = $this->getJson('/api/admin/tutorials')->assertOk()->json('tutorials');
        $this->assertSameSize(Tutorials::DEFINITIONS, $list);
        foreach ($list as $t) {
            $this->assertNotEmpty($t['hook'], $t['id']);
            $this->assertNotEmpty($t['scenes'], $t['id']);
            $this->assertLessThanOrEqual(30, $t['seconds'], $t['id']);
            $this->assertGreaterThan(0, $t['estimate']);
        }
        $id = $list[0]['id'];

        $this->putJson("/api/admin/tutorials/$id", ['hook' => 'Tired of chasing people in group chats?'])->assertOk()->assertJsonPath('tutorial.hook', 'Tired of chasing people in group chats?');
        $this->assertSame('Tired of chasing people in group chats?', Tutorials::find($id)['hook']);
        $this->postJson("/api/admin/tutorials/$id/reset")->assertOk()->assertJsonPath('tutorial.hook', $list[0]['hook']);
    }

    #[Test]
    public function portrait_and_landscape_are_made_together_in_two_parts_and_need_the_agents_on(): void
    {
        $id = Tutorials::all()[0]['id'];
        $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait', 'landscape'], 'style' => 'cartoon'])->assertStatus(422);
        $this->assertSame([], $this->starts());                                     // switched off: nothing was asked for

        Agents::setConfig(['enabled' => true]);
        DB::table('tutorials')->where('id', $id)->update(['scenes' => json_encode([
            ['from' => 0, 'to' => 10, 'voice' => 'Ever joined a group buy that never arrived?', 'visual' => 'A woman frowns at a group chat.'],
            ['from' => 10, 'to' => 22, 'voice' => 'On BLESSLUXE you pay the shop, not a person.', 'visual' => 'She smiles at the BLESSLUXE series page.'],
        ]), 'edited' => true]);
        // No scene ends where the two parts can be joined (12–15 s for a 22 s video): refused, nothing paid.
        $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'cartoon'])->assertStatus(422)->assertJsonFragment(['tutorial' => $this->getJson('/api/admin/tutorials')->json('tutorials.0')]);
        $this->assertSame([], $this->starts());

        DB::table('tutorials')->where('id', $id)->update(['scenes' => json_encode([
            ['from' => 0, 'to' => 6, 'voice' => 'Ever joined a group buy that never arrived?', 'visual' => 'A woman frowns at a group chat.'],
            ['from' => 6, 'to' => 15, 'voice' => 'Too many words here: on BLESSLUXE you pay the shop, never a person, and you see every single size that is taken, every single day, all week long.', 'visual' => 'She smiles.'],
            ['from' => 15, 'to' => 22, 'voice' => 'On BLESSLUXE you pay the shop, not a person.', 'visual' => 'She smiles at the BLESSLUXE series page.'],
        ])]);
        $this->assertStringContainsString('Scene 2 (6–15s) says', (string) $this->getJson('/api/admin/tutorials')->json('tutorials.0.timing_problem'));
        $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'cartoon'])->assertStatus(422);
        $this->assertSame([], $this->starts());

        DB::table('tutorials')->where('id', $id)->update(['scenes' => json_encode([
            ['from' => 0, 'to' => 15, 'voice' => 'Ever joined a group buy that never arrived?', 'visual' => 'A woman frowns at a group chat.'],
            ['from' => 15, 'to' => 22, 'voice' => 'On BLESSLUXE you pay the shop, not a person.', 'visual' => 'She smiles at the BLESSLUXE series page.'],
        ])]);
        $videos = $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait', 'landscape'], 'style' => 'cartoon'])->assertOk()->json('tutorial.videos');
        $this->assertCount(2, $videos);

        [$p, $l] = $this->starts();
        $this->assertSame(['9:16', '16:9'], [$p['response_format']['aspect_ratio'], $l['response_format']['aspect_ratio']]);
        $this->assertSame('15s', $p['response_format']['duration']);                // 22s: 15 first, then 7 more
        $prompt = end($p['input'])['text'];
        $this->assertStringContainsString('animated explainer', $prompt);
        $this->assertStringContainsString('Ever joined a group buy', $prompt);
        $this->assertStringContainsString('No children', $prompt);
        $this->assertStringNotContainsString('you pay the shop', $prompt);           // that line belongs to part two — never said twice
        $this->assertStringContainsString('finish the LAST word by 14 seconds', $prompt);

        // Part one back: kept, and part two asked for as its continuation.
        $v = $this->getJson('/api/admin/tutorials/videos/' . $videos[0]['id'])->assertOk()->json('video');
        $this->assertSame(['making', 2], [$v['status'], $v['stage']]);
        $this->assertNotNull($v['url']);
        $ext = $this->starts()[2];
        $this->assertSame('7s', $ext['response_format']['duration']);
        $this->assertArrayHasKey('previous_interaction_id', $ext);
        $this->assertStringContainsString('you pay the shop, not a person', end($ext['input'])['text']);
        $this->assertStringNotContainsString('Ever joined', end($ext['input'])['text']);
        $this->assertStringContainsString('On Blessluxure you pay the shop', end($ext['input'])['text']);   // said as the owner chose
        $this->assertStringContainsString('never readable words', $prompt);                              // no made-up app screens

        $v = $this->getJson('/api/admin/tutorials/videos/' . $videos[0]['id'])->assertOk()->json('video');
        $this->assertSame('ready', $v['status']);

        $this->deleteJson('/api/admin/tutorials/videos/' . $videos[0]['id'])->assertOk();
        $this->assertSame(1, DB::table('tutorial_videos')->count());
    }

    #[Test]
    public function a_thirty_second_script_is_made_in_three_parts_joined_at_scene_ends(): void
    {
        Agents::setConfig(['enabled' => true]);
        $t = $this->getJson('/api/admin/tutorials')->json('tutorials.0');
        $this->assertSame(30, $t['seconds']);
        $this->assertNull($t['timing_problem']);
        $this->assertSame([15, 23, 30], \App\Services\Agents\TutorialVideos::parts(Tutorials::find($t['id'])));
        // The hook is short enough to land in the first three seconds.
        $this->assertLessThanOrEqual(7, \App\Services\Agents\Speech::words($t['scenes'][0]['voice']));

        $id = $this->postJson("/api/admin/tutorials/{$t['id']}/videos", ['formats' => ['portrait'], 'style' => 'cartoon'])->assertOk()->json('tutorial.videos.0.id');
        // Part one comes back and part two is asked for; then part three; then it is done.
        $this->getJson("/api/admin/tutorials/videos/$id")->assertJsonPath('video.status', 'making')->assertJsonPath('video.stage', 2);
        $this->getJson("/api/admin/tutorials/videos/$id")->assertJsonPath('video.status', 'making')->assertJsonPath('video.stage', 3);
        $this->getJson("/api/admin/tutorials/videos/$id")->assertJsonPath('video.status', 'ready');
        $lengths = array_map(fn ($p) => $p['response_format']['duration'], $this->starts());
        $this->assertSame(['15s', '8s', '7s'], $lengths);
        // Each line is said in exactly one part.
        $has = array_map(fn ($p) => str_contains(json_encode($p), 'watch every size get taken'), $this->starts());
        $this->assertSame([false, true, false], $has);
    }

    #[Test]
    public function the_website_style_is_made_from_real_screenshots_and_refused_without_them(): void
    {
        Agents::setConfig(['enabled' => true]);
        $id = Tutorials::all()[0]['id'];
        $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'website'])->assertStatus(422)->assertJsonFragment(['error' => 'The website style is made from screenshots of the shop — add at least one.']);
        $this->assertSame([], $this->starts());

        $this->post("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'website', 'screenshots' => [UploadedFile::fake()->image('series.png', 390, 844)]], ['Accept' => 'application/json'])->assertOk();
        $sent = $this->starts()[0];
        $this->assertCount(2, $sent['input']);                                     // the screenshot, then the words
        $this->assertStringContainsString('do not invent new screens', end($sent['input'])['text']);
    }

    #[Test]
    public function every_built_in_script_can_be_said_in_time_and_the_new_features_have_one(): void
    {
        foreach (Tutorials::DEFINITIONS as $key => $d) {
            $this->assertNull(\App\Services\Agents\TutorialVideos::timingProblem($d), $key);
        }
        foreach (['fitting-room', 'fitting-video', 'collection-reference', 'affiliate-own'] as $key) $this->assertArrayHasKey($key, Tutorials::DEFINITIONS);

        // A script may ask for its own music and for no dead air: both reach the video model, as a genre and never a song.
        $launch = ['key' => 'meet-blessluxe'] + Tutorials::DEFINITIONS['meet-blessluxe'];
        $this->assertNull(\App\Services\Agents\TutorialVideos::timingProblem($launch, true));
        $prompt = \App\Services\Agents\TutorialVideos::prompt($launch, 'portrait', 'presenter', 0, 30);
        $this->assertStringContainsString('amapiano-style instrumental', $prompt);
        $this->assertStringContainsString('never an existing song', $prompt);
        $this->assertStringContainsString('NO DEAD AIR', $prompt);
        $this->assertStringNotContainsString('amapiano', \App\Services\Agents\TutorialVideos::prompt(['key' => 'returns'] + Tutorials::DEFINITIONS['returns'], 'portrait', 'presenter', 0, 15));
    }

    #[Test]
    public function a_person_chooses_which_stylist_presents_it_or_a_new_face(): void
    {
        Agents::setConfig(['enabled' => true]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $make = fn (string $name, string $status = 'active') => \App\Models\Persona::create(['name' => $name, 'gender' => 'woman', 'look' => 'A woman of about thirty.', 'status' => $status,
            'portrait_url' => \App\Services\Media::put('agents/personas', 'png', $png)]);
        $tari = $make('Tari'); $rudo = $make('Rudo'); $draft = $make('Preview', 'preview');

        $d = $this->getJson('/api/admin/tutorials')->assertOk()->json();
        $this->assertSame(['Rudo', 'Tari'], array_column($d['presenters'], 'name'));    // approved ones only
        $id = $d['tutorials'][0]['id'];

        // The one chosen is the one sent, and the video says who is in it.
        $t = $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'presenter', 'presenter' => (string) $rudo->id])->assertOk()->json('tutorial');
        $this->assertSame('Rudo', $t['videos'][0]['presenter']);
        $this->assertStringContainsString('the person in the reference portrait', json_encode($this->starts()[0]));

        // A new face: no portrait goes, nobody is named.
        $before = count($this->starts());
        $t = $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'presenter', 'presenter' => 'none'])->assertOk()->json('tutorial');
        $this->assertContains(null, array_column($t['videos'], 'presenter'));
        $this->assertStringNotContainsString('the person in the reference portrait', json_encode($this->starts()[$before]));

        // One that isn't approved (or doesn't exist) is refused before anything is asked for.
        $before = count($this->starts());
        $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'presenter', 'presenter' => (string) $draft->id])->assertStatus(422);
        $this->assertCount($before, $this->starts());
    }

    #[Test]
    public function talking_to_the_camera_is_one_pass_with_an_approved_stylist_and_never_a_testimonial(): void
    {
        config(['services.fal.key' => 'fal-test']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        $sent = [];
        Http::fake(function (Sent $r) use (&$sent) {
            if ($r->method() === 'POST') { $sent[] = [$r->url(), $r->data()]; return Http::response(['request_id' => 'fal_1', 'status_url' => 'https://queue.fal.run/x/requests/fal_1/status', 'response_url' => 'https://queue.fal.run/x/requests/fal_1']); }

            return Http::response(['status' => 'IN_PROGRESS']);
        });
        Agents::setConfig(['enabled' => true]);
        $id = Tutorials::all()[0]['id'];
        $go = fn (array $with) => $this->postJson("/api/admin/tutorials/$id/videos", ['formats' => ['portrait'], 'style' => 'talking'] + $with);

        // No stylist to be the face, Google, or "a new face": each refused before anything is asked for.
        $go(['engine' => 'seedance'])->assertStatus(422);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $tari = \App\Models\Persona::create(['name' => 'Tari', 'gender' => 'woman', 'look' => 'A woman of about thirty.', 'status' => 'active', 'portrait_url' => \App\Services\Media::put('agents/personas', 'png', $png)]);
        $go(['engine' => 'google'])->assertStatus(422);
        $go(['engine' => 'seedance', 'presenter' => 'none'])->assertStatus(422);
        $this->assertSame([], $sent);

        // With her: one pass, her portrait goes, and SHE says the lines — no narrator.
        $t = $go(['engine' => 'seedance', 'presenter' => (string) $tari->id])->assertOk()->json('tutorial');
        $this->assertSame('Tari', $t['videos'][0]['presenter']);
        $this->assertCount(1, $sent);
        $prompt = $sent[0][1]['prompt'];
        $this->assertCount(1, $sent[0][1]['image_urls']);
        $this->assertStringContainsString('SPEAKS EVERY LINE TO THE CAMERA', $prompt);
        $this->assertStringContainsString('(she says: "Wait. Don\'t send that money yet.")', $prompt);
        $this->assertStringNotContainsString('does NOT speak', $prompt);
        $this->assertStringNotContainsString('narration', $prompt);

        // She is AI: a script that has her vouch from experience is refused. No built-in script does.
        foreach (Tutorials::DEFINITIONS as $key => $d) $this->assertFalse(\App\Services\Agents\Guard::testimonial(implode(' ', array_column($d['scenes'], 'voice'))), $key);
        $scenes = Tutorials::find($id)['scenes'];
        $scenes[1]['voice'] = 'I ordered mine last week.';
        Tutorials::update($id, ['scenes' => $scenes]);
        $go(['engine' => 'seedance', 'presenter' => (string) $tari->id])->assertStatus(422);
        $this->assertCount(1, $sent);
    }

    #[Test]
    public function another_engine_makes_it_in_one_pass_from_a_picture_or_says_why_it_cannot(): void
    {
        config(['services.fal.key' => 'fal-test']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        $sent = [];
        Http::fake(function (Sent $r) use (&$sent) {
            if (str_contains($r->url(), 'queue.fal.run')) {
                if ($r->method() === 'POST') { $sent[] = [$r->url(), $r->data()]; return Http::response(['request_id' => 'fal_1', 'status_url' => 'https://queue.fal.run/x/requests/fal_1/status', 'response_url' => 'https://queue.fal.run/x/requests/fal_1']); }

                return Http::response(str_ends_with($r->url(), '/status') ? ['status' => 'COMPLETED'] : ['video' => ['url' => 'https://v3.fal.media/files/clip.mp4']]);
            }

            return Http::response('FAL-MP4');
        });
        Agents::setConfig(['enabled' => true]);
        $t = collect($this->getJson('/api/admin/tutorials')->json('tutorials'))->firstWhere('key', 'fitting-room');
        $engines = collect($t['engines'])->keyBy('id');
        // 30 seconds: too long for the 15-second engines, fine for Seedance (30 × $0.3024).
        $this->assertStringContainsString('at most 15 seconds', $engines['h3']['problem']);
        $this->assertNull($engines['seedance']['problem']);
        $this->assertSame(9.07, $engines['seedance']['estimate']);

        $shot = fn () => \Illuminate\Http\UploadedFile::fake()->image('page.png', 400, 800);
        // No picture to work from (cartoon), or an engine it is too long for: refused before anything is paid.
        $this->post("/api/admin/tutorials/{$t['id']}/videos", ['formats' => ['portrait'], 'style' => 'cartoon', 'engine' => 'seedance'], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/admin/tutorials/{$t['id']}/videos", ['formats' => ['portrait'], 'style' => 'website', 'engine' => 'h3', 'screenshots' => [$shot()]], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame([], $sent);

        $v = $this->post("/api/admin/tutorials/{$t['id']}/videos", ['formats' => ['portrait'], 'style' => 'website', 'engine' => 'seedance', 'screenshots' => [$shot()]], ['Accept' => 'application/json'])
            ->assertOk()->json('tutorial.videos.0');
        $this->assertSame(['making', 'Seedance 2.5 Flash'], [$v['status'], $v['engine']]);
        $this->assertStringContainsString('seedance', $sent[0][0]);
        $this->assertSame('30', $sent[0][1]['duration']);
        $this->assertStringContainsString('@Image1 is a real screenshot', $sent[0][1]['prompt']);

        // Collected in one go, and its cost is on the agents' books.
        $this->getJson("/api/admin/tutorials/videos/{$v['id']}")->assertOk()->assertJsonPath('video.status', 'ready')->assertJsonPath('video.cost', 9.072);
        $this->assertEqualsWithDelta(9.072, (float) DB::table('ai_usage_logs')->where('surface', 'agents')->where('kind', 'video')->sum('cost'), 0.001);
    }
}
