<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AI\AgentContext;
use App\Services\AI\Tools\ToolRegistry;
use App\Services\TutorialLibrary;
use App\Services\WhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The tutorial library: what LUXE may send on WhatsApp, to whom, and when. */
class TutorialLibraryTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '263772223334';
    private const STAFF = '263771112223';
    /** What went to Meta, in order: ['text', body] or ['video', link]. */
    private array $out = [];
    private int $luxe = 0;
    private ?string $sendId = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['filesystems.default' => 'local', 'app.url' => 'https://blessluxe.com', 'services.whatsapp' => array_merge((array) config('services.whatsapp'), [
            'token' => 'tok_test', 'phone_number_id' => '111', 'app_secret' => 'shh', 'luxe' => true,
        ])]);
        putenv('GOOGLE_AI_API_KEY=test');

        // ONE fake: LUXE asks for the video on her first turn and writes her words on the second; Meta takes every send.
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'generativelanguage')) {
                $this->luxe++;
                $part = $this->luxe === 1 && $this->sendId
                    ? ['functionCall' => ['name' => 'send_tutorial', 'args' => ['id' => $this->sendId]]]
                    : ['text' => 'Holding a size is free — a short video is coming that shows you how.'];

                return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]]]], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20]]);
            }
            if (str_ends_with($url, '/messages')) {
                $d = $request->data();
                $this->out[] = [$d['type'], $d['type'] === 'video' ? $d['video']['link'] : ($d['text']['body'] ?? '')];

                return Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]);
            }

            return Http::response([], 404);
        });
    }

    private function item(string $audience, array $extra = []): string
    {
        $id = (string) Str::ulid();
        DB::table('tutorial_library')->insert($extra + [
            'id' => $id, 'title' => ucfirst($audience) . ' guide', 'about' => 'How something works for ' . $audience, 'audience' => $audience,
            'url' => 'https://cdn.test/tutorials/' . $audience . '.mp4', 'format' => 'portrait', 'seconds' => 60, 'bytes' => 4000000,
            'source' => 'upload', 'active' => true, 'sent' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function deliver(string $text, string $from = self::CUSTOMER): void
    {
        static $n = 0;
        $body = json_encode(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '111'],
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Rudo']]],
            'messages' => [['from' => $from, 'id' => 'wamid.in.' . (++$n), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/api/store/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'shh')], $body)->assertOk();
    }

    #[Test]
    public function luxe_sends_the_video_she_chose_right_after_her_words(): void
    {
        $this->sendId = $this->item('customers');
        $this->deliver('How do I hold a size?');

        $this->assertSame('text', $this->out[0][0]);
        $this->assertStringContainsString('video is coming', $this->out[0][1]);
        $this->assertSame(['video', 'https://cdn.test/tutorials/customers.mp4'], $this->out[1]);
        $this->assertSame(1, (int) DB::table('tutorial_library')->where('id', $this->sendId)->value('sent'));
        $this->assertSame('video', DB::table('whatsapp_messages')->where('direction', 'out')->orderByDesc('created_at')->orderByDesc('id')->value('kind'));
    }

    #[Test]
    public function the_same_video_goes_to_the_same_person_once_a_day(): void
    {
        $id = $this->item('customers');
        TutorialLibrary::queue(self::CUSTOMER, $id);
        $this->assertSame(1, TutorialLibrary::sendQueued(self::CUSTOMER));
        TutorialLibrary::queue(self::CUSTOMER, $id);
        $this->assertSame(0, TutorialLibrary::sendQueued(self::CUSTOMER));
        $this->assertCount(1, array_filter($this->out, fn ($o) => $o[0] === 'video'));
    }

    #[Test]
    public function who_may_be_sent_what_is_decided_in_code(): void
    {
        $customers = $this->item('customers');
        $staff = $this->item('staff');
        $affiliates = $this->item('affiliates');
        $off = $this->item('customers', ['active' => false, 'title' => 'Switched off']);

        $ids = fn (string $phone) => array_column(TutorialLibrary::offerFor($phone), 'id');
        // A stranger: customers' videos, and affiliates' while the programme is in the menu (it ships shown) — never a switched-off one.
        $this->assertEqualsCanonicalizing([$customers, $affiliates], $ids(self::CUSTOMER));
        $this->assertIsString(TutorialLibrary::queue(self::CUSTOMER, $staff));
        $this->assertIsString(TutorialLibrary::queue(self::CUSTOMER, $off));

        // A number linked as STAFF also gets the staff guides.
        $user = User::factory()->create();
        DB::table('whatsapp_staff_numbers')->insert(['phone' => self::STAFF, 'user_id' => $user->id, 'name' => 'Owner', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertEqualsCanonicalizing([$customers, $staff, $affiliates], $ids(self::STAFF));

        // The programme taken out of the menu: its videos stop too.
        \App\Services\SiteLinks::setConfig(array_merge(\App\Services\SiteLinks::settings(), ['affiliate' => false]));
        $this->assertSame([$customers], $ids(self::CUSTOMER));
    }

    #[Test]
    public function the_tool_is_whatsapp_only_and_the_website_keeps_its_twelve(): void
    {
        $tools = new ToolRegistry();
        $this->assertCount(12, $tools->definitions());
        $this->assertNotContains('send_tutorial', array_column($tools->definitions(), 'name'));
        $this->assertContains('send_tutorial', WhatsApp::LUXE_TOOLS);
        $this->assertNotContains('send_tutorial', \App\Services\Messenger::LUXE_TOOLS);
        $this->assertFalse($tools->execute('send_tutorial', [], new AgentContext(sessionId: 'web'))['success']);
    }

    #[Test]
    public function only_an_mp4_whatsapp_will_take_is_added(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'web');
        $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 2000);
        $fields = ['title' => 'How to hold a size', 'about' => 'Holding a size without paying, and when you pay', 'audience' => 'customers'];

        $this->post('/api/admin/tutorial-library', $fields + ['file' => UploadedFile::fake()->createWithContent('clip.mov', "not a video at all")], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $r = $this->post('/api/admin/tutorial-library', $fields + ['file' => UploadedFile::fake()->createWithContent('clip.mp4', $mp4), 'format' => 'portrait', 'seconds' => 62], ['Accept' => 'application/json'])
            ->assertOk()->json('item');
        $this->assertSame('customers', $r['audience']);
        $this->assertSame(62, $r['seconds']);

        // Removing an upload deletes its file.
        $this->deleteJson('/api/admin/tutorial-library/' . $r['id'])->assertOk();
        $this->assertSame(0, DB::table('tutorial_library')->count());
    }

    #[Test]
    public function a_deleted_ai_tutorial_leaves_the_library(): void
    {
        $this->item('customers', ['source' => 'tutorial_video:vid123']);
        TutorialLibrary::forgetTutorialVideo('vid123');
        $this->assertSame(0, DB::table('tutorial_library')->count());
    }
}
