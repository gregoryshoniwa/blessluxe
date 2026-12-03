<?php

namespace Tests\Feature;

use App\Models\ContentItem;
use App\Models\User;
use App\Services\Agents\Agents;
use App\Services\Agents\Writer;
use App\Services\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The marketing agents: off until switched on, never past the month's cap,
 * only ever about things the shop really sells at the price it really charges,
 * and nothing leaves the building without a person.
 */
class AgentsTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** The text model's answers, in the order they'll be asked for. */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'app.url' => 'https://shop.test', 'services.google_ai.key' => 'k']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
    }

    private function fakeAi(array $answers): void
    {
        $this->answers = $answers;
        // One callback on purpose: Laravel calls EVERY stub for each request, so a
        // second stateful stub would hand a text answer to the image call.
        Http::fake(function (Sent $request) {
            if (str_contains($request->url(), 'flash-image')) {
                return Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => self::PNG]]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 1290]]);
            }
            $next = array_shift($this->answers) ?? [];

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($next)]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 300]]);
        });
    }

    private function piece(string $n, int $cents = 9000, array $extra = [], string $heading = 'Women'): void
    {
        $photo = Media::put('products', 'png', base64_decode(self::PNG));
        DB::table('products')->insert(['id' => "prod_$n", 'title' => "Piece $n", 'handle' => "piece-$n", 'status' => 'published', 'thumbnail' => $photo,
            'description' => 'A long linen dress.', 'created_at' => now(), 'updated_at' => now()] + $extra);
        DB::table('product_variants')->insert(['id' => "var_$n", 'product_id' => "prod_$n", 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => "vp_$n", 'variant_id' => "var_$n", 'currency_code' => 'usd', 'amount' => $cents, 'created_at' => now()]);
        $h = strtolower($heading);
        DB::table('headings')->insertOrIgnore(['id' => "h_$h", 'name' => $heading, 'handle' => $h, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insertOrIgnore(['id' => "c_$h", 'heading_id' => "h_$h", 'name' => 'Dresses', 'handle' => "$h-dresses", 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_catalogue_map')->insert(['product_id' => "prod_$n", 'catalogue_id' => "c_$h"]);
    }

    private function words(string $caption = 'A dress for slow Sundays. $90.00.'): array
    {
        return ['caption' => $caption, 'facebook' => 'For slow Sundays.', 'tiktok' => 'Slow Sundays.', 'whatsapp' => 'New in.', 'hashtags' => ['Harare Fashion', '#BLESSLUXE'], 'image_brief' => 'A garden at dusk.'];
    }

    private function textCalls(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => ! str_contains($r->url(), 'flash-image'))->values()->all();
    }

    private function staff(): static
    {
        return $this->actingAs(User::factory()->create(), 'web');
    }

    #[Test]
    public function they_ship_switched_off_and_off_means_nothing_runs_and_nothing_is_spent(): void
    {
        $this->piece('1');
        Http::fake();

        $this->assertFalse(Agents::settings()['enabled']);
        $this->assertSame(['ran' => false, 'reason' => 'switched off'], Agents::daily());
        $this->staff()->postJson('/api/admin/agents/run')->assertStatus(422);
        $this->artisan('agents:run')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, ContentItem::count());
    }

    #[Test]
    public function the_director_can_only_choose_what_the_shop_listed_and_gaps_are_filled_by_the_numbers(): void
    {
        $this->piece('1');
        $this->piece('2', 9000, ['purchases_count' => 9]);
        Agents::setConfig(['enabled' => true]);
        // p9 doesn't exist; an id it made up is not a reference at all.
        $this->fakeAi([['posts' => [['ref' => 'p9', 'angle' => 'x'], ['ref' => 'prod_1', 'angle' => 'x'], ['ref' => 'P1', 'angle' => 'Sunday lunch.', 'why' => 'New.']]]]);

        $plan = Agents::plan('manual', null, 2);

        $this->assertCount(2, $plan['items']);
        $this->assertSame('Sunday lunch.', $plan['items'][0]->angle);
        $this->assertEqualsCanonicalizing(['prod_1', 'prod_2'], array_map(fn ($i) => $i->subject_id, $plan['items']));
        // Neither a price nor an id was shown to it — only our references and the reasons.
        $asked = json_encode($this->textCalls()[0]->data());
        $this->assertStringNotContainsString('prod_1', $asked);
        $this->assertStringNotContainsString('90.00', $asked);
    }

    #[Test]
    public function a_draft_is_written_pictured_and_checked_and_comes_out_ready_to_copy(): void
    {
        $this->piece('1');
        Agents::setConfig(['enabled' => true]);
        $this->fakeAi([['posts' => [['ref' => 'p1', 'angle' => 'Sunday lunch.']]], $this->words('A dress for slow Sundays. $90.00. See https://evil.test #spam'), ['unsupported' => [], 'same_garment' => true]]);

        $item = Agents::produce(Agents::plan('manual', null, 1)['items'][0]);

        $this->assertSame('review', $item->status);
        $this->assertSame([], $item->issues);
        $this->assertTrue($item->image_ai);
        $this->assertTrue(Media::isUnder($item->image_url, 'agents/content'));
        $this->assertSame(['#HarareFashion', '#BLESSLUXE'], $item->hashtags);
        $this->assertEqualsCanonicalizing(Agents::PLATFORMS, array_keys($item->variants));
        // The model's own link and hashtag are gone; ours are put on by code.
        $this->assertStringNotContainsString('evil.test', json_encode($item->variants));
        $this->assertStringNotContainsString('#spam', $item->variants['instagram']);
        $this->assertStringContainsString('shop.test/shop/piece-1', $item->variants['instagram']);
        $this->assertStringContainsString('https://shop.test/shop/piece-1?utm_source=whatsapp&utm_medium=agents&utm_campaign=' . $item->id, $item->variants['whatsapp']);
        // An AI picture is said to be one, and the Guard was shown both pictures.
        $this->assertStringContainsString(Writer::AI_LINE, $item->variants['instagram']);
        $this->assertStringContainsString('inlineData', json_encode($this->textCalls()[2]->data()));
        // Every call is in the ledger under the agents' own name, and the item knows its cost.
        $this->assertSame(4, DB::table('ai_usage_logs')->where('surface', 'agents')->count());
        $this->assertEqualsWithDelta(Agents::spent() - (float) DB::table('agent_runs')->value('cost'), $item->cost, 0.0001);
    }

    #[Test]
    public function the_guard_flags_a_wrong_price_an_empty_promise_and_a_changed_garment(): void
    {
        $this->piece('1');
        Agents::setConfig(['enabled' => true]);
        $this->fakeAi([['posts' => [['ref' => 'p1']]], $this->words('Yours for $85 with free delivery this week.'),
            ['unsupported' => ['made of pure silk'], 'same_garment' => false, 'differences' => 'The sleeves are longer.']]);

        $item = Agents::produce(Agents::plan('manual', null, 1)['items'][0]);

        $this->assertSame('flagged', $item->status);
        $all = implode(' | ', $item->issues);
        $this->assertStringContainsString('Says $85, but the price is $90.00.', $all);
        $this->assertStringContainsString('free delivery', $all);
        $this->assertStringContainsString('pure silk', $all);
        $this->assertStringContainsString('The sleeves are longer.', $all);

        // Staff fix the words: the rule findings clear, a claim that is no longer in the
        // post goes with them, and the finding about the picture stays.
        $this->staff();
        $fixed = array_map(fn ($t) => str_replace(['$85', 'with free delivery '], ['$90.00', ''], $t), $item->variants);
        $r = $this->putJson("/api/admin/agents/items/{$item->id}", ['variants' => $fixed])->assertOk()->json('item');
        $this->assertCount(1, $r['issues']);
        $this->assertStringContainsString('changed the piece', implode(' ', $r['issues']));

        // The price moves after the draft was written: the next save notices.
        DB::table('variant_prices')->update(['amount' => 9500]);
        $r = $this->putJson("/api/admin/agents/items/{$item->id}", ['variants' => $fixed])->json('item');
        $this->assertStringContainsString('Says $90.00, but the price is $95.00.', implode(' ', $r['issues']));
    }

    #[Test]
    public function the_months_cap_is_a_hard_stop(): void
    {
        $this->piece('1');
        Agents::setConfig(['enabled' => true, 'monthly_cap' => 100]);
        DB::table('ai_usage_logs')->insert(['surface' => 'agents', 'kind' => 'image', 'cost' => 0.995, 'created_at' => now()]);
        Http::fake();

        $this->staff()->postJson('/api/admin/agents/run')->assertStatus(422)->assertJsonFragment(['error' => 'The agents have reached this month\'s spending cap. Raise the cap or wait for next month.']);
        Http::assertNothingSent();
        $this->assertSame('out_of_budget', DB::table('agent_runs')->value('status'));

        // Last month's spending doesn't count against this month.
        DB::table('ai_usage_logs')->update(['created_at' => now()->subMonth()]);
        $this->assertEqualsWithDelta(1.0, Agents::left(), 0.0001);
    }

    #[Test]
    public function childrens_pieces_and_pictures_switched_off_use_the_shops_own_photo(): void
    {
        $this->piece('kid', 4000, [], 'Children');
        Agents::setConfig(['enabled' => true]);
        $this->fakeAi([['posts' => [['ref' => 'p1']]], $this->words('For the little ones. $40.00.'), ['unsupported' => []]]);

        $item = Agents::produce(Agents::plan('manual', null, 1)['items'][0]);

        $this->assertFalse($item->image_ai);
        $this->assertSame(DB::table('products')->value('thumbnail'), $item->image_url);
        $this->assertStringNotContainsString(Writer::AI_LINE, $item->variants['instagram']);
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'flash-image'))->count());
    }

    #[Test]
    public function a_person_decides_and_a_turned_down_draft_teaches_the_director(): void
    {
        $this->piece('1');
        $this->piece('2');
        Agents::setConfig(['enabled' => true, 'pictures' => false]);
        $this->fakeAi([['posts' => [['ref' => 'p1']]], $this->words(), ['unsupported' => []], ['posts' => [['ref' => 'p1']]]]);
        $item = Agents::produce(Agents::plan('manual', null, 1)['items'][0]);
        $this->staff();

        // Posted only after approved; nothing skips the person.
        $this->postJson("/api/admin/agents/items/{$item->id}/decide", ['decision' => 'posted'])->assertStatus(422);
        $this->postJson("/api/admin/agents/items/{$item->id}/decide", ['decision' => 'approve'])->assertOk()->assertJsonPath('item.status', 'approved');
        $this->assertSame(1, $this->getJson('/api/admin/agents/items?status=approved')->json('counts.approved'));
        $this->postJson("/api/admin/agents/items/{$item->id}/decide", ['decision' => 'reject', 'reason' => 'Too salesy.'])->assertOk();

        // The same piece rests for a week, and the reason is in the Director's next brief.
        $next = Agents::plan('manual', null, 1);
        $this->assertSame('prod_2', $next['items'][0]->subject_id);
        $this->assertStringContainsString('Too salesy.', json_encode(collect($this->textCalls())->last()->data()));
    }

    #[Test]
    public function the_daily_run_happens_once_a_day_and_records_that_the_scheduler_called(): void
    {
        $this->piece('1');
        $this->piece('2');
        Agents::setConfig(['enabled' => true, 'pictures' => false, 'posts_per_day' => 1]);
        $this->fakeAi([['posts' => [['ref' => 'p1']]], $this->words(), ['unsupported' => []]]);
        $this->assertNull(Agents::lastDaily());

        $this->assertSame(['ran' => true, 'planned' => 1, 'made' => 1], Agents::daily());
        $this->assertSame(['ran' => false, 'reason' => 'already ran today'], Agents::daily());
        $this->assertSame(1, ContentItem::count());
        $this->assertNotNull(Agents::lastDaily());

        $state = $this->staff()->getJson('/api/admin/agents')->assertOk()->json();
        $this->assertFalse($state['daily_overdue']);
        $this->assertSame(1, $state['drafts_this_month']);
    }

    // ─── The Publisher (Facebook + Instagram) ──────────────────────

    /** Meta, as far as the Publisher uses it. Everything it was asked is kept in $this->meta. */
    private array $meta = [];

    /** Which platforms refuse. A property, not a second fake: stubs stack, and the first one registered answers. */
    private array $refuse = [];

    private function fakeMeta(array $refuse = []): void
    {
        config(['services.meta_social.token' => 'sys-token', 'services.meta_social.page_id' => 'PAGE']);
        \Illuminate\Support\Facades\Cache::forget('agents.connections');
        $this->refuse = $refuse;
        Http::fake(function (Sent $r) {
            $refuse = $this->refuse;
            $path = parse_url($r->url(), PHP_URL_PATH);
            $this->meta[] = $r->method() . ' ' . $path;
            $no = fn (string $why) => Http::response(['error' => ['message' => $why]], 400);

            return match (true) {
                $r->method() === 'GET' && str_ends_with($path, '/PAGE') => Http::response(['name' => 'BLESSLUXE', 'access_token' => 'page-token', 'instagram_business_account' => ['id' => 'IG1', 'username' => 'blessluxe']]),
                str_ends_with($path, '/PAGE/photos') => in_array('facebook', $refuse, true) ? $no('Page is restricted') : Http::response(['id' => 'PH1', 'post_id' => 'PAGE_77']),
                str_ends_with($path, '/PAGE_77') => Http::response(['permalink_url' => 'https://facebook.test/p/77']),
                str_ends_with($path, '/IG1/media') => in_array('instagram', $refuse, true) ? $no('Bad image') : Http::response(['id' => 'CONT1']),
                str_ends_with($path, '/CONT1') => Http::response(['status_code' => 'FINISHED']),
                str_ends_with($path, '/IG1/media_publish') => Http::response(['id' => 'MEDIA9']),
                str_ends_with($path, '/MEDIA9') => Http::response(['permalink' => 'https://instagram.test/p/9']),
                default => Http::response([], 404),
            };
        });
    }

    /** An approved draft, as a person left it — no model involved. */
    private function approved(string $n = '1', string $status = 'approved'): ContentItem
    {
        $this->piece($n);
        $link = "https://shop.test/shop/piece-$n";

        return ContentItem::create(['status' => $status, 'subject_type' => 'product', 'subject_id' => "prod_$n", 'product_id' => "prod_$n", 'title' => "Piece $n",
            'caption' => 'Yours for $90.00.', 'link' => $link, 'image_url' => DB::table('products')->where('id', "prod_$n")->value('thumbnail'),
            'facts' => ['price' => '$90.00', 'price_cents' => 9000, 'link' => $link],
            'variants' => ['instagram' => 'Yours for $90.00.', 'facebook' => "Yours for \$90.00.\n\n$link", 'tiktok' => 'New.']]);
    }

    #[Test]
    public function with_no_page_connected_nothing_can_be_posted_and_the_page_says_why(): void
    {
        config(['services.meta_social.token' => null, 'services.meta_social.page_id' => null]);
        Http::fake();
        $item = $this->approved();

        $state = $this->staff()->getJson('/api/admin/agents')->json('connections');
        $this->assertFalse($state['facebook']['connected']);
        $this->assertStringContainsString('FACEBOOK_PAGE_ID', $state['instagram']['error']);
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertStatus(422);
        Http::assertNothingSent();
    }

    #[Test]
    public function an_approved_draft_is_posted_once_to_each_platform_and_then_counts_as_posted(): void
    {
        $this->fakeMeta();
        $item = $this->approved();
        $this->staff();

        $fb = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertOk()->json();
        $this->assertSame('https://facebook.test/p/77', $fb['result']['permalink']);
        $this->assertSame('approved', $fb['item']['status']);                  // Instagram is still to go

        $ig = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram'])->assertOk()->json();
        $this->assertSame('https://instagram.test/p/9', $ig['result']['permalink']);
        $this->assertSame('posted', $ig['item']['status']);
        $this->assertSame(['facebook', 'instagram'], array_keys($ig['item']['posts']));

        // The picture Instagram was told to fetch is a public JPEG of ours (the product photo was a PNG).
        $container = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/IG1/media'));
        $this->assertMatchesRegularExpression('~^https://shop\.test/storage/agents/instagram/.+\.jpg$~', $container->data()['image_url']);
        $this->assertSame('Yours for $90.00.', $container->data()['caption']);

        // Pressed again: the same post is handed back and Meta is not asked a second time.
        $calls = count($this->meta);
        $again = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertOk()->json('result');
        $this->assertSame('https://facebook.test/p/77', $again['permalink']);
        $this->assertSame(0, count(array_filter(array_slice($this->meta, $calls), fn ($c) => str_contains($c, 'photos'))));
        $this->assertSame(1, count(array_filter($this->meta, fn ($c) => $c === 'POST /v25.0/PAGE/photos')));

        // No token was kept anywhere a person or a log could read it.
        $this->assertStringNotContainsString('token', json_encode(DB::table('content_posts')->get()) . json_encode(\Illuminate\Support\Facades\Cache::get('agents.connections')));
    }

    #[Test]
    public function nothing_is_posted_before_a_person_approves_or_after_the_price_has_moved(): void
    {
        $this->fakeMeta();
        $draft = $this->approved('1', 'review');
        $this->staff();
        $this->postJson("/api/admin/agents/items/{$draft->id}/publish", ['platform' => 'facebook'])->assertStatus(422);

        $item = $this->approved('2');
        DB::table('variant_prices')->where('variant_id', 'var_2')->update(['amount' => 9900]);
        $r = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertStatus(422)->json();
        $this->assertStringContainsString('Says $90.00, but the price is $99.00.', $r['result']['error']);
        $this->assertSame('failed', $r['item']['posts']['facebook']['status']);
        $this->assertSame(0, count(array_filter($this->meta, fn ($c) => str_contains($c, 'photos'))));
    }

    #[Test]
    public function post_when_i_approve_posts_on_the_approval_and_a_refusal_keeps_metas_reason_for_a_retry(): void
    {
        $this->fakeMeta(['instagram']);
        Agents::setConfig(['enabled' => true, 'auto_post' => ['facebook', 'instagram', 'myspace']]);
        $this->assertSame(['facebook', 'instagram'], Agents::settings()['auto_post']);
        $item = $this->approved('1', 'review');
        $this->staff();

        $r = $this->postJson("/api/admin/agents/items/{$item->id}/decide", ['decision' => 'approve'])->assertOk()->json();
        $this->assertSame('posted', $r['posted']['facebook']['status']);
        $this->assertSame('failed', $r['posted']['instagram']['status']);
        $this->assertStringContainsString('Bad image', $r['posted']['instagram']['error']);
        $this->assertSame('approved', $r['item']['status']);                   // not everywhere yet, so still "ready to post"

        // Meta takes it the second time: the same row is reused and the draft is done.
        $this->refuse = [];
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram'])->assertOk()->assertJsonPath('item.status', 'posted');
        $this->assertSame(2, DB::table('content_posts')->where('status', 'posted')->count());
    }

    #[Test]
    public function instagram_is_refused_from_a_computer_meta_cannot_reach(): void
    {
        $this->fakeMeta();
        config(['app.url' => 'http://127.0.0.1:8000']);
        $item = $this->approved();

        $r = $this->staff()->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram'])->assertStatus(422)->json('result');
        $this->assertStringContainsString('public site', $r['error']);
        $this->assertNotContains('POST /v25.0/IG1/media', $this->meta);
    }

    #[Test]
    public function only_staff_reach_the_agents_and_settings_are_bounded(): void
    {
        $this->getJson('/api/admin/agents')->assertStatus(401);
        $this->putJson('/api/admin/agents', ['enabled' => true])->assertStatus(401);

        $this->staff();
        $this->putJson('/api/admin/agents', ['monthly_cap' => 99999999])->assertStatus(422);
        $this->putJson('/api/admin/agents', ['posts_per_day' => 50])->assertStatus(422);
        $this->putJson('/api/admin/agents', ['platforms' => ['myspace']])->assertStatus(422);
        $r = $this->putJson('/api/admin/agents', ['enabled' => true, 'monthly_cap' => 5000, 'platforms' => ['instagram'], 'voice' => '<b>Calm</b> and warm.'])->assertOk()->json('settings');
        $this->assertSame([true, 5000, ['instagram'], 'Calm and warm.'], [$r['enabled'], $r['monthly_cap'], $r['platforms'], $r['voice']]);
    }
}
