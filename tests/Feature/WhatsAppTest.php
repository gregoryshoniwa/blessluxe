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
