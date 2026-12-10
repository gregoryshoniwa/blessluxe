<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\WhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * WhatsApp: only Meta's signed webhooks are believed, a redelivered message is
 * answered once, a first word needs permission and a template while a reply
 * inside 24 hours is plain text, STOP is final, and an order opens on WhatsApp
 * only for the number it was placed with.
 */
class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp' => array_merge((array) config('services.whatsapp'), [
            'token' => 'tok_test', 'phone_number_id' => '111', 'app_secret' => 'shh', 'verify_token' => 'verify-me', 'luxe' => true,
        ]), 'app.url' => 'https://shop.test']);
    }

    /** Meta on one side, Gemini on the other. */
    private function fakeBoth(string $luxeSays = 'We have lovely dresses.'): void
    {
        Http::fake([
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]),
            '*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $luxeSays]]]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5]]),
        ]);
    }

    private function inbound(string $text, string $id = 'wamid.in.1', string $from = '263771234567'): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '111'],
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Rudo']]],
            'messages' => [['from' => $from, 'id' => $id, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]];
    }

    private function deliver(array $payload, ?string $secret = 'shh')
    {
        $body = json_encode($payload);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $body, $secret);

        return $this->call('POST', '/api/store/whatsapp/webhook', [], [], [], $headers, $body);
    }

    /** Everything we said to Meta as message sends (not the read receipt). */
    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Sent $r) => str_contains($r->url(), 'graph.facebook.com') && isset($r->data()['to']))
            ->map(fn (Sent $r) => $r->data())->values()->all();
    }

    private function order(array $contact, ?string $customerId = null): Order
    {
        DB::table('orders')->insert(['id' => 'ord_1', 'order_number' => 'BL-1001', 'customer_id' => $customerId, 'email' => 'r@guest.test',
            'payment_status' => 'paid', 'status' => 'completed', 'subtotal' => 9000, 'total' => 9000, 'currency_code' => 'usd',
            'metadata' => json_encode(['contact' => $contact]), 'created_at' => now(), 'updated_at' => now()]);

        return Order::find('ord_1');
    }

    #[Test]
    public function phone_numbers_are_read_the_way_people_type_them(): void
    {
        $this->assertSame('263771234567', WhatsApp::phone('077 123 4567'));
        $this->assertSame('263771234567', WhatsApp::phone('+263 77 123-4567'));
        $this->assertSame('263771234567', WhatsApp::phone('00263771234567'));
        $this->assertSame('263771234567', WhatsApp::phone('771234567'));
        $this->assertSame('27821234567', WhatsApp::phone('+27 82 123 4567'));
        $this->assertNull(WhatsApp::phone('12345'));
        $this->assertNull(WhatsApp::phone('call me'));
    }

    #[Test]
    public function meta_can_confirm_the_webhook_only_with_our_verify_token(): void
    {
        $this->get('/api/store/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=4242')
            ->assertOk()->assertSee('4242');
        $this->get('/api/store/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=guess&hub.challenge=4242')->assertStatus(403);
    }

    #[Test]
    public function an_unsigned_or_wrongly_signed_webhook_is_refused_and_nothing_is_stored(): void
    {
        $this->fakeBoth();
        $this->deliver($this->inbound('hello'), null)->assertStatus(403);
        $this->deliver($this->inbound('hello'), 'not-the-secret')->assertStatus(403);
        $this->assertSame(0, DB::table('whatsapp_messages')->count());
        $this->assertSame([], $this->sent());
    }

    #[Test]
    public function luxe_answers_a_message_once_however_often_meta_delivers_it(): void
    {
        $this->fakeBoth('Yes — see **Silk Gown** at /shop/silk-gown');

        $this->deliver($this->inbound('do you have dresses?'))->assertOk();
        $this->deliver($this->inbound('do you have dresses?'))->assertOk();     // Meta's retry

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('263771234567', $sent[0]['to']);
        // Written for WhatsApp: one-asterisk bold, and a link that works outside the site.
        $this->assertSame('Yes — see *Silk Gown* at https://shop.test/shop/silk-gown', $sent[0]['text']['body']);
        $this->assertSame(1, DB::table('whatsapp_messages')->where('direction', 'in')->count());
        $this->assertSame('Rudo', DB::table('whatsapp_contacts')->where('phone', '263771234567')->value('name'));
    }

    #[Test]
    public function a_link_to_a_page_the_shop_does_not_have_is_put_right_before_it_is_sent(): void
    {
        // The owner's screenshot: a would-be seller was sent to /shops/affiliate/apply — "page not found".
        $this->assertSame('Apply here: https://shop.test/affiliate/apply', WhatsApp::reply('Apply here: https://shop.test/shops/affiliate/apply'));
        $this->assertSame('Apply at https://shop.test/affiliate/apply.', WhatsApp::reply('Apply at /affiliate/apply.'));
        $this->assertSame('See https://shop.test for more.', WhatsApp::reply('See https://shop.test/our-story for more.'));
        // Real addresses are left exactly as they are.
        foreach (['https://shop.test/shop/series/ABC123', 'https://shop.test/shop/linen-dress?size=M', 'https://shop.test/account/signup', 'https://shop.test/@rudo', 'https://other.test/shops/x'] as $ok) {
            $this->assertSame($ok, WhatsApp::reply($ok));
        }
    }

    #[Test]
    public function someone_who_tapped_an_advert_is_answered_about_the_advert(): void
    {
        $this->fakeBoth('You can sell your own stock in your BLESSLUXE shop.');
        $payload = $this->inbound('Hello! Can I get more info on this?');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['referral'] = [
            'source_type' => 'ad', 'source_url' => 'https://instagram.com/p/x', 'headline' => 'Bless-Luxe', 'body' => 'Got your own stock? Sell it in your BLESSLUXE shop.',
        ];
        $this->deliver($payload)->assertOk();

        // The team sees where they came from, and so does LUXE — now and later in the chat.
        $this->assertStringContainsString('Got your own stock?', (string) DB::table('whatsapp_messages')->where('direction', 'in')->value('body'));
        $asked = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (Sent $r) => str_contains($r->url(), 'generativelanguage'));
        $asked = json_encode($asked?->data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Got your own stock? Sell it in your BLESSLUXE shop.', $asked);
        $this->assertStringContainsString('POTENTIAL CUSTOMER OR SELLER', $asked);
        $this->assertStringContainsString('https://shop.test/account/signup', $asked);
        $this->assertCount(1, $this->sent());
    }

    #[Test]
    public function luxe_is_offered_no_bag_or_wishlist_tools_on_whatsapp(): void
    {
        $this->fakeBoth();
        $this->deliver($this->inbound('add the gown to my bag'))->assertOk();

        $toGemini = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (Sent $r) => str_contains($r->url(), 'generativelanguage'));
        $this->assertNotNull($toGemini);
        $names = collect($toGemini->data()['tools'][0]['functionDeclarations'] ?? $toGemini->data()['tools'][0]['function_declarations'] ?? [])->pluck('name')->all();
        $this->assertNotEmpty($names);
        $this->assertEqualsCanonicalizing(WhatsApp::LUXE_TOOLS, $names);
        $this->assertNotContains('manage_cart', $names);
        $this->assertStringContainsString('YOU ARE ON WHATSAPP', json_encode($toGemini->data()));
    }

    #[Test]
    public function a_message_for_another_number_on_the_same_meta_app_is_ignored(): void
    {
        $this->fakeBoth();
        $payload = $this->inbound('hello');
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '999';
        $this->deliver($payload)->assertOk();
        $this->assertSame(0, DB::table('whatsapp_messages')->count());
    }

    #[Test]
    public function a_paid_order_is_told_by_template_only_to_someone_who_ticked_the_box(): void
    {
        $this->fakeBoth();

        WhatsApp::orderPaid($this->order(['name' => 'Rudo Moyo', 'phone' => '0771234567']));
        $this->assertSame([], $this->sent());                                   // no permission, no message

        DB::table('orders')->where('id', 'ord_1')->update(['metadata' => json_encode(['contact' => ['name' => 'Rudo Moyo', 'phone' => '0771234567', 'whatsapp' => true]])]);
        WhatsApp::orderPaid(Order::find('ord_1'));
        WhatsApp::orderPaid(Order::find('ord_1'));                              // a repeated gateway callback

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('template', $sent[0]['type']);
        $this->assertSame('order_confirmed', $sent[0]['template']['name']);
        $this->assertSame(['Rudo', 'BL-1001', '$90.00', 'https://shop.test/track'], array_column($sent[0]['template']['components'][0]['parameters'], 'text'));
        $this->assertNotNull(DB::table('whatsapp_contacts')->where('phone', '263771234567')->value('opted_in_at'));
    }

    #[Test]
    public function inside_the_24_hours_after_they_wrote_the_same_news_is_plain_text(): void
    {
        $this->fakeBoth();
        $this->deliver($this->inbound('hi'))->assertOk();                       // opens the window; LUXE replies

        WhatsApp::orderPaid($this->order(['name' => 'Rudo Moyo', 'phone' => '0771234567']));

        $last = collect($this->sent())->last();
        $this->assertSame('text', $last['type']);
        $this->assertStringContainsString('BL-1001', $last['text']['body']);

        // A day later the window has shut and they never opted in: nothing goes.
        DB::table('whatsapp_contacts')->update(['last_inbound_at' => now()->subHours(25)]);
        $before = count($this->sent());
        WhatsApp::seriesFilled('Gown run', 'GOWN1', DB::table('orders')->first());
        $this->assertCount($before, $this->sent());
    }

    #[Test]
    public function stop_ends_everything_and_start_brings_it_back(): void
    {
        $this->fakeBoth();
        WhatsApp::optIn('0771234567');

        $this->deliver($this->inbound('STOP', 'wamid.in.stop'))->assertOk();
        $this->assertNotNull(DB::table('whatsapp_contacts')->value('opted_out_at'));
        $this->assertStringContainsString("won't get updates", collect($this->sent())->last()['text']['body']);

        // Opted out beats an open window AND the old opt-in.
        $before = count($this->sent());
        WhatsApp::orderPaid($this->order(['name' => 'Rudo', 'phone' => '0771234567']));
        $this->assertCount($before, $this->sent());

        $this->deliver($this->inbound('start', 'wamid.in.start'))->assertOk();
        $c = DB::table('whatsapp_contacts')->first();
        $this->assertNull($c->opted_out_at);
        $this->assertNotNull($c->opted_in_at);
    }

    #[Test]
    public function an_order_opens_on_whatsapp_only_for_the_number_it_was_placed_with(): void
    {
        $this->order(['name' => 'Rudo', 'phone' => '+263 77 123 4567']);
        $tool = new \App\Services\AI\Tools\CheckOrderStatusTool();

        $theirs = $tool->execute(['order_number' => 'BL-1001'], new \App\Services\AI\AgentContext('wa_263771234567', extra: ['whatsapp_phone' => '263771234567']));
        $this->assertTrue($theirs['success']);
        $this->assertSame('BL-1001', $theirs['data']['order_number']);

        $someoneElse = $tool->execute(['order_number' => 'BL-1001'], new \App\Services\AI\AgentContext('wa_263779999999', extra: ['whatsapp_phone' => '263779999999']));
        $this->assertFalse($someoneElse['success']);

        // And the website's rule is unchanged: a guest there is still asked to sign in.
        $this->assertFalse($tool->execute(['order_number' => 'BL-1001'], new \App\Services\AI\AgentContext('sess_x'))['success']);
    }

    #[Test]
    public function ticks_move_forward_only_and_a_failure_keeps_metas_reason(): void
    {
        $this->fakeBoth();
        $this->deliver($this->inbound('hi'))->assertOk();
        $out = DB::table('whatsapp_messages')->where('direction', 'out')->first();
        $status = fn (string $s, array $extra = []) => ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '111'], 'statuses' => [['id' => $out->wa_message_id, 'status' => $s] + $extra]]]]]]];

        $this->deliver($status('read'))->assertOk();
        $this->deliver($status('delivered'))->assertOk();                       // arrives late
        $this->assertSame('read', DB::table('whatsapp_messages')->where('id', $out->id)->value('status'));

        $this->deliver($status('failed', ['errors' => [['title' => 'Re-engagement message']]]))->assertOk();
        $this->assertSame('Re-engagement message', DB::table('whatsapp_messages')->where('id', $out->id)->value('error'));
    }

    // ─── The staff inbox ───────────────────────────────────────────

    private function staff(): static
    {
        return $this->actingAs(\App\Models\User::factory()->create(), 'web');
    }

    #[Test]
    public function the_inbox_lists_chats_with_their_last_line_and_unread_count_and_opening_one_reads_it(): void
    {
        $this->fakeBoth('Hello from LUXE');
        $this->deliver($this->inbound('do you have dresses?'))->assertOk();
        DB::table('whatsapp_contacts')->update(['luxe_paused_until' => now()->addHour()]);      // a person has it: LUXE is quiet
        $this->deliver($this->inbound('hello? anyone', 'wamid.in.2'))->assertOk();

        $this->getJson('/api/admin/whatsapp/chats')->assertStatus(401);

        $list = $this->staff()->getJson('/api/admin/whatsapp/chats')->assertOk()->json();
        $this->assertCount(1, $list['chats']);
        $this->assertSame('Rudo', $list['chats'][0]['name']);
        $this->assertSame('hello? anyone', $list['chats'][0]['last_message']);
        $this->assertSame(2, $list['chats'][0]['unread']);
        $this->assertTrue($list['chats'][0]['window_open']);
        $this->assertFalse($list['chats'][0]['luxe']);
        $this->assertSame(1, $list['unread_total']);
        $this->assertSame(1, $this->getJson('/api/admin/affiliate-inbox/unread')->json('whatsapp_unread'));

        // LUXE answered the first and stayed out of the second.
        $thread = $this->getJson('/api/admin/whatsapp/chats/263771234567')->assertOk()->json();
        $this->assertSame(['them', 'shop', 'them'], array_column($thread['messages'], 'by'));
        $this->assertSame(0, $thread['contact']['unread']);
        $this->assertSame(0, $this->getJson('/api/admin/whatsapp/chats?filter=unread')->json('pagination.total'));

        // The poll only brings what is new.
        $lastId = end($thread['messages'])['id'];
        $this->assertSame([], $this->getJson("/api/admin/whatsapp/chats/263771234567?after=$lastId")->json('messages'));
    }

    #[Test]
    public function a_staff_reply_goes_as_text_inside_the_window_and_luxe_steps_back(): void
    {
        $this->fakeBoth();
        $this->deliver($this->inbound('hi'))->assertOk();

        $r = $this->staff()->postJson('/api/admin/whatsapp/chats/263771234567/messages', ['type' => 'text', 'body' => 'Hello Rudo, Tari here.'])->assertOk()->json();
        $this->assertSame('staff', $r['message']['by']);
        $this->assertFalse($r['contact']['luxe']);
        $this->assertSame('Hello Rudo, Tari here.', collect($this->sent())->last()['text']['body']);
        $this->assertSame('You: Hello Rudo, Tari here.', DB::table('whatsapp_contacts')->value('last_message'));

        // The shopper writes again: a person has the chat, so LUXE says nothing.
        $before = count($this->sent());
        $this->deliver($this->inbound('thanks', 'wamid.in.3'))->assertOk();
        $this->assertCount($before, $this->sent());

        // Handed back, she answers again.
        $this->putJson('/api/admin/whatsapp/chats/263771234567', ['luxe' => true])->assertOk()->assertJsonPath('contact.luxe', true);
        $this->deliver($this->inbound('and shoes?', 'wamid.in.4'))->assertOk();
        $this->assertCount($before + 1, $this->sent());

        // Buttons: at most three, each a tap that comes back as a message.
        $this->postJson('/api/admin/whatsapp/chats/263771234567/messages', ['type' => 'buttons', 'body' => 'Which size?', 'buttons' => ['Small', 'Medium']])->assertOk();
        $last = collect($this->sent())->last();
        $this->assertSame('interactive', $last['type']);
        $this->assertSame(['Small', 'Medium'], array_column(array_column($last['interactive']['action']['buttons'], 'reply'), 'title'));
    }

    #[Test]
    public function outside_the_window_only_an_approved_template_goes_and_never_after_stop(): void
    {
        config(['services.whatsapp.account_id' => '222']);
        Http::fake([
            'graph.facebook.com/*/222/message_templates*' => Http::response(['data' => [
                ['name' => 'back_in_stock', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, {{2}} is back.']]],
                ['name' => 'waiting', 'language' => 'en', 'status' => 'PENDING', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hello']]],
                ['name' => 'with_picture', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Look']]],
            ]]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]),
        ]);
        $this->staff();

        $list = $this->getJson('/api/admin/whatsapp/templates')->assertOk()->json('templates');
        $this->assertSame([true, false, false], array_column($list, 'sendable'));
        $this->assertSame(2, $list[0]['variables']);

        // A number we have never spoken to: text is refused, and says why.
        $this->postJson('/api/admin/whatsapp/chats/0771234567/messages', ['type' => 'text', 'body' => 'hi'])->assertStatus(422)->assertJsonPath('needs', 'template');
        $this->postJson('/api/admin/whatsapp/chats/0771234567/messages', ['type' => 'template', 'template' => 'waiting', 'language' => 'en'])->assertStatus(422);
        $this->postJson('/api/admin/whatsapp/chats/0771234567/messages', ['type' => 'template', 'template' => 'back_in_stock', 'language' => 'en', 'params' => ['Rudo']])->assertStatus(422);   // a blank left empty
        $this->assertSame([], $this->sent());

        $r = $this->postJson('/api/admin/whatsapp/chats/0771234567/messages', ['type' => 'template', 'template' => 'back_in_stock', 'language' => 'en', 'params' => ['Rudo', 'the Silk Gown']])->assertOk()->json();
        $this->assertSame('Hi Rudo, the Silk Gown is back.', $r['message']['body']);          // the inbox shows what was actually said
        $sent = $this->sent();
        $this->assertSame('263771234567', $sent[0]['to']);
        $this->assertSame(['Rudo', 'the Silk Gown'], array_column($sent[0]['template']['components'][0]['parameters'], 'text'));

        WhatsApp::optOut('263771234567');
        $this->postJson('/api/admin/whatsapp/chats/263771234567/messages', ['type' => 'template', 'template' => 'back_in_stock', 'language' => 'en', 'params' => ['Rudo', 'x']])->assertStatus(422);
        $this->assertCount(1, $this->sent());
    }

    #[Test]
    public function a_new_template_is_checked_before_it_is_sent_to_meta_for_review(): void
    {
        config(['services.whatsapp.account_id' => '222']);
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => '9', 'status' => 'PENDING'])]);
        $this->staff();
        $ok = ['name' => 'back_in_stock', 'category' => 'MARKETING', 'language' => 'en', 'body' => 'Hi {{1}}, {{2}} is back.', 'examples' => ['Rudo', 'the Silk Gown']];

        $this->postJson('/api/admin/whatsapp/templates', ['name' => 'Back In Stock'] + $ok)->assertStatus(422);                       // Meta's naming rule
        $this->postJson('/api/admin/whatsapp/templates', ['body' => 'Hi {{1}}, {{3}} is back.'] + $ok)->assertStatus(422);              // a gap in the blanks
        $this->postJson('/api/admin/whatsapp/templates', ['examples' => ['Rudo']] + $ok)->assertStatus(422);                           // an example missing
        Http::assertNothingSent();

        $this->postJson('/api/admin/whatsapp/templates', $ok)->assertOk()->assertJson(['status' => 'PENDING']);
        $posted = collect(Http::recorded())->first()[0];
        $this->assertStringContainsString('/222/message_templates', $posted->url());
        $this->assertSame([['Rudo', 'the Silk Gown']], $posted->data()['components'][0]['example']['body_text']);

        // The two the shop sends itself are not deleted from a button.
        $this->deleteJson('/api/admin/whatsapp/templates/order_confirmed')->assertStatus(422);
    }

    #[Test]
    public function asking_luxe_for_a_person_flags_the_chat_rings_the_bell_once_and_quiets_her(): void
    {
        $this->fakeBoth();
        \App\Models\User::factory()->create();
        $this->deliver($this->inbound('hi'))->assertOk();
        $tool = new \App\Services\AI\Tools\AskForPersonTool();
        $ctx = new \App\Services\AI\AgentContext('wa_263771234567', extra: ['whatsapp_phone' => '263771234567']);

        $this->assertTrue($tool->execute(['reason' => 'Paid twice'], $ctx)['success']);
        $tool->execute(['reason' => 'Paid twice'], $ctx);
        $this->assertSame(1, DB::table('notifications')->where('kind', 'whatsapp_human')->count());
        $this->assertNotNull(DB::table('whatsapp_contacts')->value('needs_human_at'));

        $before = count($this->sent());
        $this->deliver($this->inbound('hello??', 'wamid.in.9'))->assertOk();
        $this->assertCount($before, $this->sent());

        // And it is never offered to the website's LUXE or the voice session.
        $names = array_column((new \App\Services\AI\Tools\ToolRegistry())->definitions(), 'name');
        $this->assertNotContains('ask_for_person', $names);
        $this->assertCount(12, $names);
    }

    #[Test]
    public function a_photo_they_send_is_copied_into_our_storage_and_shown_in_the_thread(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        config(['media.disk' => null]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        Http::fake([
            'lookaside.test/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'graph.facebook.com/*/MEDIA1' => Http::response(['url' => 'https://lookaside.test/file', 'mime_type' => 'image/png', 'file_size' => strlen($png)]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]),
        ]);
        $payload = $this->inbound('x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = ['from' => '263771234567', 'id' => 'wamid.in.pic', 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/png']];

        $this->deliver($payload)->assertOk();

        $row = DB::table('whatsapp_messages')->where('wa_message_id', 'wamid.in.pic')->first();
        $this->assertSame('image', $row->kind);
        $this->assertNotEmpty($row->media_url);
        $this->assertTrue(\App\Services\Media::exists($row->media_url));
        $this->assertSame([], $this->sent());                                    // a photo alone is for the team, not for LUXE to refuse
        $this->assertSame('📷 Photo', DB::table('whatsapp_contacts')->value('last_message'));
    }

    #[Test]
    public function with_no_credentials_whatsapp_is_simply_off(): void
    {
        config(['services.whatsapp.token' => null]);
        Http::fake();
        $this->getJson('/api/store/whatsapp')->assertOk()->assertJson(['updates' => false]);
        WhatsApp::orderPaid($this->order(['name' => 'Rudo', 'phone' => '0771234567', 'whatsapp' => true]));
        Http::assertNothingSent();
    }
}
