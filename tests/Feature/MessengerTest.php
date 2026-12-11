<?php

namespace Tests\Feature;

use App\Services\Messenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * LUXE on Facebook Messenger: only Meta's signed webhooks are believed, a redelivered
 * message is answered once, a person answering from Business Suite quiets her, and her
 * own messages coming back as echoes do not.
 */
class MessengerTest extends TestCase
{
    use RefreshDatabase;

    private string $luxeSays = 'We have lovely dresses.';
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta_social.token' => 'sys-token', 'services.meta_social.page_id' => 'PAGE', 'services.messenger' => ['app_secret' => 'shh', 'verify_token' => 'verify-me', 'luxe' => true],
            'services.google_ai.key' => 'k', 'app.url' => 'https://shop.test']);
        // ONE fake: Meta on one side, Gemini on the other.
        Http::fake(function (Sent $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if (! str_contains($r->url(), 'graph.facebook.com')) {
                $this->prompts[] = json_encode($r->data());

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => $this->luxeSays]]]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5]]);
            }

            return match (true) {
                $r->method() === 'GET' && str_ends_with($path, '/PAGE') => Http::response(['access_token' => 'page-token']),
                str_ends_with($path, '/PAGE/messages') => Http::response(['recipient_id' => 'U1', 'message_id' => 'm_out_' . uniqid()]),
                str_ends_with($path, '/U1') => Http::response(['first_name' => 'Rudo', 'last_name' => 'Moyo']),
                default => Http::response([], 404),
            };
        });
    }

    private function inbound(string $text, string $mid = 'm_in_1', string $from = 'U1'): array
    {
        return ['object' => 'page', 'entry' => [['id' => 'PAGE', 'messaging' => [['sender' => ['id' => $from], 'recipient' => ['id' => 'PAGE'], 'message' => ['mid' => $mid, 'text' => $text]]]]]];
    }

    private function echo(string $text, string $mid, ?string $metadata = null): array
    {
        return ['object' => 'page', 'entry' => [['id' => 'PAGE', 'messaging' => [['sender' => ['id' => 'PAGE'], 'recipient' => ['id' => 'U1'],
            'message' => array_filter(['mid' => $mid, 'text' => $text, 'is_echo' => true, 'metadata' => $metadata])]]]]];
    }

    private function deliver(array $payload, ?string $secret = 'shh')
    {
        $body = json_encode($payload);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $body, $secret);

        return $this->call('POST', '/api/store/messenger/webhook', [], [], [], $headers, $body);
    }

    /** The texts sent to people as the Page. */
    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Sent $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/PAGE/messages') && isset($r->data()['message']))
            ->map(fn (Sent $r) => $r->data())->values()->all();
    }

    #[Test]
    public function only_meta_is_believed(): void
    {
        $this->get('/api/store/messenger/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=4242')->assertOk()->assertSee('4242');
        $this->get('/api/store/messenger/webhook?hub.mode=subscribe&hub.verify_token=guess&hub.challenge=4242')->assertStatus(403);
        $this->deliver($this->inbound('hello'), null)->assertStatus(403);
        $this->deliver($this->inbound('hello'), 'not-the-secret')->assertStatus(403);
        $this->assertSame(0, DB::table('messenger_messages')->count());
        $this->assertSame([], $this->sent());
    }

    #[Test]
    public function luxe_answers_once_in_plain_text_with_full_links_and_knows_only_a_first_name(): void
    {
        $this->luxeSays = 'Yes — see **Silk Gown** at /shop/silk-gown';
        $this->deliver($this->inbound('Do you have gowns?'))->assertOk();
        $this->deliver($this->inbound('Do you have gowns?'))->assertOk();     // Meta sends it again

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('U1', $sent[0]['recipient']['id']);
        $this->assertSame('RESPONSE', $sent[0]['messaging_type']);
        $this->assertSame(Messenger::METADATA, $sent[0]['message']['metadata']);
        $this->assertSame('Yes — see Silk Gown at https://shop.test/shop/silk-gown', $sent[0]['message']['text']);

        // She is told where she is and who this is; only the tools that work here are offered.
        $asked = implode(' ', $this->prompts);
        $this->assertStringContainsString('FACEBOOK MESSENGER', $asked);
        $this->assertStringContainsString('first name on Facebook is Rudo', $asked);
        $this->assertStringContainsString('"name":"ask_for_person"', $asked);
        $this->assertStringNotContainsString('"name":"manage_cart"', $asked);
        $this->assertStringNotContainsString('"name":"remember_customer"', $asked);
        $this->assertSame('Rudo Moyo', DB::table('messenger_contacts')->value('name'));
        $this->assertSame(2, DB::table('messenger_messages')->count());
    }

    #[Test]
    public function someone_who_tapped_an_advert_is_answered_about_it_and_never_sent_to_a_dead_link(): void
    {
        $this->luxeSays = 'Apply at https://shop.test/shops/affiliate/apply';
        $payload = $this->inbound('Can I get more info on this?');
        $payload['entry'][0]['messaging'][0]['message']['referral'] = ['source' => 'ADS', 'type' => 'OPEN_THREAD', 'ad_id' => '99',
            'ads_context_data' => ['ad_title' => 'Got your own stock? Sell it in your BLESSLUXE shop.']];
        $this->deliver($payload)->assertOk();

        $asked = json_encode(array_map(fn ($p) => json_decode($p, true), $this->prompts), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('The advert said: “Got your own stock? Sell it in your BLESSLUXE shop.”', $asked);
        $this->assertStringContainsString('POTENTIAL CUSTOMER OR SELLER', $asked);
        $this->assertStringContainsString('https://shop.test/account/signup', $asked);
        $this->assertStringContainsString('Got your own stock?', (string) DB::table('messenger_messages')->where('direction', 'in')->value('body'));
        // The address she made up is put right before it goes.
        $this->assertSame('Apply at https://shop.test/affiliate/apply', $this->sent()[0]['message']['text']);
    }

    #[Test]
    public function a_person_answering_from_business_suite_quiets_luxe_and_her_own_echo_does_not(): void
    {
        $this->deliver($this->inbound('Hello'))->assertOk();
        $this->assertCount(1, $this->sent());

        // LUXE's own message coming back as an echo changes nothing.
        $this->deliver($this->echo('We have lovely dresses.', 'm_echo_luxe', Messenger::METADATA))->assertOk();
        $this->deliver($this->inbound('And suits?', 'm_in_2'))->assertOk();
        $this->assertCount(2, $this->sent());

        // A person on the team answers in Business Suite: LUXE steps back.
        $this->deliver($this->echo('Hi Rudo, this is Tari from the team.', 'm_echo_staff'))->assertOk();
        $this->assertSame('staff', DB::table('messenger_messages')->where('mid', 'm_echo_staff')->value('sender'));
        $this->deliver($this->inbound('Thanks Tari', 'm_in_3'))->assertOk();
        $this->assertCount(2, $this->sent());

        // …and comes back when the pause is over.
        $this->travel(Messenger::LUXE_PAUSE_HOURS + 1)->hours();
        $this->deliver($this->inbound('Anyone there?', 'm_in_4'))->assertOk();
        $this->assertCount(3, $this->sent());
    }

    #[Test]
    public function another_pages_messages_are_ignored_and_the_switch_only_logs(): void
    {
        $other = $this->inbound('hello');
        $other['entry'][0]['id'] = 'SOMEONE_ELSE';
        $this->deliver($other)->assertOk();
        $this->assertSame(0, DB::table('messenger_messages')->count());

        config(['services.messenger.luxe' => false]);
        $this->deliver($this->inbound('hello'))->assertOk();
        $this->assertSame(1, DB::table('messenger_messages')->count());
        $this->assertSame([], $this->sent());
    }

    #[Test]
    public function the_apps_webhook_is_never_pointed_at_a_laptop(): void
    {
        config(['app.url' => 'http://127.0.0.1:8000']);
        $r = Messenger::setWebhook();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not the public site', $r['error']);
        Http::assertNothingSent();
    }

    #[Test]
    public function asking_for_a_person_rings_the_bell_once_and_luxe_steps_back(): void
    {
        $this->deliver($this->inbound('Hello'))->assertOk();
        $this->assertTrue(Messenger::askForPerson('U1', 'Refund question'));
        $this->assertTrue(Messenger::askForPerson('U1', 'Refund question'));
        $this->assertTrue(Messenger::luxePaused(Messenger::contact('U1')));
        $this->assertLessThanOrEqual(\App\Models\User::count(), DB::table('notifications')->where('kind', 'messenger_human')->count());

        $this->deliver($this->inbound('Are you there?', 'm_in_2'))->assertOk();
        $this->assertCount(1, $this->sent());
    }
}
