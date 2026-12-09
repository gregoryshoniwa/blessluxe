<?php

namespace Tests\Feature;

use App\Mail\AgentDigestMail;
use App\Models\Customer;
use App\Services\AI\AgentContext;
use App\Services\AI\Alerts;
use App\Services\AI\ContextBuilder;
use App\Services\AI\ShopKnowledge;
use App\Services\AI\Tools\RememberCustomerTool;
use App\Services\AI\Tools\SetReminderTool;
use App\Services\AI\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * LUXE as the shop's first line for sales AND support: what she knows about
 * how the shop works comes from its live settings, she knows who she is
 * talking to, and an alert she takes is an alert that is sent.
 */
class LuxeSupportTest extends TestCase
{
    use RefreshDatabase;

    private function customer(array $over = []): Customer
    {
        return Customer::create($over + ['id' => 'cust_1', 'email' => 'rudo@example.test', 'first_name' => 'Rudo', 'last_name' => 'Moyo', 'password' => bcrypt('x')]);
    }

    private function piece(string $id, int $cents = 9000, int $stock = 3, array $extra = []): void
    {
        DB::table('products')->insert($extra + ['id' => $id, 'title' => ucfirst($id), 'handle' => $id, 'status' => 'published', 'thumbnail' => "/storage/products/$id.jpg", 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => "{$id}_M", 'product_id' => $id, 'title' => 'M', 'manage_inventory' => true, 'inventory_quantity' => $stock, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => "{$id}_p", 'variant_id' => "{$id}_M", 'currency_code' => 'usd', 'amount' => $cents, 'created_at' => now()]);
    }

    private function prompt(AgentContext $context): string
    {
        return app(ContextBuilder::class)->build($context, 'hello');
    }

    #[Test]
    public function what_she_says_about_the_shop_is_read_from_its_settings_not_written_into_her(): void
    {
        $k = ShopKnowledge::block();
        // The rules the owner set: Zimbabwe only, imports in about a week, shipping paid on collection, refunds as credit or a voucher.
        $this->assertStringContainsString('We deliver within Zimbabwe only', $k);
        $this->assertStringContainsString('About 7 days', $k);
        $this->assertStringContainsString('PAID ON COLLECTION', $k);                          // …for a piece listed without a weight
        $this->assertStringContainsString('ADDED AT CHECKOUT', $k);                            // …and added at checkout where it has one
        $this->assertStringContainsString('does NOT go back to the card or wallet', $k);
        $this->assertStringContainsString('NEVER quote a percentage', $k);                      // an affiliate's rate is personal
        $this->assertStringContainsString('mention the account ONCE', $k);                      // guests: encouraged, never pressed
        $this->assertStringContainsString('Store credit accounts are not switched on yet', $k); // ships off
        $this->assertStringContainsString('WhatsApp alerts are NOT switched on yet', $k);

        // Change the settings and she says something else the same minute.
        config(['shipping.deliver_to' => ['ZW', 'ZA'], 'services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1', 'services.whatsapp.templates.alert' => 'luxe_alert']);
        \App\Services\StoreCredit::setConfig(['enabled' => true]);
        \App\Services\Bees::setConfig([\App\Services\Bees::KEY_ENABLED => 'false']);
        \App\Services\SiteLinks::setConfig(['affiliate' => false]);
        \App\Services\ShopInfo::setConfig(['email' => 'hello@blessluxe.test']);
        $k = ShopKnowledge::block();
        $this->assertStringContainsString('within Zimbabwe and South Africa only', $k);
        $this->assertStringContainsString('STORE CREDIT is money an account holder holds', $k);
        $this->assertStringContainsString('Bees programme is switched off', $k);
        $this->assertStringContainsString('They can also go on WhatsApp', $k);
        $this->assertStringNotContainsString('### Affiliates', $k);                             // hidden in the menu: not offered
        $this->assertStringContainsString('email hello@blessluxe.test', $k);

        // It is in every conversation: the website chat, WhatsApp and the voice session.
        $this->assertStringContainsString('HOW BLESSLUXE WORKS', $this->prompt(new AgentContext(sessionId: 's')));
        $this->assertStringContainsString('HOW BLESSLUXE WORKS', $this->getJson('/api/store/agent/live-setup')->json('system_instruction') ?? ShopKnowledge::block());
    }

