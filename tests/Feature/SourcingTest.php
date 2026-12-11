<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Sourcing;
use App\Services\WarRoom\WarRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Sourcing: the two War Room members who write to SUPPLIERS on WhatsApp. A person
 * chooses who is written to first, a customer is never theirs, they never commit
 * the shop, and what there is to pay comes from our own records.
 */
class SourcingTest extends TestCase
{
    use RefreshDatabase;

    private array $answers = [];
    /** The templates Meta says exist. */
    private array $templates = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'services.google_ai.key' => 'k', 'app.url' => 'https://shop.test',
            'services.whatsapp' => array_merge((array) config('services.whatsapp'), ['token' => 'tok', 'phone_number_id' => '111', 'account_id' => '222', 'app_secret' => 'shh', 'luxe' => true]),
            'services.meta_social.token' => null, 'services.meta_social.page_id' => null]);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        Cache::flush();
        WarRoom::setConfig(['enabled' => true]);
        WarRoom::seed();
        // One callback: Laravel calls every stub for each request.
        Http::fake(function (Sent $r) {
            if (str_contains($r->url(), 'message_templates')) return Http::response(['data' => $this->templates]);
            if (str_contains($r->url(), 'graph.facebook.com')) return Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]);
            $next = array_shift($this->answers) ?? ['reply' => 'Thanks!'];

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => is_string($next) ? $next : json_encode($next)]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 100]]);
        });
    }

    private function approved(string $name): array
    {
        return ['name' => $name, 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Hello, this is {{1}} … {{2}}']]];
    }

    private function owner(): static
    {
        return $this->actingAs(User::factory()->create(), 'web');
    }

    /** What we sent on WhatsApp. */
    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => str_contains($r->url(), 'graph.facebook.com') && isset($r->data()['to']))->map(fn (Sent $r) => $r->data())->values()->all();
    }

    private function modelCalls(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => str_contains($r->url(), ':generateContent'))->values()->all();
    }

    private function writes(string $from, string $text, string $id): void
    {
        $body = json_encode(['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '111'], 'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Li Wei']]],
            'messages' => [['from' => $from, 'id' => $id, 'type' => 'text', 'text' => ['body' => $text]]]]]]]]]);
        $this->call('POST', '/api/store/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'shh')], $body)->assertOk();
    }

    /** A paid, imported line linked to a supplier; optionally a size of a series. */
    private function paidLine(string $n, int $cost = 4000, ?string $campaign = null, string $supplier = 'sup_1'): void
    {
        DB::table('suppliers')->insertOrIgnore(['id' => 'sup_1', 'name' => 'Istanbul Moda', 'phone' => '+90 532 111 2233', 'country' => 'TR', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->insertOrIgnore(['id' => "p_$n", 'title' => "Suit $n", 'handle' => "suit-$n", 'status' => 'published', 'sourcing' => 'import', 'supplier_id' => $supplier, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->insertOrIgnore(['id' => "o_$n", 'order_number' => "BL-$n", 'email' => 'b@test', 'payment_status' => 'paid', 'status' => 'completed', 'subtotal' => 9000, 'total' => 9000, 'currency_code' => 'usd', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_line_items')->insert(['id' => "l_$n", 'order_id' => "o_$n", 'product_id' => "p_$n", 'variant_id' => "v_$n", 'title' => "Suit $n", 'variant_title' => '48', 'quantity' => 2, 'unit_price' => 9000, 'unit_cost' => $cost,
            'metadata' => $campaign ? json_encode(['pack_campaign_id' => $campaign]) : null]);
    }

    #[Test]
    public function the_scout_finds_suppliers_and_writes_to_nobody(): void
    {
        $this->answers = ['Guangzhou Hua Garments, Guangzhou — women\'s dresses — WhatsApp +86 138 0013 8000 — https://hua.example — read at https://dir.example/hua',
            ['suppliers' => [
                ['name' => 'Guangzhou Hua Garments', 'city' => 'Guangzhou', 'sells' => 'Women\'s dresses', 'contact' => '+86 138 0013 8000', 'website' => 'https://hua.example', 'source_url' => 'https://dir.example/hua'],
                ['name' => 'No Contact Co', 'city' => 'Yiwu', 'sells' => 'Suits', 'contact' => null, 'website' => 'javascript:alert(1)', 'source_url' => null],
            ]]];
        $state = $this->owner()->postJson('/api/admin/sourcing/find', ['country' => 'China', 'what' => 'women\'s dresses'])->assertOk()->json();

        $this->assertSame(2, $state['result']['added']);
        $hua = collect($state['leads'])->firstWhere('name', 'Guangzhou Hua Garments');
        $this->assertSame('8613800138000', $hua['phone']);
        $this->assertSame('found', $hua['status']);
        $this->assertSame('https://dir.example/hua', $hua['source_url']);
        $this->assertNull(collect($state['leads'])->firstWhere('name', 'No Contact Co')['website'], 'Only a real web address is kept.');
        // The research is on the strongest model, with Google Search; the list is a second call without it.
        [$search, $list] = $this->modelCalls();
        $this->assertStringContainsString('/gemini-4-carbon:', $search->url());
        $this->assertArrayHasKey('tools', $search->data());
        $this->assertArrayNotHasKey('tools', $list->data());
        $this->assertSame([], $this->sent(), 'Finding a supplier messages nobody.');
        $this->assertFalse(Sourcing::owns('8613800138000'), 'A lead nobody started is not ours to answer.');

        // The same search again adds nothing new.
        $this->answers = ['same', ['suppliers' => [['name' => 'Guangzhou Hua Garments', 'contact' => '+8613800138000']]]];
        $this->assertSame(0, $this->postJson('/api/admin/sourcing/find', ['country' => 'China'])->json('result.added'));
    }

    #[Test]
    public function a_first_message_needs_a_person_and_an_approved_template_then_the_scout_carries_the_chat_as_a_buyer_would(): void
    {
        DB::table('supplier_leads')->insert(['id' => 'lead1', 'name' => 'Hua Garments', 'country' => 'China', 'sells' => 'women\'s dresses', 'phone' => '8613800138000', 'status' => 'found', 'created_at' => now(), 'updated_at' => now()]);

        // No approved template: WhatsApp would refuse a first message, so we say why and send nothing.
        $this->owner()->postJson('/api/admin/sourcing/leads/lead1/start')->assertStatus(422);
        $this->assertSame([], $this->sent());

        $this->templates = [$this->approved('supplier_intro')];
        Cache::flush();
        $this->postJson('/api/admin/sourcing/leads/lead1/start')->assertOk();
        $first = $this->sent()[0];
        $this->assertSame('template', $first['type']);
        $this->assertSame('supplier_intro', $first['template']['name']);
        $this->assertSame('Tafadzwa', $first['template']['components'][0]['parameters'][0]['text']);
        $this->assertSame('contacted', DB::table('supplier_leads')->where('id', 'lead1')->value('status'));
        $this->postJson('/api/admin/sourcing/leads/lead1/start')->assertOk();
        $this->assertCount(1, $this->sent(), 'Pressing Start twice sends once.');

        // They answer: it is the scout who replies — not LUXE — and what was learned is kept.
        $this->answers = [['reply' => 'Thanks Li Wei! Could you send photos of your newest dresses?', 'learned' => 'Makes women\'s dresses. Minimum 5 per style.', 'needs_owner' => false]];
        $this->writes('8613800138000', 'Hello, yes we do wholesale. MOQ 5 per style.', 'wamid.in.1');

        $this->assertSame('Thanks Li Wei! Could you send photos of your newest dresses?', $this->sent()[1]['text']['body']);
        $lead = DB::table('supplier_leads')->where('id', 'lead1')->first();
        $this->assertSame('talking', $lead->status);
        $this->assertStringContainsString('Minimum 5', $lead->learned);
        $prompt = json_encode($this->modelCalls()[0]->data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('/gemini-4-carbon:', $this->modelCalls()[0]->url());
        $this->assertStringContainsString('MOQ 5 per style', $prompt);
        $this->assertStringContainsString('Never place an order, agree a price, promise a payment', $prompt);
        $this->assertStringContainsString('Never claim to be human', $prompt);
        $this->assertStringNotContainsString('search_products', $prompt, 'The shopping assistant has no part in a supplier\'s chat.');
    }

    #[Test]
    public function a_supplier_asking_for_money_rings_the_owner_and_the_member_goes_quiet(): void
    {
        DB::table('supplier_leads')->insert(['id' => 'lead1', 'name' => 'Hua Garments', 'phone' => '8613800138000', 'status' => 'talking', 'created_at' => now(), 'updated_at' => now()]);
        User::factory()->create();
        $this->answers = [['reply' => 'Let me confirm with the owner and come back to you.', 'learned' => 'Wants 50% deposit.', 'needs_owner' => true, 'why_owner' => 'They want a 50% deposit to start.']];
        $this->writes('8613800138000', 'Please send 50% deposit to this account to start.', 'wamid.in.1');

        $this->assertSame(1, DB::table('notifications')->where('kind', 'supplier_needs_owner')->count());
        $this->assertNotNull(DB::table('whatsapp_contacts')->where('phone', '8613800138000')->value('needs_human_at'));

        $calls = count($this->modelCalls());
        $this->writes('8613800138000', 'Hello?', 'wamid.in.2');
        $this->assertCount($calls, $this->modelCalls(), 'Nothing more is said until a person has answered.');
        $this->assertCount(1, $this->sent());
    }

    #[Test]
    public function a_customer_is_never_the_buying_teams_and_a_customers_number_is_never_started_as_a_supplier(): void
    {
        $this->answers = ['We have lovely dresses.'];
        $this->writes('263771234567', 'Do you have dresses?', 'wamid.in.1');
        $this->assertStringNotContainsString('gemini-4-carbon', $this->modelCalls()[0]->url(), 'A shopper is LUXE\'s, on her own model.');

        DB::table('customers')->insert(['id' => 'c1', 'email' => 'c@test', 'phone' => '0771234567', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('supplier_leads')->insert(['id' => 'lead1', 'name' => 'Not really a supplier', 'phone' => '263771234567', 'status' => 'found', 'created_at' => now(), 'updated_at' => now()]);
        $this->templates = [$this->approved('supplier_intro')];
        Cache::flush();
        $before = count($this->sent());
        $this->owner()->postJson('/api/admin/sourcing/leads/lead1/start')->assertStatus(422);
        $this->assertCount($before, $this->sent());
    }

    #[Test]
    public function the_buyer_asks_about_paid_imports_and_filled_series_only_and_what_there_is_to_pay_is_our_own_figure(): void
    {
        User::factory()->create();
        $this->paidLine('1', 4000);
        DB::table('pack_definitions')->insert(['id' => 'd', 'product_id' => 'p_1', 'pack_kind' => 'series', 'title' => 'Run', 'handle' => 'run', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_open', 'pack_definition_id' => 'd', 'public_code' => 'OPEN1', 'title' => 'Open run', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_full', 'pack_definition_id' => 'd', 'public_code' => 'FULL1', 'title' => 'Full run', 'status' => 'filled', 'created_at' => now(), 'updated_at' => now()]);
        $this->paidLine('2', 3000, 'camp_open');
        $this->paidLine('3', 3500, 'camp_full');

        $group = Sourcing::toOrder()[0];
        $this->assertSame(['Suit 1', 'Suit 3'], array_column($group['lines'], 'title'), 'A series that has not filled is not ordered.');
        $this->assertSame(2 * 4000 + 2 * 3500, $group['cost']);

        // They wrote today, so the question goes as ordinary text — as a person would type it.
        DB::table('whatsapp_contacts')->insert(['phone' => '905321112233', 'last_inbound_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->owner()->postJson('/api/admin/sourcing/suppliers/sup_1/ask')->assertOk();
        $asked = $this->sent()[0];
        $this->assertSame('905321112233', $asked['to']);
        $this->assertStringContainsString('Rutendo here from BLESSLUXE', $asked['text']['body']);
        $this->assertStringContainsString('Suit 1 — 48 ×2 (2 pieces)', $asked['text']['body']);
        $this->assertStringNotContainsString('$', $asked['text']['body'], 'Our cost is never told to a supplier.');
        $this->postJson('/api/admin/sourcing/suppliers/sup_1/ask')->assertStatus(422);
        $this->assertCount(1, $this->sent(), 'The same pieces are asked about once.');

        // They say yes, with a total of their own. The owner is told OUR figure; theirs is kept word for word beside it.
        $this->answers = [['reply' => 'Great, thank you. I\'ll confirm with the owner and come back about payment.', 'verdict' => 'available', 'answer' => 'All four suits are in stock.', 'quoted' => 'total 155 USD', 'needs_owner' => false]];
        $this->writes('905321112233', 'Yes all available. total 155 USD', 'wamid.in.1');

        $check = DB::table('supplier_checks')->first();
        $this->assertSame('available', $check->status);
        $this->assertSame(15000, (int) $check->cost);
        $this->assertSame('total 155 USD', $check->quoted);
        $bell = DB::table('notifications')->where('kind', 'supplier_answer')->first();
        $this->assertSame('Istanbul Moda has all 4 pieces — $150.00 to pay', $bell->title);

        // "I have paid": the lines are ticked as confirmed and leave the list.
        $this->postJson("/api/admin/sourcing/checks/{$check->id}/paid")->assertOk();
        $this->assertNotNull(json_decode(DB::table('order_line_items')->where('id', 'l_1')->value('metadata'), true)['supplier_confirmed_at']);
        $this->assertSame([], Sourcing::toOrder());
    }

    #[Test]
    public function nothing_is_asked_by_itself_unless_switched_on_and_a_dismissed_member_does_nothing(): void
    {
        $this->paidLine('1');
        DB::table('whatsapp_contacts')->insert(['phone' => '905321112233', 'last_inbound_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['asked' => 0], Sourcing::run());
        Sourcing::setConfig(['auto_ask' => true]);
        $this->assertSame(['asked' => 1], Sourcing::run());
        $this->assertSame(['asked' => 0], Sourcing::run(), 'Once per piece.');
        $this->assertCount(1, $this->sent());

        // Dismissed: the buyer answers nobody and costs nothing.
        WarRoom::setStatus((string) DB::table('war_room_staff')->where('key', 'buyer')->value('id'), false);
        WarRoom::setStatus((string) DB::table('war_room_staff')->where('key', 'scout')->value('id'), false);
        $this->writes('905321112233', 'Yes available', 'wamid.in.1');
        $this->assertSame([], $this->modelCalls());
        $this->owner()->postJson('/api/admin/sourcing/find', ['country' => 'China'])->assertStatus(422);
    }
}
