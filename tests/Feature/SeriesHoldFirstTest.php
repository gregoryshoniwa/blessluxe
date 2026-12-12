<?php

namespace Tests\Feature;

use App\Mail\SeriesReadyMail;
use App\Models\Customer;
use App\Models\User;
use App\Services\SeriesHolds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A series is held first and paid last: taking a size costs nothing, nobody can
 * pay until every size is held AND staff have approved it (having asked the
 * supplier), and from then each holder has a set time to pay.
 */
class SeriesHoldFirstTest extends TestCase
{
    use RefreshDatabase;

    private const RUDO = ['name' => 'Rudo Moyo', 'phone' => '0772000001', 'email' => 'rudo@guest.test'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Silk Gown', 'handle' => 'silk-gown', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'One size', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 9000, 'created_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'prod_1', 'title' => 'Gown run', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'GOWN1', 'title' => 'Silk Gown', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['S', 'M'] as $size) {
            DB::table('pack_slots')->insert(['id' => "slot_$size", 'pack_campaign_id' => 'camp_1', 'variant_id' => 'var_1', 'size_label' => $size, 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('customers')->insert(['id' => 'cust_1', 'email' => 'tari@account.test', 'first_name' => 'Tari', 'last_name' => 'Ncube', 'phone' => '0773000002', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function hold(string $size, array $who = self::RUDO) { return $this->postJson("/api/store/series/GOWN1/slots/slot_$size/reserve", $who); }
    private function pay(string $size) { return $this->postJson("/api/store/series/GOWN1/slots/slot_$size/pay"); }
    private function page(): array { return $this->getJson('/api/store/series/GOWN1')->assertOk()->json(); }
    private function staff(): static { Auth::forgetGuards(); return $this->actingAs(User::factory()->create(), 'web'); }

    #[Test]
    public function a_size_is_held_without_paying_and_paid_only_after_every_size_is_held_and_staff_approve(): void
    {
        // A guest holds S: no money, nothing in a bag, no clock.
        $this->hold('S')->assertOk()->assertJsonPath('phase', 'collecting');
        $s = DB::table('pack_slots')->where('id', 'slot_S')->first();
        $this->assertSame(['reserved', null, 'Rudo Moyo', 'RM'], [$s->status, $s->reserved_until, $s->holder_name, $s->buyer_initials]);
        $this->assertSame(0, DB::table('cart_line_items')->count());
        $page = $this->page();
        $this->assertSame(['collecting', 1, 1, 50], [$page['campaign']['phase'], $page['totals']['taken'], $page['totals']['needs'], $page['totals']['fill_percent']]);
        $this->assertSame(['RM'], $page['campaign']['people']);

        // Not payable, and not approvable, while a size is still open.
        $this->pay('S')->assertStatus(422);
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/approve')->assertStatus(422);
        $this->assertSame(0, DB::table('notifications')->where('kind', 'series_ready')->count());

        // An account holder takes the last size with nothing typed: staff are rung, once.
        Auth::forgetGuards();
        $this->flushSession();
        $this->actingAs(Customer::find('cust_1'), 'customer')->postJson('/api/store/series/GOWN1/slots/slot_M/reserve')->assertOk()->assertJsonPath('phase', 'checking');
        $this->assertSame(1, DB::table('notifications')->where('kind', 'series_ready')->where('recipient_type', 'admin')->count());
        $this->pay('M')->assertStatus(422);                                    // every size held is still not "pay"
        // Each holder has their size by email (their own link), and the first hears another was taken — nobody is asked to pay.
        Mail::assertSent(SeriesReadyMail::class, fn ($m) => $m->hasTo('rudo@guest.test') && str_contains((string) $m->subjectLine, 'is yours') && str_contains($m->link, '?hold='));
        Mail::assertSent(SeriesReadyMail::class, fn ($m) => $m->hasTo('rudo@guest.test') && str_starts_with((string) $m->subjectLine, 'Another size was taken'));
        Mail::assertNotSent(SeriesReadyMail::class, fn ($m) => $m->subjectLine === null);

        // Staff see who to ring round, and approve.
        $board = $this->staff()->getJson('/api/admin/series/campaigns/camp_1/holds')->assertOk()->json();
        $this->assertSame('checking', $board['campaign']['phase']);
        $this->assertSame([['S', 'Rudo Moyo', '0772000001', false], ['M', 'Tari Ncube', '0773000002', true]],
            collect($board['slots'])->sortByDesc('size')->map(fn ($x) => [$x['size'], $x['name'], $x['phone'], $x['account']])->values()->all());
        $this->postJson('/api/admin/series/campaigns/camp_1/approve')->assertOk()->assertJsonPath('told', 2);
        $this->postJson('/api/admin/series/campaigns/camp_1/approve')->assertStatus(422);       // once

        // Each holder is told, with their own link, and has the time to pay.
        $this->assertSame(2, Mail::sent(SeriesReadyMail::class, fn ($m) => $m->subjectLine === null)->count());
        Mail::assertSent(SeriesReadyMail::class, fn ($m) => $m->hasTo('rudo@guest.test') && str_contains($m->link, '?hold=' . DB::table('pack_slots')->where('id', 'slot_S')->value('pay_token')) && $m->sizes === 'S');
        $this->assertSame(1, DB::table('notifications')->where('kind', 'series_pay')->where('recipient_id', 'cust_1')->count());
        $until = \Illuminate\Support\Carbon::parse(DB::table('pack_slots')->where('id', 'slot_M')->value('reserved_until'));
        $this->assertEqualsWithDelta(SeriesHolds::PAY_HOURS * 60, now()->diffInMinutes($until), 2);

        // Now — and only now — the account holder's size goes into the bag.
        Auth::forgetGuards();
        $this->actingAs(Customer::find('cust_1'), 'customer');
        $this->assertSame('paying', $this->page()['campaign']['phase']);
        $this->pay('S')->assertStatus(403);                                    // not theirs
        $this->pay('M')->assertOk();
        $line = DB::table('cart_line_items')->first();
        $this->assertSame(['slot_M', 9000], [json_decode($line->metadata, true)['pack_slot_id'], (int) $line->unit_price]);
        $this->assertNull(SeriesHolds::bagProblem(DB::table('cart_line_items')->get()->map(fn ($l) => (object) ['metadata' => json_decode($l->metadata, true)])));
    }

    #[Test]
    public function the_checkout_refuses_a_series_size_that_is_not_approved_yet(): void
    {
        $this->hold('S')->assertOk();
        // A line that should not exist (an old bag, a crafted request): the checkout asks the same question.
        $cart = 'cart_x';
        DB::table('carts')->insert(['id' => $cart, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cart_line_items')->insert(['id' => 'cli_x', 'cart_id' => $cart, 'variant_id' => 'var_1', 'quantity' => 1, 'unit_price' => 9000,
            'metadata' => json_encode(['pack_slot_id' => 'slot_S', 'pack_campaign_id' => 'camp_1', 'pack_public_code' => 'GOWN1']), 'created_at' => now(), 'updated_at' => now()]);

        $this->withSession(['cart_id' => $cart])->postJson('/api/store/payments/initiate', [])->assertStatus(422)->assertJsonPath('needs', 'series');
        $this->assertSame(0, DB::table('payment_sessions')->count());
    }

    #[Test]
    public function a_guest_pays_from_another_device_with_the_link_and_nobody_else_can(): void
    {
        $this->hold('S')->assertOk();
        $this->flushSession();                                                 // a second person, on their own phone
        $this->hold('M', ['name' => 'Chipo Dube', 'phone' => '0774000003', 'email' => 'chipo@guest.test'])->assertOk();
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/approve')->assertOk();
        $key = DB::table('pack_slots')->where('id', 'slot_S')->value('pay_token');

        // Another device: the size is not theirs until the link is opened.
        Auth::forgetGuards();
        $this->flushSession();
        $this->pay('S')->assertStatus(403);
        $this->postJson('/api/store/series/GOWN1/claim', ['hold' => str_repeat('x', 40)])->assertOk()->assertJsonPath('ok', false);
        $this->pay('S')->assertStatus(403);
        $this->postJson('/api/store/series/GOWN1/claim', ['hold' => $key])->assertOk()->assertJsonPath('ok', true);
        $this->pay('S')->assertOk();
        $this->pay('M')->assertStatus(403);                                    // the link opens one person's sizes, not the series

        // The page never says who holds a size, or how to reach them, or the key to their link.
        $body = $this->getJson('/api/store/series/GOWN1')->getContent();
        foreach (['Rudo', 'Chipo', '0772000001', 'rudo@guest.test', 'chipo@guest.test', $key, DB::table('pack_slots')->where('id', 'slot_M')->value('holder_token')] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame(['RM', 'CD'], collect(json_decode($body, true)['slots'])->sortByDesc('size_label')->pluck('buyer')->values()->all());
    }

    #[Test]
    public function a_size_nobody_pays_for_in_time_opens_again_and_the_next_holder_can_pay_at_once(): void
    {
        $this->hold('S')->assertOk();
        $this->hold('M')->assertOk();
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/approve')->assertOk();
        Auth::forgetGuards();
        $this->pay('S')->assertOk();
        $this->assertSame(1, DB::table('cart_line_items')->count());

        $this->travel(SeriesHolds::PAY_HOURS + 1)->hours();
        $page = $this->page();                                                 // reading the page heals it
        $this->assertSame([2, 'paying'], [$page['totals']['available'], $page['campaign']['phase']]);
        $this->assertSame(0, DB::table('cart_line_items')->count());
        $this->assertNull(DB::table('pack_slots')->where('id', 'slot_S')->value('holder_email'));

        // Someone new: the series is already confirmed, so they hold and pay straight away.
        $this->flushSession();
        $this->hold('S', ['name' => 'Chipo Dube', 'phone' => '0774000003', 'email' => 'chipo@guest.test'])->assertOk()->assertJsonPath('phase', 'paying');
        $this->assertNotNull(DB::table('pack_slots')->where('id', 'slot_S')->value('reserved_until'));
        $this->pay('S')->assertOk();
    }

    #[Test]
    public function when_the_supplier_no_longer_has_it_holders_are_told_and_nobody_is_owed_anything(): void
    {
        $this->hold('S')->assertOk();
        $this->hold('M')->assertOk();
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/cancel')->assertOk();

        Mail::assertSent(SeriesReadyMail::class, fn ($m) => $m->hasTo('rudo@guest.test') && str_contains((string) $m->subjectLine, 'is not going ahead') && str_contains((string) $m->note, 'not paid anything'));
        $this->assertSame(['available', 'available'], DB::table('pack_slots')->orderBy('id')->pluck('status')->all());
        $this->assertSame([0, 0], [DB::table('gift_vouchers')->count(), DB::table('orders')->count()]);
        Auth::forgetGuards();
        $this->hold('S')->assertStatus(422);                                   // closed
    }

    #[Test]
    public function one_person_may_hold_as_many_sizes_as_they_like_and_a_hold_can_be_let_go_or_freed_by_staff(): void
    {
        foreach (['L', 'XL'] as $size) {
            DB::table('pack_slots')->insert(['id' => "slot_$size", 'pack_campaign_id' => 'camp_1', 'variant_id' => 'var_1', 'size_label' => $size, 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
        // The owner's rule: no limit on how many sizes one person holds.
        foreach (['S', 'M', 'L', 'XL'] as $size) $this->hold($size)->assertOk();
        $this->assertSame(4, DB::table('pack_slots')->where('status', 'reserved')->count());

        // Letting one go reopens it; staff can free one too (the person can't be reached).
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/release')->assertOk();
        $this->assertNull(DB::table('pack_campaigns')->where('id', 'camp_1')->value('ready_at'));
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/slots/slot_M/release')->assertOk();
        $m = DB::table('pack_slots')->where('id', 'slot_M')->first();
        $this->assertSame(['available', null, null], [$m->status, $m->holder_name, $m->holder_phone]);
    }

    #[Test]
    public function a_taken_size_is_held_in_the_next_run_which_the_series_opens_by_itself(): void
    {
        $next = fn (string $size, array $who) => $this->postJson("/api/store/series/GOWN1/slots/slot_$size/next", $who);
        $chipo = ['name' => 'Chipo Dube', 'phone' => '0774000003', 'email' => 'chipo@guest.test'];
        $tari = ['name' => 'Tari Zulu', 'phone' => '0775000004', 'email' => 'tari@guest.test'];

        // An open size is taken where it is; "next run" is only for one that is gone.
        $next('S', $chipo)->assertStatus(409)->assertJsonPath('needs', 'here');
        $this->hold('S')->assertOk();
        $this->assertTrue($this->page()['campaign']['next_run']);

        // Nothing is opened for a request that could not hold anyway.
        $this->flushSession();
        $next('S', [])->assertStatus(422)->assertJsonPath('needs', 'contact');
        $this->assertSame(1, DB::table('pack_campaigns')->count());

        // Chipo wants S too: run 2 opens by itself — same piece, sizes and price — and S is hers there.
        $r = $next('S', $chipo)->assertOk()->json();
        $this->assertSame(2, $r['run_no']);
        $run2 = DB::table('pack_campaigns')->where('public_code', $r['code'])->first();
        $this->assertSame(['camp_1', 'open', 'def_1', null], [$run2->run_of, $run2->status, $run2->pack_definition_id, $run2->approved_at]);
        $this->assertSame(['M' => 'available', 'S' => 'reserved'], DB::table('pack_slots')->where('pack_campaign_id', $run2->id)->orderBy('size_label')->pluck('status', 'size_label')->all());
        $this->assertSame('Chipo Dube', DB::table('pack_slots')->where('pack_campaign_id', $run2->id)->where('size_label', 'S')->value('holder_name'));

        // Someone who wants M and finds it taken in run 1 is put in run 2 — the earliest run with M free — not a third.
        $this->flushSession();
        $this->hold('M', $tari)->assertOk();                                   // run 1 is now complete
        $this->flushSession();
        $again = $next('M', ['name' => 'Farai Moyo', 'phone' => '0776000005', 'email' => 'farai@guest.test'])->assertOk()->json();
        $this->assertSame([$r['code'], 2], [$again['code'], $again['run_no']]);
        $this->assertSame(2, DB::table('pack_campaigns')->count());

        // Run 2 is now complete too, so the next asker opens run 3. Each run is its own series to confirm and approve.
        $this->flushSession();
        $third = $next('S', ['name' => 'Nyasha Phiri', 'phone' => '0777000006', 'email' => 'nyasha@guest.test'])->assertOk()->json();
        $this->assertSame(3, $third['run_no']);
        $this->assertSame(2, DB::table('pack_campaigns')->whereNotNull('ready_at')->count());     // runs 1 and 2 each wait for the supplier's yes

        // The line for size S: three people, one in each run. Run 1's page shows its holder as number 1 with two behind,
        // and tells a newcomer they would be number 4; the third person was told they are number 3.
        $s = collect($this->page()['slots'])->firstWhere('size_label', 'S');
        $this->assertSame(['place' => 1, 'behind' => 2, 'total' => 3, 'next' => 4], $s['line']);
        $this->assertSame(3, $third['place']);
        $mine = collect($this->getJson('/api/store/series/' . $third['code'])->json('slots'))->firstWhere('size_label', 'S');
        $this->assertSame([true, 3, 0], [$mine['is_mine'], $mine['line']['place'], $mine['line']['behind']]);
        // M is taken in runs 1 and 2 and free in run 3: the next person for M is number 3 — and no run 4 is needed.
        $this->assertSame(3, collect($this->page()['slots'])->firstWhere('size_label', 'M')['line']['next']);

        // Browsing still shows ONE card for the piece — the one with a size to take — and the page links its runs.
        $cards = $this->getJson('/api/store/series')->assertOk()->json('packs');
        $this->assertCount(1, $cards);
        $this->assertSame([$third['code'], 3], [$cards[0]['public_code'], $cards[0]['runs']]);
        $this->assertSame([2, 3], array_column($this->page()['campaign']['sibling_runs'], 'run_no'));
        $this->assertSame([], $this->page()['campaign']['other_runs']);
    }

    #[Test]
    public function luxe_is_told_where_this_persons_own_sizes_stand_and_nobody_elses(): void
    {
        $this->hold('S')->assertOk();
        $mine = SeriesHolds::describeFor(null, '263772000001');
        $this->assertCount(1, $mine);
        $this->assertStringContainsString('size S in Silk Gown', $mine[0]);
        $this->assertStringContainsString('Nothing to pay yet', $mine[0]);
        $this->assertSame([], SeriesHolds::describeFor(null, '263779999999'));
        $this->assertSame([], SeriesHolds::describeFor('cust_1', null));

        $this->hold('M', ['name' => 'Chipo Dube', 'phone' => '0774000003', 'email' => 'chipo@guest.test'])->assertOk();
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/approve')->assertOk();
        $this->assertStringContainsString('CONFIRMED: they can pay now', SeriesHolds::describeFor(null, '263772000001')[0]);

        // What she knows about the shop says the rule, from the constants the code keeps.
        $facts = \App\Services\AI\ShopKnowledge::block();
        $this->assertStringContainsString('HOLD FIRST, PAY LAST', $facts);
        $this->assertStringContainsString(SeriesHolds::PAY_HOURS . ' hours', $facts);
    }

    #[Test]
    public function a_signed_in_account_is_asked_only_for_a_missing_phone_and_it_is_kept_on_the_profile(): void
    {
        // A phone on the account: one tap, nothing typed.
        $this->actingAs(Customer::find('cust_1'), 'customer');
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/reserve', [])->assertOk();
        $s = DB::table('pack_slots')->where('id', 'slot_S')->first();
        $this->assertSame(['reserved', 'cust_1', 'Tari Ncube', 'tari@account.test', '0773000002'], [$s->status, $s->customer_id, $s->holder_name, $s->holder_email, $s->holder_phone]);

        // None on the account: asked for it, once — it is saved to the profile and the next size is one tap.
        DB::table('customers')->where('id', 'cust_1')->update(['phone' => null]);
        Auth::forgetGuards();
        $this->actingAs(Customer::find('cust_1'), 'customer');
        $this->postJson('/api/store/series/GOWN1/slots/slot_M/reserve', [])->assertStatus(422)->assertJsonPath('needs', 'contact');
        $this->postJson('/api/store/series/GOWN1/slots/slot_M/reserve', ['phone' => '077 555 1234'])->assertOk();
        $this->assertSame('077 555 1234', DB::table('customers')->where('id', 'cust_1')->value('phone'));
        $this->assertSame('077 555 1234', DB::table('pack_slots')->where('id', 'slot_M')->value('holder_phone'));
        Auth::forgetGuards();
        $this->actingAs(Customer::find('cust_1'), 'customer');   // the next request reads the account afresh
        $this->assertSame('077 555 1234', $this->page()['me']['phone']);
    }

    #[Test]
    public function a_holder_can_ask_to_be_told_on_whatsapp_and_is_reminded_once_before_their_time_runs_out(): void
    {
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1']);
        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent) {
            if (str_contains($request->url(), 'message_templates')) return \Illuminate\Support\Facades\Http::response(['data' => []]);   // no card templates yet
            $sent[] = $request->data();

            return \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.' . count($sent)]]]);
        });

        // Nobody holding a size can switch anything on, and the page offers nothing.
        $this->assertNull($this->page()['campaign']['my_whatsapp']);
        $this->postJson('/api/store/series/GOWN1/whatsapp', ['on' => true])->assertStatus(403);

        // Holding, not asked for yet: off. One tap turns it on — the number is the one on the size, never sent by the browser.
        $this->hold('S')->assertOk();
        $this->hold('M')->assertOk();
        $this->assertFalse($this->page()['campaign']['my_whatsapp']);
        $this->postJson('/api/store/series/GOWN1/whatsapp', ['on' => true])->assertOk()->assertJsonPath('my_whatsapp', true);
        $this->assertNotNull(DB::table('whatsapp_contacts')->where('phone', '263772000001')->value('opted_in_at'));
        $this->assertStringNotContainsString('772000001', json_encode($this->page()));

        // Approved: told to pay by the template (they never wrote to us, so no free window).
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/approve')->assertOk();
        $this->assertSame('series_ready', collect($sent)->last()['template']['name'] ?? null);

        // Not yet in the last hours: no reminder. Then one, once — the bell's email and WhatsApp.
        $this->travel(SeriesHolds::PAY_HOURS - SeriesHolds::REMIND_HOURS - 2)->hours();
        $this->assertSame(0, SeriesHolds::remind());
        $this->travel(4)->hours();
        $this->assertSame(1, SeriesHolds::remind());
        $this->assertSame(0, SeriesHolds::remind());
        $this->assertSame('series_reminder', collect($sent)->last()['template']['name'] ?? null);
        Mail::assertSent(SeriesReadyMail::class, fn ($m) => str_starts_with((string) $m->subjectLine, 'Reminder: pay for your size') && $m->action === 'Pay for my size');

        // Switched off: the series closing is still emailed, but not sent on WhatsApp.
        Auth::forgetGuards();
        $this->postJson('/api/store/series/GOWN1/whatsapp', ['on' => false])->assertOk()->assertJsonPath('my_whatsapp', false);
        $before = count($sent);
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/cancel')->assertOk();
        $this->assertCount($before, $sent);

        // Someone who sent STOP can't be switched back on from the site.
        DB::table('whatsapp_contacts')->where('phone', '263772000001')->update(['opted_out_at' => now()]);
        $this->assertNull(SeriesHolds::updates([(object) ['holder_phone' => '0772000001']]));
    }

    #[Test]
    public function a_holder_who_asked_is_told_on_whatsapp_when_the_series_closes(): void
    {
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1']);
        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent) {
            if (str_contains($request->url(), 'message_templates')) return \Illuminate\Support\Facades\Http::response(['data' => []]);   // no card templates yet
            $sent[] = $request->data();

            return \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.' . count($sent)]]]);
        });
        $this->hold('S', self::RUDO + ['whatsapp_updates' => true])->assertOk();
        $this->assertTrue($this->page()['campaign']['my_whatsapp']);
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/cancel')->assertOk();
        $last = collect($sent)->last();
        $this->assertSame('series_closed', $last['template']['name'] ?? null);
        $this->assertStringContainsString('not paid anything', json_encode($last));
    }

    #[Test]
    public function a_holder_who_asked_is_told_their_size_is_held_and_each_time_another_is_taken(): void
    {
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1']);
        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent) {
            if (str_contains($request->url(), 'message_templates')) return \Illuminate\Support\Facades\Http::response(['data' => []]);   // no card templates yet
            $sent[] = $request->data();

            return \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.' . count($sent)]]]);
        });
        $names = function () use (&$sent) { return collect($sent)->map(fn ($m) => [$m['to'], $m['template']['name'] ?? $m['type']])->all(); };

        // Rudo holds S with the tick: told it is hers, once, with her own link.
        $this->hold('S', self::RUDO + ['whatsapp_updates' => true])->assertOk();
        $this->assertSame([['263772000001', 'series_held']], $names());
        $this->assertStringContainsString('?hold=', json_encode($sent[0]));

        // Someone else takes M without the tick: Rudo hears where it stands — never who — and they hear nothing.
        $this->flushSession();
        $this->hold('M', ['name' => 'Tendai Zulu', 'phone' => '0773000009', 'email' => 'tendai@guest.test'])->assertOk();
        $this->assertSame([['263772000001', 'series_held'], ['263772000001', 'series_progress']], $names());
        $last = json_encode($sent[1]);
        $this->assertStringContainsString('all 2 sizes are now taken', $last);
        foreach (['Tendai', 'Zulu', '773000009'] as $private) $this->assertStringNotContainsString($private, $last);

        // Told once each: nothing is repeated however often it is asked.
        $this->assertFalse(SeriesHolds::tellHeld('slot_S'));
        $this->assertSame(0, SeriesHolds::tellProgress('slot_M'));
        $this->assertCount(2, $sent);
    }

    #[Test]
    public function with_an_approved_card_template_the_news_goes_as_a_photo_the_words_and_a_button(): void
    {
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1', 'services.whatsapp.account_id' => 'waba', 'app.url' => 'https://blessluxe.com']);
        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent) {
            // Meta's list of templates: the held card is approved, the progress card is still being reviewed.
            if (str_contains($request->url(), 'message_templates')) {
                $card = fn (string $name, string $status) => ['name' => $name, 'language' => 'en', 'status' => $status, 'category' => 'UTILITY', 'components' => [
                    ['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Hi {{1}}, size {{3}} in {{2}} is yours. Sizes now: {{4}}'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'See my size', 'url' => 'https://blessluxe.com/shop/series/{{1}}']]]]];

                return \Illuminate\Support\Facades\Http::response(['data' => [$card('series_held_card_2', 'APPROVED'), $card('series_progress_card', 'PENDING')]]);
            }
            $sent[] = $request->data();

            return \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.' . count($sent)]]]);
        });