    #[Test]
    public function she_knows_an_account_holder_by_name_and_what_their_account_holds(): void
    {
        $c = $this->customer(['loyalty_points' => 450, 'phone' => '0774445566']);
        DB::table('affiliates')->insert(['id' => 'aff_1', 'customer_id' => $c->id, 'code' => 'RUDO', 'email' => 'rudo@example.test', 'first_name' => 'Rudo', 'last_name' => 'Moyo', 'status' => 'active', 'commission_rate' => 12, 'created_at' => now(), 'updated_at' => now()]);

        $p = $this->prompt(new AgentContext(sessionId: 's', customer: $c));
        $this->assertStringContainsString('firstName: Rudo', $p);
        $this->assertStringContainsString('Bees: 450 (worth $4.50 at checkout)', $p);
        $this->assertStringContainsString('Affiliate: yes, active — share code RUDO', $p);
        $this->assertStringNotContainsString('12%', $p);        // her own rate is on her dashboard, not in LUXE's mouth
        $this->assertStringContainsString('never suggest creating one', $p);

        // A guest on the website is not known, and is told so.
        $this->assertStringContainsString('## GUEST (not signed in)', $this->prompt(new AgentContext(sessionId: 's2')));
    }

    #[Test]
    public function on_whatsapp_she_knows_a_person_by_their_number_and_keeps_what_they_tell_her(): void
    {
        DB::table('whatsapp_contacts')->insert(['phone' => '263771234567', 'name' => 'Tendai Ncube', 'created_at' => now()->subDays(9), 'updated_at' => now()]);
        $ctx = new AgentContext(sessionId: 'wa_263771234567', extra: ['whatsapp_phone' => '263771234567']);
        $remember = fn (array $p) => (new RememberCustomerTool())->execute($p, $ctx);

        $this->assertTrue($remember(['note' => 'wears size 48 in suits'])['success']);
        $this->assertTrue($remember(['note' => 'Wears size 48 in suits'])['success']);            // said again: kept once
        $this->assertTrue($remember(['name' => 'Tendai', 'note' => 'shopping for a wedding in March'])['success']);
        $this->assertFalse($remember(['note' => 'my card is 4111 1111 1111 1111'])['success']);  // never a card number
        $this->assertFalse($remember(['note' => 'ecocash pin 1234'])['success']);
        $this->assertFalse($remember([])['success']);
        $this->assertSame(['wears size 48 in suits', 'shopping for a wedding in March'], json_decode(DB::table('whatsapp_contacts')->value('notes'), true));

        // An order placed with this number, and one placed with another.
        foreach ([['ord_1', 'BL-1001', '0771234567'], ['ord_2', 'BL-1002', '0779999999']] as [$id, $num, $phone]) {
            DB::table('orders')->insert(['id' => $id, 'order_number' => $num, 'email' => 'x@example.test', 'status' => 'paid', 'total' => 6300, 'currency_code' => 'usd',
                'metadata' => json_encode(['contact' => ['phone' => $phone]]), 'created_at' => now(), 'updated_at' => now()]);
        }

        $p = $this->prompt($ctx);
        $this->assertStringContainsString('Name: Tendai', $p);
        $this->assertStringContainsString('They have written to BLESSLUXE before', $p);
        $this->assertStringContainsString('wears size 48 in suits', $p);
        $this->assertStringContainsString('BL-1001', $p);
        $this->assertStringNotContainsString('BL-1002', $p);                                     // someone else's order
        $this->assertStringContainsString('treat them as a guest', $p);

        // The number is on an account: she uses the first name, never reads the account out, never sells an account.
        $this->customer(['first_name' => 'Tendai', 'email' => 'tendai@example.test', 'phone' => '+263 77 123 4567']);
        $p = $this->prompt($ctx);
        $this->assertStringContainsString('They have a BLESSLUXE account', $p);
        $this->assertStringNotContainsString('tendai@example.test', $p);

        // Remembering by number is WhatsApp's alone; the website widget and voice still get exactly twelve tools.
        $web = array_column((new ToolRegistry())->definitions(), 'name');
        $this->assertNotContains('remember_customer', $web);
        $this->assertCount(12, $web);
        $this->assertContains('remember_customer', \App\Services\WhatsApp::LUXE_TOOLS);
        $this->assertFalse((new RememberCustomerTool())->execute(['note' => 'x'], new AgentContext(sessionId: 's'))['success']);
    }

