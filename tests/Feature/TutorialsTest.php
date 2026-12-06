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
            $this->assertLessThanOrEqual(25, $t['seconds'], $t['id']);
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
}