        $this->hold('S', self::RUDO + ['whatsapp_updates' => true])->assertOk();
        $t = $sent[0]['template'];
        $this->assertSame('series_held_card_2', $t['name']);   // a remade card: the old name is blocked at Meta
        $this->assertSame('https://blessluxe.com/api/store/series/GOWN1/card.jpg', $t['components'][0]['parameters'][0]['image']['link']);
        $this->assertSame(['Rudo', 'Silk Gown', 'S', 'S 🟡 held RM · M 🟢 open'], array_column($t['components'][1]['parameters'], 'text'));
        $this->assertSame('url', $t['components'][2]['sub_type']);
        $this->assertStringStartsWith('GOWN1?hold=', $t['components'][2]['parameters'][0]['text']);

        // A card still under review is not used: the plain template goes, with its own blanks.
        $this->flushSession();
        $this->hold('M', ['name' => 'Tendai Zulu', 'phone' => '0773000009', 'email' => 'tendai@guest.test'])->assertOk();
        $this->assertSame('series_progress', $sent[1]['template']['name']);
        $this->assertCount(1, $sent[1]['template']['components']);
    }

    #[Test]
    public function the_wishlist_lists_the_sizes_a_person_holds_and_nobody_elses(): void
    {
        Mail::fake();
        $this->getJson('/api/store/series/mine')->assertOk()->assertJsonPath('count', 0);

        // A guest holds S: it is on their list, with where it stands and nothing about who they are.
        $this->hold('S')->assertOk();
        $mine = $this->getJson('/api/store/series/mine')->assertOk()->assertJsonPath('count', 1);
        $this->assertSame(['GOWN1', 'S', 'holding', 1, 2], [$mine->json('sizes.0.code'), $mine->json('sizes.0.size'), $mine->json('sizes.0.state'), $mine->json('sizes.0.taken'), $mine->json('sizes.0.total')]);
        $this->assertNull($mine->json('sizes.0.pay_by'));
        foreach (['Rudo', '0772', 'guest.test', 'pay_token', 'holder_'] as $private) $this->assertStringNotContainsString($private, $mine->getContent());
        $this->getJson('/api/store/series/mine?count=1')->assertOk()->assertExactJson(['count' => 1]);

        // Another person sees only their own.
        Auth::forgetGuards();
        $this->flushSession();
        $this->getJson('/api/store/series/mine')->assertOk()->assertJsonPath('count', 0);
        $this->actingAs(Customer::find('cust_1'), 'customer')->postJson('/api/store/series/GOWN1/slots/slot_M/reserve')->assertOk();
        $this->getJson('/api/store/series/mine')->assertOk()->assertJsonPath('count', 1)->assertJsonPath('sizes.0.size', 'M')->assertJsonPath('sizes.0.state', 'checking');

        // Approved: it says pay, and by when.
        $this->staff()->postJson('/api/admin/series/campaigns/camp_1/approve')->assertOk();
        Auth::forgetGuards();
        $paying = $this->actingAs(Customer::find('cust_1'), 'customer')->getJson('/api/store/series/mine')->assertOk()->assertJsonPath('sizes.0.state', 'pay');
        $this->assertNotNull($paying->json('sizes.0.pay_by'));
    }
}