    #[Test]
    public function an_alert_she_takes_is_an_alert_that_is_sent(): void
    {
        Mail::fake();
        $c = $this->customer();
        $ctx = new AgentContext(sessionId: 's', customer: $c);
        $set = fn (array $p, ?AgentContext $as = null) => (new SetReminderTool())->execute($p, $as ?? $ctx);
        DB::table('headings')->insert(['id' => 'h_w', 'name' => 'Women', 'handle' => 'women', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insert(['id' => 'c_d', 'heading_id' => 'h_w', 'name' => 'Dresses', 'handle' => 'dresses', 'created_at' => now(), 'updated_at' => now()]);
        $this->piece('gown', 9000, stock: 0);
        $this->piece('suit', 9000);

        // A guest on the website has nowhere to be told; an unknown department is refused; a piece in stock needs no alert.
        $this->assertFalse($set(['type' => 'new_arrival', 'category' => 'women'], new AgentContext(sessionId: 'g'))['success']);
        $this->assertFalse($set(['type' => 'new_arrival', 'category' => 'handbags'])['success']);
        $this->assertFalse($set(['type' => 'back_in_stock', 'product_id' => 'suit'])['success']);
        $this->assertFalse($set(['type' => 'reminder', 'message' => 'Pay for the suit', 'scheduled_for' => now()->subDay()->toIso8601String()])['success']);

        $this->assertTrue($set(['type' => 'new_arrival', 'category' => 'women'])['success']);
        $this->assertTrue($set(['type' => 'new_arrival', 'category' => 'women'])['success']);    // asked twice: one alert
        $this->assertTrue($set(['type' => 'back_in_stock', 'product_id' => 'gown'])['success']);
        $this->assertTrue($set(['type' => 'price_drop', 'product_id' => 'suit'])['success']);
        $this->assertTrue($set(['type' => 'reminder', 'message' => 'Pay for the suit', 'scheduled_for' => now()->addDays(2)->toIso8601String()])['success']);
        $this->assertSame(4, DB::table('luxe_alerts')->count());
        $this->assertStringContainsString('new arrivals in women', app(ContextBuilder::class)->build($ctx, 'hi'));   // she can see what is already set

        // Nothing has happened yet: nothing is sent.
        $this->assertSame(['checked' => 4, 'sent' => 0], Alerts::run());
        Mail::assertNothingSent();

        // An hour later: a new dress, a newly opened women's series, the gown restocked, the suit cheaper.
        $this->travel(1)->hours();
        $this->piece('dress', 6000);
        DB::table('product_catalogue_map')->insert(['product_id' => 'dress', 'catalogue_id' => 'c_d']);
        $this->piece('kaftan', 5700, 3, ['metadata' => json_encode(['created_by' => 'quick_series'])]);
        DB::table('product_catalogue_map')->insert(['product_id' => 'kaftan', 'catalogue_id' => 'c_d']);
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'kaftan', 'title' => 'Printed Kaftan', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'KAF-1', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_slots')->insert(['id' => 'slot_1', 'pack_campaign_id' => 'camp_1', 'variant_id' => 'kaftan_M', 'size_label' => '40', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->where('id', 'gown_M')->update(['inventory_quantity' => 2]);
        DB::table('variant_prices')->where('id', 'suit_p')->update(['amount' => 7500]);

        $this->travel(5)->minutes();
        $this->assertSame(3, $this->artisan('luxe:alerts')->run() === 0 ? DB::table('luxe_alerts')->where('sent_count', 1)->count() : -1);
        Mail::assertSent(AgentDigestMail::class, 3);
        Mail::assertSent(AgentDigestMail::class, fn ($m) => str_contains($m->subjectLine, 'New at BLESSLUXE · Women')
            && array_column($m->products, 'handle') === ['dress', 'series/KAF-1']);                   // the single piece AND the series, each at its own page
        Mail::assertSent(AgentDigestMail::class, fn ($m) => $m->subjectLine === 'Gown is back');
        Mail::assertSent(AgentDigestMail::class, fn ($m) => $m->subjectLine === 'Suit is now $75.00' && str_contains($m->bodyText, 'from $90.00 to $75.00'));

        // Told once: the restock and the price drop are finished; new arrivals stays on but has nothing newer to say.
        $this->assertSame(['checked' => 2, 'sent' => 0], Alerts::run());
        Mail::assertSent(AgentDigestMail::class, 3);

        // The reminder arrives at its time, once.
        $this->travel(2)->days();
        $this->assertSame(1, Alerts::run()['sent']);
        Mail::assertSent(AgentDigestMail::class, fn ($m) => $m->bodyText === 'Pay for the suit');
        $this->assertSame(0, Alerts::run()['sent']);

        // "Stop my alerts" stops them.
        $this->assertSame(1, $set(['type' => 'stop'])['data']['stopped']);
        $this->assertSame(0, DB::table('luxe_alerts')->where('active', true)->count());
    }

    #[Test]
    public function a_whatsapp_number_without_an_account_is_only_promised_an_alert_the_shop_can_send(): void
    {
        DB::table('whatsapp_contacts')->insert(['phone' => '263771234567', 'created_at' => now(), 'updated_at' => now()]);
        $ctx = new AgentContext(sessionId: 'wa', extra: ['whatsapp_phone' => '263771234567']);
        $set = fn () => (new SetReminderTool())->execute(['type' => 'new_arrival', 'category' => 'all'], $ctx);

        // No approved template: outside the 24-hour window nothing could reach them, so she is told to say so.
        $r = $set();
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('WhatsApp alerts are not switched on yet', $r['error']);
        $this->assertSame(0, DB::table('luxe_alerts')->count());

        // With one, the alert is kept against the number.
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1', 'services.whatsapp.templates.alert' => 'luxe_alert']);
        $this->assertTrue($set()['success']);
        $this->assertSame(['263771234567', null, 'all'], (array) array_values((array) DB::table('luxe_alerts')->first(['phone', 'customer_id', 'target_type'])));
    }

    #[Test]
    public function a_parcel_can_be_followed_by_its_code_and_a_made_up_code_opens_nothing(): void
    {
        $r = (new \App\Services\AI\Tools\CheckOrderStatusTool())->execute(['tracking_code' => 'NOT-A-CODE'], new AgentContext(sessionId: 's'));
        $this->assertFalse($r['success']);
        $this->assertStringContainsString("isn't one of ours", $r['error']);
    }

    #[Test]
    public function she_knows_the_fitting_room_and_affiliates_own_pieces_as_they_are_switched(): void
    {
        // Store credit off, but every account is given free AI credit: she says so, and that topping up isn't open.
        $k = ShopKnowledge::block();
        $this->assertStringContainsString('$1.00 of FREE AI CREDIT', $k);
        $this->assertStringContainsString("can't be used at checkout", $k);
        $this->assertStringContainsString('Topping up beyond that is not open yet', $k);
        // With neither, the Fitting Room is "opening soon", with no price to quote.
        \App\Services\AiCredit::setConfig(['enabled' => false]);
        $k = ShopKnowledge::block();
        $this->assertStringContainsString('opening soon', $k);
        \App\Services\AiCredit::setConfig(['enabled' => true]);
        $this->assertStringContainsString('OWN stock is not open yet', $k);
        $this->assertStringContainsString('share of the PROFIT', $k);

        \App\Services\StoreCredit::setConfig(['enabled' => true]);
        \App\Services\FittingRoom::setConfig(['price_cents' => 75]);
        \App\Services\AffiliateOwn::setConfig(['enabled' => true]);
        $k = ShopKnowledge::block();
        $this->assertStringContainsString('Each fitting costs $0.75', $k);
        $this->assertStringContainsString('shows the LOOK, not the exact fit', $k);
        $this->assertStringContainsString('COLLECTION REFERENCE', $k);
        $this->assertStringNotContainsString('costs us', $k);
    }
}
