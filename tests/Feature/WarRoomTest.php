<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WarRoom\WarRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The War Room: the owner's AI staff. Closed until opened, never past the
 * month's cap, every paid answer counted against the member who gave it, a
 * dismissed member never asked — and nobody in it can do anything to the shop.
 */
class WarRoomTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** The text model's answers, in the order they'll be asked for (a string is said as it is, an array as JSON). */
    private array $answers = [];
    private array $refuse = [];
    private bool $faked = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'services.google_ai.key' => 'k', 'services.fal.key' => 'fal-k', 'services.meta_social.token' => null, 'services.meta_social.page_id' => null]);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        WarRoom::$pictureWait = 0;
    }

    /** One callback on purpose: Laravel calls every stub for each request. */
    private function fakeAi(array $answers, array $refuse = []): void
    {
        $this->answers = $answers;
        $this->refuse = $refuse;
        // Registered ONCE: a second stub would also be called for every request and eat an answer.
        if ($this->faked) return;
        $this->faked = true;
        Http::fake(function (Sent $request) {
            if (str_contains($request->url(), 'queue.fal.run')) {
                if ($request->method() === 'POST') return Http::response(['request_id' => 'fal_1', 'status_url' => 'https://queue.fal.run/x/requests/fal_1/status', 'response_url' => 'https://queue.fal.run/x/requests/fal_1']);

                return Http::response(str_ends_with($request->url(), '/status') ? ['status' => 'COMPLETED'] : ['images' => [['url' => 'https://v3.fal.media/files/banner.png']]]);
            }
            if (str_contains($request->url(), 'fal.media')) return Http::response(base64_decode(self::PNG));
            if (str_contains($request->url(), 'oauth2.googleapis.com/revoke')) return Http::response([]);
            if (str_contains($request->url(), 'oauth2.googleapis.com')) return Http::response(['access_token' => 'ya29.test', 'refresh_token' => 'rt.test', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/analytics.readonly']);
            if (str_contains($request->url(), 'analyticsadmin.googleapis.com')) return Http::response(['accountSummaries' => [['propertySummaries' => [['property' => 'properties/111', 'displayName' => 'Something else'], ['property' => 'properties/987654', 'displayName' => 'BLESSLUXE']]]]]);
            if (str_contains($request->url(), 'analyticsdata.googleapis.com')) {
                $row = fn (array $d, array $m) => ['dimensionValues' => array_map(fn ($v) => ['value' => $v], $d), 'metricValues' => array_map(fn ($v) => ['value' => (string) $v], $m)];
                $first = (string) data_get($request->data(), 'requests.0.dimensions.0.name');

                return Http::response(['reports' => $first === 'eventName'
                    ? [['rows' => [$row(['add_to_cart'], [5]), $row(['begin_checkout'], [2])]], ['rows' => [$row(['Zimbabwe'], [30])]]]
                    : [['rows' => [$row([], [40, 31, 25, 0.5, 42, 120])]], ['rows' => [$row([], [90, 70, 60, 0.4, 38, 260])]], ['rows' => [$row(['Organic Social'], [22])]], ['rows' => [$row(['mobile'], [80, 0.4])]], ['rows' => [$row(['/shop/series'], [70, 0.5])]]]]);
            }
            if (str_contains($request->url(), 'flash-image')) {
                return Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => self::PNG]]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 1120]]);
            }
            foreach ($this->refuse as $model) {
                if (str_contains($request->url(), "/{$model}:")) return Http::response(['error' => ['message' => 'model is not found']], 404);
            }
            $next = array_shift($this->answers) ?? 'Noted.';

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => is_string($next) ? $next : json_encode($next)]]]]], 'usageMetadata' => ['promptTokenCount' => 1_000_000, 'candidatesTokenCount' => 0]]);
        });
    }

    private function owner(): static
    {
        return $this->actingAs(User::factory()->create(), 'web');
    }

    private function open(array $more = []): void
    {
        WarRoom::setConfig(['enabled' => true] + $more);
        WarRoom::seed();
    }

    private function id(string $key): string
    {
        return (string) DB::table('war_room_staff')->where('key', $key)->value('id');
    }

    private function textCalls(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => str_contains($r->url(), ':generateContent') && ! str_contains($r->url(), 'flash-image'))->values()->all();
    }

    private function proposal(array $more = []): array
    {
        return ['nothing' => false, 'title' => 'Feature six series', 'summary' => 'Put six small series in front.', 'why' => 'No series has a paid size.', 'steps' => ['Pick six at /admin/series', 'Share one on WhatsApp'], 'cost' => 'nothing but time', 'measure' => 'Series filled per week'] + $more;
    }

    #[Test]
    public function it_ships_closed_with_the_whole_company_on_the_roster_and_closed_means_nothing_is_asked(): void
    {
        $this->fakeAi([]);
        $state = $this->owner()->getJson('/api/admin/war-room')->assertOk()->json();

        $this->assertFalse($state['settings']['enabled']);
        $titles = implode(' | ', array_column($state['staff'], 'title'));
        foreach (['Chief of Staff', 'Chief Marketing Officer', 'Public Relations', 'Accountant', 'Customer Care', 'Order Desk', 'Delivery', 'Creative Director'] as $role) $this->assertStringContainsString($role, $titles);
        $this->assertSame(0.0, (float) $state['staff'][0]['salary']);

        $this->postJson('/api/admin/war-room/say', ['body' => 'Hello everyone'])->assertStatus(422);
        $this->postJson('/api/admin/war-room/staff/' . $this->id('cmo') . '/propose', ['topic' => 'x'])->assertStatus(422);
        $this->assertSame(['ran' => false, 'reason' => 'switched off'], WarRoom::daily());
        Http::assertNothingSent();
    }

    #[Test]
    public function a_private_word_is_answered_on_the_members_own_model_from_the_shops_figures_and_is_their_salary(): void
    {
        $this->open();
        $this->fakeAi(['We have no paid orders yet. Start with one series.']);
        $cmo = $this->id('cmo');

        $said = $this->owner()->postJson('/api/admin/war-room/say', ['body' => 'Where do we start?', 'staff' => $cmo])->assertOk()->json();
        $this->assertSame([$cmo], $said['to_answer']);
        $this->assertCount(0, $this->textCalls(), 'Storing the owner\'s words costs nothing.');

        $a = $this->postJson('/api/admin/war-room/answer', ['staff_id' => $cmo, 'staff' => $cmo])->assertOk()->json();
        $this->assertSame('We have no paid orders yet. Start with one series.', $a['message']['body']);

        $call = $this->textCalls()[0];
        $this->assertStringContainsString('/gemini-4-hydrogen:', $call->url());
        $sent = json_encode($call->data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Nomsa Dube', $sent);
        $this->assertStringContainsString('Last 30 days: 0 paid orders', $sent);
        $this->assertStringContainsString('Where do we start?', $sent);
        $this->assertStringContainsString('THE PLAN TO THE FIRST 100 SALES', $sent, 'Marketing is handed the market brief.');

        // A million tokens in on Gemini 4 Hydrogen is $1.50 — her model's price, not the default model's.
        $staff = collect($this->getJson('/api/admin/war-room')->json('staff'))->keyBy('key');
        $this->assertEqualsWithDelta(1.50, $staff['cmo']['salary'], 0.001);
        $this->assertSame(0.0, (float) $staff['finance']['salary']);
        $this->assertSame(['staff' => $cmo], json_decode(DB::table('ai_usage_logs')->where('surface', 'war_room')->value('meta'), true));
    }

    #[Test]
    public function in_the_meeting_a_name_chooses_who_answers_everyone_means_everyone_and_otherwise_the_chair_decides(): void
    {
        $this->open();
        $this->fakeAi([]);
        $this->assertSame([$this->id('finance')], WarRoom::route('room', 'Ruvimbo, what do we owe?'));
        $this->assertCount(8, WarRoom::route('room', 'Everyone: one idea each.'));
        $this->assertCount(0, $this->textCalls());

        // No name: the Chief of Staff picks, on the cheap model, and an id they invent is dropped.
        $this->fakeAi([['who' => [$this->id('care'), 'someone-else']]]);
        $this->assertSame([$this->id('care')], WarRoom::route('room', 'People are waiting on WhatsApp.'));
        $this->assertStringContainsString('/gemini-3.5-flash-lite:', $this->textCalls()[0]->url());
    }

    #[Test]
    public function a_dismissed_member_is_never_asked_and_can_be_hired_back_and_the_owner_can_hire_a_role_of_their_own(): void
    {
        $this->open();
        $this->fakeAi([]);
        $pr = $this->id('pr');

        $this->owner()->putJson("/api/admin/war-room/staff/{$pr}", ['status' => 'fired'])->assertOk();
        $this->postJson('/api/admin/war-room/answer', ['staff_id' => $pr])->assertStatus(422)->assertJsonFragment(['message' => 'Thandiwe Sibanda no longer works here. Hire them back to ask them.']);
        $this->assertNotContains($pr, WarRoom::toSit());
        Http::assertNothingSent();
        WarRoom::seed();
        $this->assertSame('fired', DB::table('war_room_staff')->where('id', $pr)->value('status'), 'Seeding again never brings back someone dismissed.');

        $this->putJson("/api/admin/war-room/staff/{$pr}", ['status' => 'active'])->assertOk();
        $this->assertContains($pr, WarRoom::toSit());

        $state = $this->postJson('/api/admin/war-room/staff', ['name' => 'Rudo Hove', 'title' => 'Wedding Season Planner', 'department' => 'sales', 'model' => 'gemini-3.8-flash', 'desks' => ['sales', 'nonsense'], 'brief' => 'Plans the wedding season.'])->assertStatus(422)->json();
        $this->assertArrayHasKey('errors', $state, 'A desk that does not exist is refused.');
        $state = $this->postJson('/api/admin/war-room/staff', ['name' => 'Rudo Hove', 'title' => 'Wedding Season Planner', 'department' => 'sales', 'model' => 'gemini-3.8-flash', 'desks' => ['sales'], 'brief' => 'Plans the wedding season.'])->assertOk()->json();
        $rudo = collect($state['staff'])->firstWhere('name', 'Rudo Hove');
        $this->assertSame('Gemini 3.8 Flash', $rudo['model_name']);
        $this->assertSame(['sales'], $rudo['desks']);
    }

    #[Test]
    public function a_proposal_can_be_asked_for_accepted_ticked_off_and_a_turned_down_one_teaches_its_author(): void
    {
        $this->open();
        $this->fakeAi([$this->proposal(), $this->proposal(['title' => 'Seed the first ten buyers'])]);
        $cmo = $this->id('cmo');

        $p = $this->owner()->postJson("/api/admin/war-room/staff/{$cmo}/propose", ['topic' => 'How do we fill a series?'])->assertOk()->json('message');
        $this->assertSame('Feature six series', $p['proposal']['title']);
        $this->assertSame('new', $p['status']);
        $this->assertSame(1, $this->getJson('/api/admin/war-room')->json('new_proposals'));

        $this->postJson("/api/admin/war-room/proposals/{$p['id']}/decide", ['status' => 'declined', 'note' => 'Too slow — I want sales this week.'])->assertOk();
        $this->postJson("/api/admin/war-room/staff/{$cmo}/propose", ['topic' => 'Something faster'])->assertOk();
        $sent = json_encode($this->textCalls()[1]->data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Feature six series', $sent);
        $this->assertStringContainsString('Too slow — I want sales this week.', $sent);

        $this->postJson("/api/admin/war-room/proposals/{$p['id']}/decide", ['status' => 'accepted'])->assertOk();
        $t = $this->postJson("/api/admin/war-room/proposals/{$p['id']}/tick", ['step' => 1, 'done' => true])->assertOk()->json('message');
        $this->assertSame([1], $t['steps_done']);
        $list = $this->getJson('/api/admin/war-room/proposals?status=accepted')->assertOk()->json();
        $this->assertCount(1, $list['proposals']);
        $this->assertSame(['accepted' => 1, 'new' => 1], collect($list['counts'])->sortKeys()->all());
    }

    #[Test]
    public function the_designers_attach_a_picture_each_on_their_own_engine_and_a_wide_one_can_be_kept_for_the_website(): void
    {
        $this->open();
        $brief = ['image_brief' => 'A woman in a cream suit on a Harare rooftop at dusk, space on the left.', 'shape' => 'wide'];
        $this->fakeAi([$this->proposal($brief), $this->proposal($brief + ['title' => 'December banner'])]);

        // Google's engine answers inside the call.
        $a = $this->owner()->postJson('/api/admin/war-room/staff/' . $this->id('creative') . '/propose', ['topic' => 'A campaign picture'])->assertOk()->json('message');
        $a = $this->postJson("/api/admin/war-room/proposals/{$a['id']}/picture")->assertOk()->json('message');
        $this->assertSame('ready', $a['image_status']);
        $this->assertStringContainsString('ai/war-room/', $a['image_url']);

        // Seedream's is queued at fal: started, then collected when asked after.
        $b = $this->postJson('/api/admin/war-room/staff/' . $this->id('designer') . '/propose', ['topic' => 'A December banner'])->assertOk()->json('message');
        $b = $this->postJson("/api/admin/war-room/proposals/{$b['id']}/picture")->assertOk()->json('message');
        $this->assertSame('ready', $b['image_status']);
        $fal = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => $r->method() === 'POST' && str_contains($r->url(), 'queue.fal.run'));
        $this->assertStringContainsString('fal-ai/bytedance/seedream/v4.5/text-to-image', $fal->url());
        $this->assertSame(['width' => 2560, 'height' => 1440], $fal['image_size']);
        $this->assertStringContainsString('Never show a child', $fal['prompt']);
        $this->assertEqualsWithDelta(0.04, (float) DB::table('ai_usage_logs')->where('model', 'seedream-4.5 (fal)')->value('cost'), 0.0001);

        // Kept: a COPY in the site's picture library, once.
        $this->postJson("/api/admin/war-room/proposals/{$a['id']}/keep")->assertOk();
        $this->postJson("/api/admin/war-room/proposals/{$a['id']}/keep")->assertOk();
        $this->assertSame(1, DB::table('site_pictures')->count());
        $this->assertNotSame($a['image_url'], DB::table('site_pictures')->value('url'));

        // Someone who doesn't make pictures can't be made to.
        $this->fakeAi([$this->proposal()]);
        $c = $this->postJson('/api/admin/war-room/staff/' . $this->id('cmo') . '/propose', ['topic' => 'x'])->json('message');
        $this->postJson("/api/admin/war-room/proposals/{$c['id']}/picture", ['brief' => 'A banner'])->assertStatus(422);
    }

    #[Test]
    public function the_morning_sitting_happens_once_a_day_leaves_proposals_a_briefing_and_one_bell(): void
    {
        $this->open(['pictures' => false]);
        User::factory()->create();
        // Fourteen members sit (everyone but the chair): the first raises something, the rest have nothing; then the briefing.
        // The analyst looks things up first (two calls); dismissed here to keep the count plain.
        WarRoom::setStatus($this->id('intel'), false);
        WarRoom::setStatus($this->id('scout'), false);
        WarRoom::setStatus($this->id('ux'), false);
        WarRoom::setStatus($this->id('product'), false);
        $this->fakeAi(array_merge([$this->proposal()], array_fill(0, 15, ['nothing' => true]), ['Three things: no orders yet. Read Nomsa first. Share one series today.']));

        $r = WarRoom::daily();
        $this->assertSame(['ran' => true, 'proposals' => 1, 'pictures' => 0], $r);
        $this->assertSame(1, DB::table('war_room_messages')->where('kind', 'proposal')->count());
        $this->assertSame(15, DB::table('war_room_messages')->where('kind', 'pass')->count());
        $briefing = DB::table('war_room_messages')->where('kind', 'briefing')->first();
        $this->assertSame($this->id('chief'), $briefing->staff_id);
        $this->assertStringContainsString('Share one series today', $briefing->body);
        $this->assertSame(1, DB::table('notifications')->where('kind', 'war_room')->count());
        $calls = count($this->textCalls());

        $this->assertSame(['ran' => false, 'reason' => 'already sat today'], WarRoom::daily());
        $this->assertSame([], WarRoom::toSit());
        $this->assertCount($calls, $this->textCalls(), 'A second run the same day asks nobody.');

        // The thread hides the "nothing to raise" markers.
        $thread = $this->owner()->getJson('/api/admin/war-room/thread')->assertOk()->json('messages');
        $this->assertSame(['proposal', 'briefing'], array_column($thread, 'kind'));
    }

    #[Test]
    public function the_months_cap_is_a_hard_stop_and_a_refused_model_falls_back_to_the_default_one(): void
    {
        $this->open(['monthly_cap' => 100]);
        $cmo = $this->id('cmo');
        // Google refuses her model: she still answers, on the shop's default model, and the ledger says which.
        $this->fakeAi(['Still here.'], ['gemini-4-hydrogen']);
        $this->owner()->postJson('/api/admin/war-room/answer', ['staff_id' => $cmo, 'staff' => $cmo])->assertOk()->assertJsonPath('message.body', 'Still here.');
        $this->assertSame('gemini-3.5-flash-lite', DB::table('ai_usage_logs')->where('surface', 'war_room')->value('model'));

        // A million tokens in on the default model is 30 cents; the cap is $1.00 — the fourth answer is refused unasked.
        $this->postJson('/api/admin/war-room/answer', ['staff_id' => $cmo, 'staff' => $cmo])->assertOk();
        $this->postJson('/api/admin/war-room/answer', ['staff_id' => $cmo, 'staff' => $cmo])->assertOk();
        $this->postJson('/api/admin/war-room/answer', ['staff_id' => $cmo, 'staff' => $cmo])->assertOk();
        $before = count($this->textCalls());
        $this->postJson('/api/admin/war-room/answer', ['staff_id' => $cmo, 'staff' => $cmo])->assertStatus(402)->assertJsonPath('needs', 'budget');
        $this->assertCount($before, $this->textCalls());
    }

    #[Test]
    public function nobody_in_the_war_room_can_act_on_the_shop(): void
    {
        // They advise. The whole of the War Room's code may read the shop and write its own two tables
        // (plus the ledger, a notification and a copy into the picture library) — never post, message or sell.
        $code = '';
        foreach (glob(app_path('Services/WarRoom/*.php')) as $f) $code .= file_get_contents($f);
        $code .= file_get_contents(app_path('Http/Controllers/Api/Admin/AdminWarRoomController.php'));
        foreach (['Publisher', 'WhatsApp::', 'Messenger::', 'TikTok::', 'YouTube::', 'Mail::', 'PaymentOutcomes', 'OrderRefunds', 'StoreCredit::credit', 'StoreCredit::debit', 'Bees::'] as $never) {
            $this->assertStringNotContainsString($never, $code, "The War Room must not reach {$never}");
        }
        preg_match_all("/DB::table\('([a-z_]+)'\)[^;]*?->(insert|update|delete|updateOrInsert|increment|decrement)\(/s", $code, $m, PREG_SET_ORDER);
        $written = array_values(array_unique(array_column($m, 1)));
        sort($written);
        // war_room_actions is where a member's request to change the shop WAITS; RoomActions (outside this folder) is what runs one, on the owner's yes.
        // war_room_goals is written only from the owner's own form (Goals::save / remove), never by a member.
        $this->assertSame(['settings', 'site_pictures', 'war_room_actions', 'war_room_goals', 'war_room_messages', 'war_room_staff'], $written);

        // And every route is the signed-in admin's.
        $routes = collect(Route::getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'war-room'));
        $this->assertGreaterThan(10, $routes->count());
        foreach ($routes as $r) $this->assertStringStartsWith('api/admin/', $r->uri());
        $this->getJson('/api/admin/war-room')->assertStatus(401);
    }

    #[Test]
    public function the_it_department_reads_the_journey_the_servers_and_the_features_and_says_what_it_cannot_see(): void
    {
        $this->open();
        foreach (['cto', 'ux', 'product', 'sre'] as $key) {
            $this->assertSame('it', DB::table('war_room_staff')->where('key', $key)->value('department'));
        }

        $facts = \App\Services\WarRoom\Desk::facts(['journey', 'analytics', 'tech', 'features']);
        foreach (['## JOURNEY', '## ANALYTICS', '## TECH', '## FEATURES'] as $desk) $this->assertStringContainsString($desk, $facts);
        $this->assertStringNotContainsString('not available right now', $facts);
        $this->assertStringContainsString('payments were started for an order', $facts);
        $this->assertStringContainsString('Laravel Cloud', $facts);
        $this->assertStringContainsString('The Hive', $facts);
        // Analytics isn't connected here: the desk says so instead of leaving the model to guess.
        $this->assertStringContainsString('NOT readable from here yet', $facts);

        // Connected, it reads Google's totals — and a refusal is a sentence, never a failure.
        config(['services.ga4.property' => '123456', 'services.ga4.credentials' => json_encode(['client_email' => 'reader@example.test', 'private_key' => $this->privateKey()])]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->fakeAi([]);
        $seen = \App\Services\Ga4::summary();
        $this->assertStringContainsString('Last 7 days: 40 visits by 31 people (25 new)', $seen);
        $this->assertStringContainsString('Organic Social 22', $seen);
        $this->assertStringContainsString('added to bag 5, started checkout 2, purchase 0', $seen);
    }

    #[Test]
    public function the_owner_connects_analytics_by_signing_in_with_google_and_no_token_reaches_the_page(): void
    {
        $this->open();
        config(['services.youtube.client_id' => 'client', 'services.youtube.client_secret' => 'secret', 'services.ga4.property' => null, 'services.ga4.credentials' => null]);
        $this->fakeAi([]);
        $admin = $this->owner();
        $this->assertFalse($admin->getJson('/api/admin/war-room/analytics')->assertOk()->json('connection.connected'));

        // An answer we never asked for connects nothing.
        $admin->get('/api/admin/war-room/analytics/callback?code=abc&state=guess')->assertRedirect();
        $this->assertFalse(\App\Services\Ga4::configured());

        $to = $admin->get('/api/admin/war-room/analytics/connect')->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('analytics.readonly', urldecode($to));
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $admin->get('/api/admin/war-room/analytics/callback?code=abc&state=' . $q['state'])->assertRedirect();

        $c = $admin->getJson('/api/admin/war-room/analytics')->assertOk()->json('connection');
        $this->assertTrue($c['connected']);
        $this->assertSame('987654', $c['property'], 'The property named BLESSLUXE is the one read.');
        $this->assertStringNotContainsString('rt.test', json_encode($c));
        $this->assertStringNotContainsString('rt.test', (string) DB::table('settings')->where('key', 'war_room.ga4')->value('value'), 'Kept encrypted.');
        $this->assertStringContainsString('Last 7 days: 40 visits', \App\Services\Ga4::summary());

        $this->assertFalse($admin->deleteJson('/api/admin/war-room/analytics')->assertOk()->json('connection.connected'));
    }

    #[Test]
    public function a_members_file_shows_their_work_record_and_six_months_of_pay_and_nobody_elses(): void
    {
        $this->open();
        $cmo = $this->id('cmo');
        $this->fakeAi(['Here is my view.', $this->proposal()]);
        $admin = $this->owner();
        $admin->postJson('/api/admin/war-room/answer', ['staff_id' => $cmo, 'staff' => $cmo])->assertOk();
        $admin->postJson("/api/admin/war-room/staff/{$cmo}/propose", ['topic' => 'The first hundred sales'])->assertOk();

        $r = $admin->getJson("/api/admin/war-room/staff/{$cmo}")->assertOk()->json('record');
        $this->assertCount(6, $r['pay']);
        $this->assertSame(2, end($r['pay'])['calls']);
        $this->assertGreaterThan(0, end($r['pay'])['cost']);
        $this->assertSame(1, $r['proposals']['total']);
        $this->assertSame(1, $r['proposals']['new']);
        $this->assertNull($r['proposals']['taken_up'], 'Nothing has been decided yet.');
        $this->assertSame(1, $r['answers']);
        $this->assertCount(1, $r['recent']);
        $this->assertSame('Here is my view.', $r['last_said']['body']);

        // Someone who has done nothing has an empty file, not hers.
        $other = $admin->getJson('/api/admin/war-room/staff/' . $this->id('finance'))->assertOk()->json('record');
        $this->assertSame(0, $other['proposals']['total']);
        $this->assertSame(0.0, (float) end($other['pay'])['cost']);
        $admin->getJson('/api/admin/war-room/staff/nobody')->assertNotFound();
    }

    private function privateKey(): string
    {
        $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($k, $pem);

        return $pem;
    }

    #[Test]
    public function the_owner_sets_goals_their_progress_is_counted_from_the_records_and_every_member_is_told(): void
    {
        $this->open();
        $this->owner();
        $chief = DB::table('war_room_staff')->where('key', 'chief')->value('id');
        DB::table('orders')->insert(['id' => 'o_1', 'order_number' => 'BL-1', 'email' => 'a@b.test', 'currency_code' => 'usd', 'total' => 9450, 'subtotal' => 9450, 'shipping_total' => 0, 'discount_total' => 0, 'tax_total' => 0, 'status' => 'pending', 'payment_status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->insert(['id' => 'o_2', 'order_number' => 'BL-2', 'email' => 'a@b.test', 'currency_code' => 'usd', 'total' => 5000, 'subtotal' => 5000, 'shipping_total' => 0, 'discount_total' => 0, 'tax_total' => 0, 'status' => 'refunded', 'payment_status' => 'refunded', 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson('/api/admin/war-room/goals', ['title' => 'Reach 100 paid orders', 'metric' => 'paid_orders', 'starts_on' => now()->subDay()->toDateString()])->assertStatus(422);
        $goals = $this->postJson('/api/admin/war-room/goals', ['title' => 'Reach 100 paid orders', 'why' => 'Proof the shop works.', 'metric' => 'paid_orders', 'target' => 100,
            'starts_on' => now()->subDays(10)->toDateString(), 'due_on' => now()->addDays(10)->toDateString(), 'lead_staff_id' => $chief])->assertOk()->json('goals');
        $this->assertSame(['G1', 1, 100, 1, 'behind', $chief], [$goals[0]['ref'], $goals[0]['value'], $goals[0]['target'], $goals[0]['pct'], $goals[0]['pace'], $goals[0]['lead_staff_id']]);
        $this->postJson('/api/admin/war-room/goals', ['title' => 'Sales of $1,000', 'metric' => 'revenue', 'target' => 1000, 'starts_on' => now()->subDay()->toDateString()])->assertOk()->assertJsonPath('goals.1.value', 94);

        // Every member hears the goals with the counted figures; the lead hears it is theirs.
        $prompt = \App\Services\WarRoom\WarRoom::persona(\App\Services\WarRoom\WarRoom::member($chief));
        $this->assertStringContainsString('G1 — Reach 100 paid orders. Paid orders since', $prompt);
        $this->assertStringContainsString('1 orders of 100 orders (1%)', $prompt);
        $this->assertStringContainsString('You LEAD G1', $prompt);
        $this->assertSame($goals[0]['id'], \App\Services\WarRoom\Goals::idOf('G1'));
        $this->assertNull(\App\Services\WarRoom\Goals::idOf('G9'));

        // Done goals leave the members' instructions; the state carries them for the page.
        $this->putJson('/api/admin/war-room/goals/' . $goals[0]['id'], ['status' => 'done'])->assertOk()->assertJsonPath('goals.1.status', 'done');
        $this->assertStringNotContainsString('Reach 100 paid orders', \App\Services\WarRoom\WarRoom::persona(\App\Services\WarRoom\WarRoom::member($chief)));
        $this->getJson('/api/admin/war-room')->assertOk()->assertJsonCount(2, 'goals');
    }
}
