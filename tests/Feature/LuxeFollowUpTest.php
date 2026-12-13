<?php

namespace Tests\Feature;

use App\Services\AI\AgentContext;
use App\Services\AI\ShopKnowledge;
use App\Services\AI\Tools\ToolRegistry;
use App\Services\LuxeFollowUp;
use App\Services\Messenger;
use App\Services\WhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * LUXE comes back ONCE to a WhatsApp chat that went quiet, before its 24 hours
 * close: only in the daytime, never to STOP / a supplier / a chat a person has,
 * never twice, and never with a price, pressure or a link that isn't ours.
 * Also: her web search is for the world, never for the shop, and she is told
 * what the shop is for without ever being given a number to repeat.
 */
class LuxeFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '263771234567';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp' => array_merge((array) config('services.whatsapp'), [
            'token' => 'tok_test', 'phone_number_id' => '111', 'app_secret' => 'shh', 'luxe' => true,
        ]), 'app.url' => 'https://shop.test', 'services.google_ai.api_key' => 'test-key']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        // Noon in Harare.
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Meta and Gemini behind ONE callback; `$draft` is what the model answers. */
    private function fake(array|string $draft): void
    {
        Http::fake(function (Sent $r) use ($draft) {
            if (str_contains($r->url(), 'graph.facebook.com')) return Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]);

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => is_string($draft) ? $draft : json_encode($draft)]]]]], 'usageMetadata' => ['promptTokenCount' => 400, 'candidatesTokenCount' => 60]]);
        });
    }

    /** Someone who wrote `$hoursAgo` hours ago, was answered, and has been quiet since. */
    private function chat(float $hoursAgo = 19, array $contact = [], string $phone = self::PHONE): void
    {
        $at = now()->subMinutes((int) round($hoursAgo * 60));
        DB::table('whatsapp_contacts')->insert($contact + [
            'phone' => $phone, 'name' => 'Rudo Moyo', 'last_inbound_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        foreach ([['in', 'Hi, is this shop real? I want a dress for a wedding in January'], ['out', 'Hello Rudo! Yes — you only ever pay at our checkout. What colour were you thinking of?']] as $i => [$dir, $body]) {
            DB::table('whatsapp_messages')->insert([
                'id' => (string) Str::ulid(), 'phone' => $phone, 'direction' => $dir, 'kind' => 'text', 'body' => $body,
                'status' => $dir === 'in' ? 'received' : 'sent', 'wa_message_id' => 'wamid.' . $phone . $i,
                'created_at' => $at->copy()->addSeconds($i), 'updated_at' => $at,
            ]);
        }
    }

    private function sentToMeta(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => str_contains($r->url(), 'graph.facebook.com') && str_ends_with($r->url(), '/messages'))->map(fn (Sent $r) => $r->data())->values()->all();
    }

    private function askedOfGemini(): int
    {
        return collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'generateContent'))->count();
    }

    private const GOOD = ['send' => true, 'why' => 'asked about a wedding dress', 'message' => "Hi Rudo, still thinking about a dress for the wedding? Tell me the colour you like and I'll look for you.\nNew series go up here: https://shop.test/shop/series"];

    #[Test]
    public function a_quiet_chat_is_followed_up_once_before_its_day_closes(): void
    {
        $this->fake(self::GOOD);
        $this->chat(19);

        $r = LuxeFollowUp::run();
        $this->assertSame(1, $r['sent']);
        $sent = $this->sentToMeta();
        $this->assertCount(1, $sent);
        $this->assertSame('text', $sent[0]['type']);
        $this->assertStringContainsString('Hi Rudo', $sent[0]['text']['body']);
        $this->assertNotNull(DB::table('whatsapp_contacts')->value('followed_up_at'));

        // The model was handed the conversation and the facts — and no number to repeat.
        $asked = json_encode(collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $x) => str_contains($x->url(), 'generateContent'))->data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('wedding in January', $asked);
        $this->assertStringContainsString('First name: Rudo', $asked);
        $this->assertStringContainsString('https://shop.test/account/signup', $asked);

        // An hour later, and tomorrow: nothing more.
        LuxeFollowUp::run();
        Carbon::setTestNow(now()->addHours(3));
        LuxeFollowUp::run();
        $this->assertCount(1, $this->sentToMeta());
        $this->assertSame(1, $this->askedOfGemini());
    }

    #[Test]
    public function too_soon_too_late_or_at_night_nothing_is_sent(): void
    {
        $this->fake(self::GOOD);
        $this->chat(5);                                    // still fresh
        $this->chat(23.8, [], '263772222222');             // the window is about to close
        $this->chat(30, [], '263773333333');               // closed
        $this->assertSame(0, LuxeFollowUp::run()['sent']);

        // Due — but it is one in the morning in Harare.
        $this->chat(19, [], '263774444444');
        Carbon::setTestNow(Carbon::parse('2026-12-14 23:00:00', 'UTC'));
        DB::table('whatsapp_contacts')->where('phone', '263774444444')->update(['last_inbound_at' => now()->subHours(19)]);
        $r = LuxeFollowUp::run();
        $this->assertSame(0, $r['sent']);
        $this->assertStringContainsString('Harare', (string) $r['why']);
        $this->assertSame(0, $this->askedOfGemini());
    }

    #[Test]
    public function stop_a_person_in_the_chat_a_supplier_or_the_switch_all_keep_her_quiet(): void
    {
        $this->fake(self::GOOD);
        $this->chat(19, ['opted_out_at' => now()->subHours(18)], '263771000001');
        $this->chat(19, ['needs_human_at' => now()->subHours(18)], '263771000002');
        $this->chat(19, ['luxe_paused_until' => now()->addHours(2)], '263771000003');
        // A person on the team answered in this chat.
        $this->chat(19, [], '263771000004');
        DB::table('whatsapp_messages')->where('phone', '263771000004')->where('direction', 'out')->update(['admin_id' => '1']);
        // A supplier the buyer is talking to.
        $this->chat(19, [], '263771000005');
        DB::table('supplier_leads')->insert(['id' => (string) Str::ulid(), 'name' => 'Istanbul Moda', 'phone' => '263771000005', 'status' => 'talking', 'created_at' => now(), 'updated_at' => now()]);
        // Followed up last week.
        $this->chat(19, ['followed_up_at' => now()->subDays(5)], '263771000006');

        $this->assertSame(0, LuxeFollowUp::run()['sent']);
        $this->assertCount(0, $this->sentToMeta());
        $this->assertSame(0, $this->askedOfGemini());

        // And with the switch off, not even someone who is due.
        $this->chat(19);
        LuxeFollowUp::setConfig(['enabled' => 0]);
        $this->assertSame(0, LuxeFollowUp::run()['sent']);
        $this->assertSame(0, $this->askedOfGemini());
    }

    #[Test]
    public function she_may_decide_not_to_write_and_is_not_asked_again(): void
    {
        $this->fake(['send' => false, 'why' => 'they said goodbye', 'message' => '']);
        $this->chat(19);

        $this->assertSame(0, LuxeFollowUp::run()['sent']);
        $this->assertCount(0, $this->sentToMeta());
        LuxeFollowUp::run();
        $this->assertSame(1, $this->askedOfGemini());
    }

    #[Test]
    public function a_draft_with_a_price_pressure_or_a_strange_link_never_leaves(): void
    {
        foreach ([
            'The dress is $45 — shall I hold it?',
            'Hurry, only 2 left in your size!',
            'We offer free delivery this week.',
            'Have a look here: https://bit.ly/abc',
            'Apply here: https://shop.test/shops/affiliate/apply',
            'I am a real person, promise.',
            'This one is guaranteed to fit.',
        ] as $bad) {
            $this->assertNotNull(LuxeFollowUp::problem($bad), $bad);
        }
        foreach ([
            "Hi Rudo, still looking for that wedding dress? I'm here when you are.",
            'New series are posted here: https://t.me/blessluxe_series',
            'You can open a free account at https://shop.test/account/signup and I will remember your size.',
        ] as $fine) {
            $this->assertNull(LuxeFollowUp::problem($fine), $fine);
        }

        // End to end: the model wrote a price, so nothing is sent.
        $this->fake(['send' => true, 'why' => 'x', 'message' => 'Hi Rudo, the navy dress is $63 today!']);
        $this->chat(19);
        $this->assertSame(0, LuxeFollowUp::run()['sent']);
        $this->assertCount(0, $this->sentToMeta());
    }

    #[Test]
    public function staff_switch_it_and_bound_its_numbers(): void
    {
        $admin = \App\Models\User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->fake(self::GOOD);

        $state = $this->actingAs($admin)->getJson('/api/admin/whatsapp/follow-up')->assertOk()->json();
        $this->assertSame(1, $state['settings']['enabled']);

        $state = $this->actingAs($admin)->putJson('/api/admin/whatsapp/follow-up', ['enabled' => 0, 'after_hours' => 2, 'per_day' => 99999, 'rest_days' => 1])->assertOk()->json();
        $this->assertSame(0, $state['settings']['enabled']);
        $this->assertSame(LuxeFollowUp::LIMITS['after_hours'][0], $state['settings']['after_hours']);
        $this->assertSame(LuxeFollowUp::LIMITS['per_day'][1], $state['settings']['per_day']);
        $this->assertSame(LuxeFollowUp::LIMITS['rest_days'][0], $state['settings']['rest_days']);

        $this->getJson('/api/admin/whatsapp/follow-up')->assertOk();
        auth()->logout();
    }

    #[Test]
    public function web_search_is_for_the_world_never_for_the_shop_and_only_in_a_chat_channel(): void
    {
        $this->fake('Navy and blush are common for summer weddings; avoid white.');
        $tools = new ToolRegistry();

        // Not on the website or in the voice session.
        $this->assertNotContains('search_web', array_column($tools->definitions(), 'name'));
        $this->assertCount(12, $tools->definitions());
        $this->assertContains('search_web', WhatsApp::LUXE_TOOLS);
        $this->assertContains('search_web', Messenger::LUXE_TOOLS);

        $ctx = new AgentContext(sessionId: 'wa_' . self::PHONE, extra: ['whatsapp_phone' => self::PHONE]);

        // A question about us is refused before anything is asked of Google.
        foreach (['BLESSLUXE delivery fee Harare', 'what is your price for the navy suit', 'bless luxe owner'] as $ours) {
            $this->assertFalse($tools->execute('search_web', ['query' => $ours], $ctx)['success'], $ours);
        }
        $this->assertSame(0, $this->askedOfGemini());

        $r = $tools->execute('search_web', ['query' => 'what colours to wear to a summer wedding'], $ctx);
        $this->assertTrue($r['success']);
        $this->assertStringContainsString('Navy and blush', $r['data']['found_online']);
        $this->assertStringContainsString('found online', $r['data']['say']);
        $sent = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $x) => str_contains($x->url(), 'generateContent'))->data();
        $this->assertArrayHasKey('google_search', (array) $sent['tools'][0]);
        $this->assertSame(1, DB::table('ai_usage_logs')->where('surface', 'luxe_search')->count());

        // A chat gets only so many a day.
        for ($i = 0; $i < 10; $i++) $last = $tools->execute('search_web', ['query' => 'how to wash linen ' . $i], $ctx);
        $this->assertFalse($last['success']);
        $this->assertSame(\App\Services\AI\Tools\SearchWebTool::PER_DAY, $this->askedOfGemini());
    }

    #[Test]
    public function she_knows_what_the_shop_is_for_but_is_given_no_figure_to_repeat(): void
    {
        DB::table('war_room_goals')->insert([
            'id' => (string) Str::ulid(), 'title' => 'Grow the affiliate programme', 'why' => 'Reach 10 affiliates with $5,000 in sales',
            'metric' => 'new_accounts', 'target' => 4321, 'starts_on' => now()->subDays(3)->toDateString(), 'due_on' => now()->addDays(30)->toDateString(),
            'status' => 'active', 'sort' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $block = ShopKnowledge::block();
        $this->assertStringContainsString('WHO WE ARE', $block);
        $this->assertStringContainsString('never to a person\'s phone number', $block);
        $this->assertStringContainsString('Grow the affiliate programme', $block);
        // Neither the target nor the owner's reasons travel into a customer conversation.
        $this->assertStringNotContainsString('4321', $block);
        $this->assertStringNotContainsString('5,000', $block);
        $this->assertStringContainsString('Never mention a goal, a target or a number', $block);

        $prompt = \App\Services\AI\AiConfig::LUXE_BASE_PROMPT;
        foreach (['NEVER make something up', 'You are NOT a general assistant', 'Small talk is welcome', 'Never claim to be human'] as $rule) {
            $this->assertStringContainsString($rule, $prompt, $rule);
        }
    }
}
