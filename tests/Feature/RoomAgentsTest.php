<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RoomActions;
use App\Services\TelegramChannels;
use App\Services\WarRoom\Tools;
use App\Services\WarRoom\WarRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The War Room's members as agents: they read freely with tools, and anything that would
 * change the shop waits for the owner's yes. Nothing changes before it; nothing changes twice.
 */
class RoomAgentsTest extends TestCase
{
    use RefreshDatabase;

    /** What the model says next: a string is its answer, ['call' => name, 'args' => […]] is a tool call. */
    private array $answers = [];
    private string $telegram = '';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'services.google_ai.key' => 'k', 'services.meta_social.token' => null, 'services.meta_social.page_id' => null]);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        WarRoom::setConfig(['enabled' => true]);
        WarRoom::seed();

        // ONE callback: Laravel calls every stub for each request.
        Http::fake(function (Sent $request) {
            if (str_contains($request->url(), 't.me/s/')) {
                return str_contains($request->url(), 'privatechan') ? Http::response('', 302, ['Location' => 'https://t.me/privatechan']) : Http::response($this->telegram);
            }
            $next = array_shift($this->answers) ?? 'Noted.';
            $parts = is_array($next) ? [['functionCall' => ['name' => $next['call'], 'args' => $next['args'] ?? new \stdClass(), 'id' => 'c_' . $next['call']]]] : [['text' => $next]];

            return Http::response(['candidates' => [['content' => ['parts' => $parts]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 100]]);
        });
    }

    private function owner(): static
    {
        return $this->actingAs(User::firstWhere('email', 'owner@shop.test') ?? User::factory()->create(['email' => 'owner@shop.test']), 'web');
    }

    private function id(string $key): string
    {
        return (string) DB::table('war_room_staff')->where('key', $key)->value('id');
    }

    private function ask(string $key, array $answers): array
    {
        $this->answers = $answers;

        // As the page does it: one step per request, until the member has spoken.
        $body = ['staff_id' => $this->id($key), 'staff' => $this->id($key)];
        $r = $this->owner()->postJson('/api/admin/war-room/answer', $body)->assertOk()->json();
        while (! empty($r['pending'])) {
            $this->assertNotEmpty($r['doing']);
            $r = $this->owner()->postJson('/api/admin/war-room/answer', $body + ['resume' => $r['pending']])->assertOk()->json();
        }

        return $r['message'];
    }

    private function picture(string $shape = '16:9'): string
    {
        DB::table('site_pictures')->insert(['id' => $id = 'pic_' . str_replace(':', '', $shape), 'url' => '/storage/ai/site/a.png', 'shape' => $shape, 'prompt' => 'A woman in a cream suit', 'cost' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    #[Test]
    public function a_member_reads_with_a_tool_before_answering_and_the_answer_says_which(): void
    {
        DB::table('faqs')->insert(['id' => 'faq_1', 'question' => 'How long is delivery?', 'answer' => 'About 7 days.', 'sort_order' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $msg = $this->ask('care', [['call' => 'look_up', 'args' => ['what' => 'faqs']], 'We have one FAQ, about delivery.']);

        $this->assertSame('We have one FAQ, about delivery.', $msg['body']);
        $this->assertSame(['Look up the shop\'s records'], $msg['tools']);
        $this->assertSame([], $msg['actions']);
        // A step is not opened by someone else's thread; asked for twice (a retry after the host cut it off) it
        // answers the same and runs nothing again.
        $before = count(Http::recorded());
        $this->answers = [['call' => 'look_up', 'args' => ['what' => 'faqs']]];
        $token = $this->owner()->postJson('/api/admin/war-room/answer', ['staff_id' => $this->id('care'), 'staff' => $this->id('care')])->json('pending');
        $this->owner()->postJson('/api/admin/war-room/answer', ['staff_id' => $this->id('cmo'), 'staff' => $this->id('cmo'), 'resume' => $token])->assertStatus(422);
        $first = $this->owner()->postJson('/api/admin/war-room/answer', ['staff_id' => $this->id('care'), 'staff' => $this->id('care'), 'resume' => $token])->assertOk()->json();
        $this->assertSame($first, $this->owner()->postJson('/api/admin/war-room/answer', ['staff_id' => $this->id('care'), 'staff' => $this->id('care'), 'resume' => $token])->assertOk()->json());
        $this->assertSame($before + 1, count(Http::recorded()), 'the model was asked once; the tools ran in their own step, once');
        // The second call carried the tool's answer back to the model.
        $calls = collect(Http::recorded())->map(fn ($p) => $p[0])->values();
        $this->assertStringContainsString('How long is delivery?', json_encode($calls[1]->data()));
        // Every call is on the member's ledger, and the message carries the cost of its own.
        $this->assertSame($calls->count(), DB::table('ai_usage_logs')->where('surface', 'war_room')->count());
        $this->assertGreaterThan(0, $msg['cost']);
    }

    #[Test]
    public function a_change_waits_for_the_owner_and_happens_once_on_approval(): void
    {
        $pic = $this->picture();
        $msg = $this->ask('cmo', [
            ['call' => 'set_hero_slide', 'args' => ['heading' => 'The December series', 'button_label' => 'See the series', 'button_link' => '/shop/series', 'picture_id' => $pic, 'reason' => 'Six series close this week.']],
            'I have asked for a new banner — it is waiting for your approval.',
        ]);

        // Asked for, not done.
        $this->assertCount(1, $msg['actions']);
        $this->assertSame('pending', $msg['actions'][0]['status']);
        $this->assertStringContainsString('The December series', $msg['actions'][0]['title']);
        $this->assertSame('Six series close this week.', $msg['actions'][0]['reason']);
        $this->assertSame(0, DB::table('announcements')->count());
        $this->assertSame(1, DB::table('notifications')->where('kind', 'war_room_action')->count());
        $this->owner()->getJson('/api/admin/war-room')->assertJsonPath('pending_actions', 1);

        // The owner approves: the slide is there, first, with the library's picture.
        $id = $msg['actions'][0]['id'];
        $this->owner()->postJson("/api/admin/war-room/actions/{$id}/approve")->assertOk()->assertJsonPath('ok', true)->assertJsonPath('action.status', 'done')->assertJsonPath('action.decided_by', 'owner@shop.test');
        $slide = DB::table('announcements')->first();
        $this->assertSame(['hero', 'The December series', '/shop/series', '/storage/ai/site/a.png', 1], [$slide->position, $slide->heading, $slide->cta_href, $slide->media_url, (int) $slide->is_active]);

        // A second press changes nothing.
        $this->owner()->postJson("/api/admin/war-room/actions/{$id}/approve")->assertOk()->assertJsonPath('ok', false);
        $this->assertSame(1, DB::table('announcements')->count());
    }

    #[Test]
    public function a_turned_down_change_never_happens_and_its_reason_is_remembered(): void
    {
        DB::table('products')->insert(['id' => 'p1', 'title' => 'Linen Suit', 'handle' => 'linen-suit', 'status' => 'published', 'sourcing' => 'local', 'created_at' => now(), 'updated_at' => now()]);
        $msg = $this->ask('merch', [['call' => 'update_product', 'args' => ['handle' => 'linen-suit', 'title' => 'The Summer Linen Suit', 'reason' => 'Clearer name.']], 'Waiting for you.']);
        $id = $msg['actions'][0]['id'];
        $this->assertStringContainsString('now: Linen Suit', $msg['actions'][0]['summary']);

        $this->owner()->postJson("/api/admin/war-room/actions/{$id}/decline", ['note' => 'Keep names short.'])->assertOk()->assertJsonPath('action.status', 'declined');
        $this->assertSame('Linen Suit', DB::table('products')->where('id', 'p1')->value('title'));
        // Approving after a no does nothing either.
        $this->owner()->postJson("/api/admin/war-room/actions/{$id}/approve")->assertJsonPath('ok', false);
        $this->assertSame('Linen Suit', DB::table('products')->where('id', 'p1')->value('title'));

        // The member is told why, next time.
        $merch = WarRoom::member($this->id('merch'));
        $this->assertStringContainsString('Keep names short.', json_encode(Tools::notes($merch)['lessons']));
        $this->ask('merch', ['Understood.']);
        $this->assertStringContainsString('Keep names short.', json_encode(collect(Http::recorded())->last()[0]->data()));
    }

    #[Test]
    public function what_the_owner_reads_is_written_from_the_records_and_the_house_rules_hold(): void
    {
        $pic = $this->picture();
        $tall = $this->picture('3:4');
        // Words the shop never says are refused before the owner is ever asked.
        $this->assertFalse(RoomActions::check('set_hero_slide', ['heading' => 'Free shipping all week', 'picture_id' => $pic])['ok']);
        $this->assertFalse(RoomActions::check('save_faq', ['question' => 'What if a series does not fill?', 'answer' => 'You get your money back.'])['ok']);
        // The wrong shape, an outside link, a page that isn't built, a child in a picture.
        $this->assertFalse(RoomActions::check('set_hero_slide', ['heading' => 'New in', 'picture_id' => $tall])['ok']);
        $this->assertFalse(RoomActions::check('set_hero_slide', ['heading' => 'New in', 'picture_id' => $pic, 'button_label' => 'Go', 'button_link' => 'https://evil.test'])['ok']);
        $this->assertFalse(RoomActions::check('set_menu_link', ['key' => 'about', 'show' => true])['ok']);
        $this->assertFalse(RoomActions::check('set_hero_slide', ['heading' => 'New in', 'picture_brief' => 'A little girl in a party dress'])['ok']);
        // An affiliate's own piece is not the room's to change; a price is never changed here.
        DB::table('products')->insert(['id' => 'p2', 'title' => 'Theirs', 'handle' => 'theirs', 'status' => 'published', 'sourcing' => 'local', 'owner_affiliate_id' => 'aff_1', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse(RoomActions::check('update_product', ['handle' => 'theirs', 'title' => 'Ours now'])['ok']);

        // The list of things that can be done from the room is pinned: adding one is a decision.
        $this->assertSame(['set_hero_slide', 'update_product', 'save_faq', 'submit_whatsapp_template', 'set_menu_link', 'check_pending_payments', 'draft_series_from_telegram', 'watch_telegram_channel', 'request_tool'], RoomActions::ACTIONS);
        $this->assertFalse(RoomActions::check('refund_order', [])['ok']);
        // Every action tool a member can call is one RoomActions knows, and nothing else reaches it.
        $actions = array_keys(array_filter(Tools::TOOLS, fn ($t) => $t['kind'] === 'action'));
        $this->assertSame([], array_diff($actions, RoomActions::ACTIONS));
        // Nothing in the room moves money, messages a customer or posts.
        $this->assertDoesNotMatchRegularExpression('/OrderRefunds::|StoreCredit::|Bees::|GiftVouchers::|Publisher::|Mail::|WhatsApp::(tell|send|text|reply)|Messenger::|PaymentOutcomes::/', file_get_contents(app_path('Services/RoomActions.php')));
    }

    #[Test]
    public function a_member_is_never_shown_who_a_customer_is(): void
    {
        DB::table('orders')->insert(['id' => 'o1', 'order_number' => 'BL-1001', 'email' => 'rudo@example.com', 'total' => 9450, 'subtotal' => 9450, 'status' => 'paid', 'payment_status' => 'paid',
            'shipping_address' => json_encode(['first_name' => 'Rudo', 'phone' => '0771234567', 'address_1' => '4 Jacaranda Ave']), 'metadata' => json_encode(['contact' => ['name' => 'Rudo Moyo', 'phone' => '0771234567']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_line_items')->insert(['id' => 'l1', 'order_id' => 'o1', 'variant_id' => 'v1', 'product_id' => 'p1', 'title' => 'Silk Gown', 'variant_title' => 'M', 'quantity' => 1, 'unit_price' => 9450]);
        DB::table('payment_sessions')->insert(['id' => 's1', 'reference' => 'PAY-1', 'provider' => 'paynow', 'kind' => 'order', 'status' => 'pending', 'amount' => 9450, 'currency_code' => 'USD', 'cart_snapshot' => '{"email":"rudo@example.com"}', 'email' => 'rudo@example.com', 'created_at' => now(), 'updated_at' => now()]);
        $m = WarRoom::member($this->id('orders'));

        $seen = json_encode([Tools::run($m, 'look_up', ['what' => 'orders']), Tools::run($m, 'look_up', ['what' => 'payments']), Tools::run($m, 'look_up', ['what' => 'orders', 'search' => 'rudo'])]);
        $this->assertStringContainsString('BL-1001', $seen);
        $this->assertStringContainsString('Silk Gown', $seen);
        $this->assertStringContainsString('PAY-1', $seen);
        foreach (['rudo@example.com', 'Rudo', '0771234567', 'Jacaranda'] as $private) $this->assertStringNotContainsString($private, $seen);
    }

    #[Test]
    public function everyone_can_search_and_take_notes_and_a_tool_they_lack_is_theirs_once_the_owner_says_so(): void
    {
        $staff = collect($this->owner()->getJson('/api/admin/war-room')->json('staff'));
        foreach ($staff as $m) {
            $names = array_column($m['tools'], 'name');
            foreach (['web_search', 'look_up', 'read_desk', 'save_lesson', 'request_tool'] as $basic) $this->assertContains($basic, $names, "{$m['name']} has no {$basic}");
            foreach ($m['tools'] as $t) $this->assertNotSame('', $t['does']);
        }
        $finance = $staff->firstWhere('key', 'finance');
        $this->assertNotContains('set_hero_slide', array_column($finance['tools'], 'name'));

        // Calling a tool they do not hold does nothing and tells them how to ask.
        $m = WarRoom::member($finance['id']);
        $this->assertArrayHasKey('error', Tools::run($m, 'set_hero_slide', ['heading' => 'x']));
        $this->assertSame(0, DB::table('war_room_actions')->count());

        // They ask; the owner approves; it is theirs.
        $msg = $this->ask('finance', [['call' => 'request_tool', 'args' => ['name' => 'set_hero_slide', 'why' => 'To announce the payment plan.']], 'I have asked you for it.']);
        $this->owner()->postJson('/api/admin/war-room/actions/' . $msg['actions'][0]['id'] . '/approve')->assertJsonPath('ok', true);
        $tools = collect($this->owner()->getJson('/api/admin/war-room')->json('staff'))->firstWhere('key', 'finance')['tools'];
        $this->assertTrue(collect($tools)->firstWhere('name', 'set_hero_slide')['granted']);

        // A tool that does not exist is only noted as wanted.
        $msg = $this->ask('finance', [['call' => 'request_tool', 'args' => ['name' => 'read bank statement', 'why' => 'To reconcile settlements.']], 'Asked.']);
        $this->assertStringContainsString('NOT been built', $msg['actions'][0]['summary']);

        // A lesson saved is read back before the next answer.
        $this->ask('finance', [['call' => 'save_lesson', 'args' => ['lesson' => 'The owner wants margins quoted per piece, not per run.']], 'Noted.']);
        $this->ask('finance', ['Yes.']);
        $this->assertStringContainsString('margins quoted per piece', json_encode(collect(Http::recorded())->last()[0]->data()));
    }

    #[Test]
    public function a_public_telegram_channel_is_read_and_its_new_posts_are_put_to_the_owner(): void
    {
        $post = fn (int $id, string $text, int $photos) => '<div class="tgme_widget_message_wrap js-widget_message_wrap"><div class="tgme_widget_message" data-post="mariocasas/' . $id . '">'
            . implode('', array_map(fn ($n) => '<a class="tgme_widget_message_photo_wrap" style="width:400px;background-image:url(\'https://cdn4.cdn-telegram.org/file/p' . $id . '-' . $n . '.jpg\')"></a>', $photos ? range(1, $photos) : []))
            . '<div class="tgme_widget_message_text js-message_text" dir="auto">' . $text . '</div><time datetime="2026-12-12T08:00:00+00:00" class="time">08:00</time></div></div>';
        $this->telegram = '<meta property="og:title" content="Mario Casas Menswear">' . $post(10, 'Seri $60<br>46 48 50 52', 2) . $post(11, 'Tomorrow we are closed', 0);

        $r = TelegramChannels::posts('https://t.me/mariocasas');
        $this->assertTrue($r['ok']);
        $this->assertSame('Mario Casas Menswear', $r['title']);
        $this->assertSame(['mariocasas/11', 'mariocasas/10'], array_column($r['posts'], 'ref'));
        $this->assertSame("Seri $60\n46 48 50 52", $r['posts'][1]['text']);
        $this->assertCount(2, $r['posts'][1]['photos']);
        // A private channel says so; a photo from anywhere but Telegram is not a photo.
        $this->assertStringContainsString('private', TelegramChannels::posts('privatechan')['error']);
        $this->telegram = str_replace('cdn4.cdn-telegram.org', 'evil.test', $this->telegram);
        $this->assertSame([], TelegramChannels::posts('mariocasas')['posts'][1]['photos']);
        $this->telegram = str_replace('evil.test', 'cdn4.cdn-telegram.org', $this->telegram);

        // Watching starts from NOW: what is already there is not raised.
        $this->assertNull(TelegramChannels::watch('@mariocasas'));
        $this->assertSame(0, Tools::watchTelegram());
        // A new post with photos is put to the owner once; one without photos never.
        $this->telegram .= $post(12, 'Seri $45<br>S M L XL', 3) . $post(13, 'Thank you all', 0);
        $this->assertSame(1, Tools::watchTelegram());
        $this->assertSame(0, Tools::watchTelegram());
        $action = DB::table('war_room_actions')->first();
        $this->assertSame(['draft_series_from_telegram', 'pending'], [$action->tool, $action->status]);
        $this->assertStringContainsString('Seri $45', $action->summary);
        $this->assertStringContainsString('Nothing goes on sale', $action->summary);
        $this->assertSame(0, DB::table('products')->count());
    }
}
