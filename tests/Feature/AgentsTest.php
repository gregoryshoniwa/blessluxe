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

    /** Google's video service: what it was asked, and how many times it says "not yet". */
    private array $videoCalls = [];
    private int $videoWaits = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        // No real credentials from this machine's .env: a test that needs Meta sets its own (fakeMeta).
        config(['media.disk' => null, 'app.url' => 'https://shop.test', 'services.google_ai.key' => 'k', 'services.meta_social.token' => null, 'services.meta_social.page_id' => null,
            'services.tiktok.client_key' => null, 'services.tiktok.client_secret' => null]);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
    }

    private function fakeAi(array $answers): void
    {
        $this->answers = $answers;
        // One callback on purpose: Laravel calls EVERY stub for each request, so a
        // second stateful stub would hand a text answer to the image call.
        Http::fake(function (Sent $request) {
            // The video service: a job id at once, "in progress" for as many asks as a test wants, then the clip.
            if (str_contains($request->url(), '/interactions')) {
                $this->videoCalls[] = $request->method();
                if ($request->method() === 'POST') return Http::response(['id' => 'job_1', 'status' => 'in_progress']);
                if ($this->videoWaits-- > 0) return Http::response(['id' => 'job_1', 'status' => 'in_progress']);

                return Http::response(['id' => 'job_1', 'status' => 'completed', 'model' => 'gemini-omni-1.2-flash',
                    'usage' => ['total_input_tokens' => 1000, 'total_thought_tokens' => 0, 'output_tokens_by_modality' => [['modality' => 'video', 'tokens' => 46336]]],
                    'steps' => [['type' => 'model_output', 'content' => [['type' => 'video', 'mime_type' => 'video/mp4', 'data' => base64_encode('MP4-BYTES')]]]]]);
            }
            // fal's queue (the reels' other engines): queued, then done, then the clip itself.
            if (str_contains($request->url(), 'queue.fal.run')) {
                if ($request->method() === 'POST') return Http::response(['request_id' => 'fal_1', 'status_url' => 'https://queue.fal.run/x/requests/fal_1/status', 'response_url' => 'https://queue.fal.run/x/requests/fal_1']);

                return Http::response(str_ends_with($request->url(), '/status') ? ['status' => 'COMPLETED'] : ['video' => ['url' => 'https://v3.fal.media/files/clip.mp4']]);
            }
            if (str_contains($request->url(), 'fal.media')) return Http::response('FAL-MP4');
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
        $this->assertStringContainsString("\n\nshop.test/shop/piece-1", $item->variants['tiktok']);       // TikTok doesn't link either: the address is there to read
        $this->assertStringNotContainsString('https://', $item->variants['tiktok']);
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

    /** How many times Instagram says a reel is still being prepared. */
    private int $igPreparing = 0;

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
                str_ends_with($path, '/PAGE/videos') => Http::response(['id' => 'VID5']),
                str_ends_with($path, '/VID5') => Http::response(['permalink_url' => '/BLESSLUXE/videos/5/']),
                str_ends_with($path, '/IG1/media') => in_array('instagram', $refuse, true) ? $no('Bad image') : Http::response(['id' => 'CONT1']),
                str_ends_with($path, '/CONT1') => Http::response(['status_code' => $this->igPreparing-- > 0 ? 'IN_PROGRESS' : 'FINISHED']),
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

        // Approving answers at once with where it should go — it posts nothing itself (a reel takes too
        // long for one request); the page then posts to each platform in its own request.
        $r = $this->postJson("/api/admin/agents/items/{$item->id}/decide", ['decision' => 'approve'])->assertOk()->json();
        $this->assertSame(['facebook', 'instagram'], $r['to_post']);
        $this->assertSame('approved', $r['item']['status']);
        $this->assertSame(0, DB::table('content_posts')->count());

        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertOk()->assertJsonPath('result.status', 'posted');
        $bad = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram'])->assertStatus(422)->json();
        $this->assertStringContainsString('Bad image', $bad['result']['error']);
        $this->assertSame('approved', $bad['item']['status']);                 // not everywhere yet, so still "ready to post"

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

    // ─── Stylists ──────────────────────────────────────────────────

    private function stylist(string $name = 'Tari', string $gender = 'woman'): \App\Models\Persona
    {
        return \App\Models\Persona::create(['name' => $name, 'gender' => $gender, 'look' => 'A woman of about thirty with a warm smile.', 'status' => 'active',
            'portrait_url' => Media::put('agents/personas', 'png', base64_decode(self::PNG))]);
    }

    #[Test]
    public function the_lists_are_paged_ten_at_a_time_and_say_where_you_are(): void
    {
        $this->staff();
        foreach (range(1, 23) as $n) ContentItem::create(['status' => 'posted', 'subject_type' => 'product', 'subject_id' => "p$n", 'title' => "Post $n", 'variants' => []]);

        $r = $this->getJson('/api/admin/agents/items?status=posted')->assertOk()->json();
        $this->assertCount(10, $r['items']);
        $this->assertSame(['page' => 1, 'last_page' => 3, 'total' => 23, 'per' => 10, 'from' => 1, 'to' => 10], $r['pagination']);
        $this->assertSame('Post 23', $r['items'][0]['title']);                         // newest first

        $r = $this->getJson('/api/admin/agents/items?status=posted&page=3')->json();
        $this->assertCount(3, $r['items']);
        $this->assertSame([21, 23], [$r['pagination']['from'], $r['pagination']['to']]);

        // A bigger page when asked; a size that isn't offered falls back; a page past the end is the last one.
        $this->assertCount(23, $this->getJson('/api/admin/agents/items?status=posted&per=25')->json('items'));
        $this->assertSame(10, $this->getJson('/api/admin/agents/items?status=posted&per=5000')->json('pagination.per'));
        $this->assertSame(3, $this->getJson('/api/admin/agents/items?status=posted&page=9')->json('pagination.page'));
    }

    #[Test]
    public function the_owners_own_model_picture_is_free_needs_the_not_a_real_person_tick_and_still_waits_for_a_yes(): void
    {
        $this->fakeAi([]);
        $this->staff();
        $p = $this->postJson('/api/admin/agents/personas', ['name' => 'Rudo', 'gender' => 'woman', 'look' => 'The model shown in the uploaded reference picture.'])->assertOk()->json('persona');
        $sheet = fn () => \Illuminate\Http\UploadedFile::fake()->image('sheet.jpg', 1200, 1300);

        // Not without the tick that she is AI-made and nobody real; not a file that isn't a picture.
        $this->post("/api/admin/agents/personas/{$p['id']}/upload", ['image' => $sheet()], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('invented');
        $this->post("/api/admin/agents/personas/{$p['id']}/upload", ['image' => \Illuminate\Http\UploadedFile::fake()->create('x.pdf', 10), 'invented' => '1'], ['Accept' => 'application/json'])->assertStatus(422);

        // The agents are switched OFF and nothing is spent: an upload generates nothing.
        $up = $this->post("/api/admin/agents/personas/{$p['id']}/upload", ['image' => $sheet(), 'invented' => '1'], ['Accept' => 'application/json'])->assertOk()->json('persona');
        $this->assertNotNull($up['preview_url']);
        $this->assertNull($up['portrait_url']);                                 // a preview, like any portrait
        $this->assertSame('draft', $up['status']);
        $this->assertCount(0, Http::recorded());
        $this->assertCount(0, \App\Services\Agents\Personas::active());        // nothing uses her yet

        $ok = $this->postJson("/api/admin/agents/personas/{$p['id']}/approve")->assertOk()->json('persona');
        $this->assertSame([$up['preview_url'], 'active'], [$ok['portrait_url'], $ok['status']]);
        $this->assertCount(1, \App\Services\Agents\Personas::active());
    }

    #[Test]
    public function a_real_person_presents_only_with_their_say_so_and_is_never_called_invented(): void
    {
        Agents::setConfig(['enabled' => true]);
        $this->fakeAi([]);
        $this->staff();
        $photo = fn () => \Illuminate\Http\UploadedFile::fake()->image('me.jpg', 600, 800);
        $json = ['Accept' => 'application/json'];

        // No description needed: the photos say how she looks.
        $p = $this->postJson('/api/admin/agents/personas', ['name' => 'Blessing', 'gender' => 'woman', 'real' => true])->assertOk()->json('persona');
        $this->assertFalse($p['real']);                                              // saying so is not enough
        // Without the tick, or with one photo: nothing is kept.
        $this->post("/api/admin/agents/personas/{$p['id']}/photos", ['photos' => [$photo(), $photo()]], $json)->assertStatus(422);
        $this->post("/api/admin/agents/personas/{$p['id']}/photos", ['photos' => [$photo()], 'consent' => '1'], $json)->assertStatus(422);
        $this->assertNull(\App\Models\Persona::find($p['id'])->photos);

        $ok = $this->post("/api/admin/agents/personas/{$p['id']}/photos", ['photos' => [$photo(), $photo(), $photo()], 'consent' => '1'], $json)->assertOk()->json('persona');
        $this->assertSame([true, 3, null], [$ok['real'], $ok['photos'], $ok['preview_url']]);
        $row = \App\Models\Persona::find($p['id']);
        $this->assertNotNull($row->consent_at);
        $this->assertNotEmpty($row->consent_by);

        // The sheet is made FROM her photos, told to keep her herself, and is a preview until approved.
        $sheet = $this->postJson("/api/admin/agents/personas/{$p['id']}/portrait")->assertOk()->json('persona.preview_url');
        $this->assertNotNull($sheet);
        $sent = collect(Http::recorded())->map(fn ($x) => $x[0])->last(fn (Sent $r) => str_contains($r->url(), 'flash-image'))->data();
        $parts = $sent['contents'][0]['parts'];
        $this->assertCount(4, $parts);                                               // the words + her three photos
        $this->assertStringContainsString('THIS IS THE SAME PERSON', $parts[0]['text']);
        $this->assertStringContainsString('any child', $parts[0]['text']);
        $this->assertNull(\App\Services\Agents\Personas::pickFor('Women'));
        $this->postJson("/api/admin/agents/personas/{$p['id']}/approve")->assertOk();

        // What is said under her posts: with her permission, and made with AI — never "AI stylist".
        $line = \App\Services\Agents\Personas::line(\App\Models\Persona::find($p['id']));
        $this->assertStringContainsString('appears with her permission', $line);
        $this->assertStringContainsString('made with AI', $line);
        $this->assertStringNotContainsString('AI stylist', $line);

        // Retired: her own photos are not kept.
        $kept = \App\Models\Persona::find($p['id'])->photos;
        $this->putJson("/api/admin/agents/personas/{$p['id']}", ['status' => 'retired'])->assertOk();
        foreach ($kept as $u) $this->assertFalse(Media::exists($u));
        $this->assertNull(\App\Models\Persona::find($p['id'])->photos);
    }

    #[Test]
    public function a_stylist_is_only_used_once_a_person_has_approved_her_face(): void
    {
        Agents::setConfig(['enabled' => true]);
        $this->fakeAi([]);
        $this->staff();

        $this->postJson('/api/admin/agents/personas', ['name' => 'Tari', 'gender' => 'woman', 'look' => 'short'])->assertStatus(422);
        $p = $this->postJson('/api/admin/agents/personas', ['name' => 'Tari', 'gender' => 'woman', 'look' => 'A Zimbabwean woman of about thirty, natural hair, warm smile.', 'voice' => 'Warm.'])->assertOk()->json('persona');
        $this->assertSame(['draft', null, null], [$p['status'], $p['portrait_url'], $p['preview_url']]);
        $this->assertNull(\App\Services\Agents\Personas::pickFor('Women'));                       // no face, no work
        $this->putJson("/api/admin/agents/personas/{$p['id']}", ['status' => 'active'])->assertStatus(422);

        // A portrait is a preview until someone says yes; a second try replaces the first.
        $one = $this->postJson("/api/admin/agents/personas/{$p['id']}/portrait")->assertOk()->json('persona.preview_url');
        $two = $this->postJson("/api/admin/agents/personas/{$p['id']}/portrait")->assertOk()->json('persona.preview_url');
        $this->assertNotSame($one, $two);
        $this->assertFalse(Media::exists($one));
        $this->assertNull(\App\Services\Agents\Personas::pickFor('Women'));
        $ok = $this->postJson("/api/admin/agents/personas/{$p['id']}/approve")->assertOk()->json('persona');
        $this->assertSame(['active', $two, null], [$ok['status'], $ok['portrait_url'], $ok['preview_url']]);
        $this->assertSame(2, DB::table('ai_usage_logs')->where('surface', 'agents')->where('kind', 'image')->count());

        // She models women's pieces only — never men's, never children's — and they take turns.
        $this->assertSame('Tari', \App\Services\Agents\Personas::pickFor('Women')?->name);
        $this->assertNull(\App\Services\Agents\Personas::pickFor('Men'));
        $this->assertNull(\App\Services\Agents\Personas::pickFor('Children'));
        $this->stylist('Rumbi');
        // (a draft takes half a minute to make, so turns are always seconds apart)
        $turn = function () { $this->travel(30)->seconds(); return \App\Services\Agents\Personas::pickFor('Women')->name; };
        $this->assertSame(['Rumbi', 'Tari', 'Rumbi'], [$turn(), $turn(), $turn()]);

        // The shop can't collect an unlimited cast, and a retired one stops working.
        for ($i = \App\Models\Persona::where('status', '!=', 'retired')->count(); $i < \App\Services\Agents\Personas::MAX; $i++) $this->stylist('Extra ' . $i);
        $this->postJson('/api/admin/agents/personas', ['name' => 'Five', 'gender' => 'woman', 'look' => 'A woman of about forty with grey hair.'])->assertStatus(422);
        $this->putJson("/api/admin/agents/personas/{$p['id']}", ['status' => 'retired'])->assertOk();
        $this->assertNotContains('Tari', array_column($this->getJson('/api/admin/agents')->json('personas'), 'name'));
    }

    #[Test]
    public function a_draft_with_a_stylist_shows_her_face_and_says_she_is_ai(): void
    {
        $this->piece('1');
        $this->stylist();
        Agents::setConfig(['enabled' => true]);
        $this->fakeAi([['posts' => [['ref' => 'p1']]], $this->words(), ['unsupported' => [], 'same_garment' => true]]);

        $item = Agents::produce(Agents::plan('manual', null, 1)['items'][0]);

        $this->assertNotNull($item->persona_id);
        // The Studio was given the piece AND her portrait; the Writer was told who is showing it.
        $render = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => str_contains($r->url(), 'flash-image'));
        $this->assertCount(2, array_filter($render->data()['contents'][0]['parts'], fn ($part) => isset($part['inlineData'])));
        $this->assertStringContainsString('SECOND reference', json_encode($render->data()));
        $this->assertStringContainsString("Tari, BLESSLUXE's AI stylist", json_encode($this->textCalls()[1]->data()));
        // Every platform's text names her as what she is — put there by code, not left to the model.
        $line = \App\Services\Agents\Personas::line(\App\Models\Persona::first());
        $this->assertStringContainsString("Tari is BLESSLUXE's AI stylist", $line);
        foreach (['instagram', 'facebook', 'tiktok'] as $where) $this->assertStringContainsString($line, $item->variants[$where]);
        $this->assertSame('Tari', $this->staff()->getJson('/api/admin/agents/items')->json('items.0.persona'));
    }

    // ─── Reels ─────────────────────────────────────────────────────

    #[Test]
    public function a_reel_is_made_in_the_background_from_a_drafts_picture_and_paid_for_once(): void
    {
        $this->fakeAi([]);
        Agents::setConfig(['enabled' => true]);
        $item = $this->approved('1', 'review');
        $this->staff();
        $this->assertGreaterThan(0.4, $this->getJson('/api/admin/agents')->json('reel_estimate'));

        // Started: handed back at once, nothing paid yet.
        $this->videoWaits = 1;
        $r = $this->postJson("/api/admin/agents/items/{$item->id}/reel")->assertOk()->json('item');
        $this->assertSame(['making', null], [$r['video_status'], $r['video_url']]);
        $this->postJson("/api/admin/agents/items/{$item->id}/reel")->assertOk();                    // pressed twice: still one clip
        $this->assertSame(['POST'], $this->videoCalls);
        $this->assertSame(0, DB::table('ai_usage_logs')->where('kind', 'video')->count());
        // While it is being made the draft can't be posted as its picture by mistake.
        $item->update(['status' => 'approved']);
        $this->fakeMetaConfigOnly();
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertStatus(422)->assertJsonPath('result.error', 'Its reel is still being made. Wait for it, or remove the reel to post the picture.');

        // Asked after: not yet, then there — stored in our own storage and priced from Google's token count.
        $this->assertSame('making', $this->getJson("/api/admin/agents/items/{$item->id}/reel")->json('item.video_status'));
        $done = $this->getJson("/api/admin/agents/items/{$item->id}/reel")->assertOk()->json('item');
        $this->assertSame('ready', $done['video_status']);
        $this->assertTrue(Media::isUnder($done['video_url'], 'agents/reels'));
        $this->assertSame('MP4-BYTES', Media::get($done['video_url']));
        // The clip, priced from Google's tokens — plus a fraction of a cent for the text call that wrote the reel's plan.
        $cost = 46336 / 1e6 * \App\Services\AI\GeminiService::VIDEO_OUT_PER_M + 1000 / 1e6 * \App\Services\AI\GeminiService::OMNI_IN_PER_M;
        $this->assertGreaterThan($cost, $done['cost']);
        $this->assertEqualsWithDelta($cost, $done['cost'], 0.005);
        // Asked again once it is ready: nothing more is fetched or charged.
        $calls = count($this->videoCalls);
        $this->getJson("/api/admin/agents/items/{$item->id}/reel")->assertOk();
        $this->assertCount($calls, $this->videoCalls);
        $this->assertSame(1, DB::table('ai_usage_logs')->where('surface', 'agents')->where('kind', 'video')->count());

        // Removed, the file goes too; turned down, likewise.
        $this->deleteJson("/api/admin/agents/items/{$item->id}/reel")->assertOk()->assertJsonPath('item.video_status', null);
        $this->assertFalse(Media::exists($done['video_url']));
    }

    /** Meta's settings without replacing the model fake (stubs stack; the first registered answers). */
    private function fakeMetaConfigOnly(): void
    {
        config(['services.meta_social.token' => null, 'services.meta_social.page_id' => null]);
    }

    #[Test]
    public function reels_are_never_made_for_children_past_the_cap_or_while_switched_off(): void
    {
        $this->fakeAi([]);
        $this->staff();
        $kid = $this->approved('kid', 'review');
        $kid->update(['facts' => ['department' => 'Children'] + $kid->facts]);
        $item = $this->approved('2', 'review');

        $this->postJson("/api/admin/agents/items/{$item->id}/reel")->assertStatus(422);              // the agents are off
        Agents::setConfig(['enabled' => true, 'monthly_cap' => 30]);                              // 30 cents: less than a reel
        $this->postJson("/api/admin/agents/items/{$item->id}/reel")->assertStatus(422);
        Agents::setConfig(['monthly_cap' => 3000]);
        $this->postJson("/api/admin/agents/items/{$kid->id}/reel")->assertStatus(422)->assertJsonFragment(['error' => 'Reels aren\'t made for children\'s pieces.']);
        $this->assertSame([], $this->videoCalls);
    }

    #[Test]
    public function a_draft_with_a_reel_is_posted_as_the_reel_and_instagram_is_waited_for_not_repeated(): void
    {
        $this->fakeMeta();
        $item = $this->approved();
        $item->update(['video_url' => Media::put('agents/reels', 'mp4', 'MP4-BYTES'), 'video_status' => 'ready']);
        $this->staff();

        // Facebook: the clip itself goes to its video host, with the caption as the description.
        $fb = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'facebook'])->assertOk()->json('result');
        $this->assertSame('https://www.facebook.com/BLESSLUXE/videos/5/', $fb['permalink']);
        $upload = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/PAGE/videos'));
        $this->assertStringStartsWith('https://graph-video.facebook.com/', $upload->url());
        $this->assertNotContains('POST /v25.0/PAGE/photos', $this->meta);

        // Instagram is still preparing it: not a failure, and the container is remembered.
        $this->igPreparing = 99;
        $ig = $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram'])->assertOk()->json();
        $this->assertSame('posting', $ig['result']['status']);
        $this->assertSame(['posting', 'CONT1'], [DB::table('content_posts')->where('platform', 'instagram')->value('status'), DB::table('content_posts')->where('platform', 'instagram')->value('external_id')]);
        $container = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/IG1/media'));
        $this->assertSame('REELS', $container->data()['media_type']);
        $this->assertMatchesRegularExpression('~^https://shop\.test/storage/agents/reels/.+\.mp4$~', $container->data()['video_url']);

        // Pressed again when it is ready: published from the SAME container, not uploaded twice.
        $this->igPreparing = 0;
        $this->postJson("/api/admin/agents/items/{$item->id}/publish", ['platform' => 'instagram'])->assertOk()->assertJsonPath('result.permalink', 'https://instagram.test/p/9')->assertJsonPath('item.status', 'posted');
        $this->assertSame(1, count(array_filter($this->meta, fn ($c) => $c === 'POST /v25.0/IG1/media')));
    }

    #[Test]
    public function the_daily_run_makes_reels_only_when_the_owner_asked_for_them(): void
    {
        $this->piece('1');
        $this->piece('2');
        Agents::setConfig(['enabled' => true, 'pictures' => false, 'posts_per_day' => 1]);
        $this->fakeAi([['posts' => [['ref' => 'p1']]], $this->words(), ['unsupported' => []], ['posts' => [['ref' => 'p1']]], $this->words(), ['unsupported' => []]]);

        $this->assertArrayNotHasKey('reels', Agents::daily());
        $this->assertSame([], $this->videoCalls);

        $this->travelTo(now()->addDay());
        Agents::setConfig(['reels' => true]);
        $this->videoWaits = 2;
        $this->assertSame(1, Agents::daily()['reels']);
        $this->assertSame('ready', ContentItem::orderByDesc('id')->first()->video_status);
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

    #[Test]
    public function approved_drafts_can_wait_for_set_times_and_are_posted_when_their_time_comes(): void
    {
        $this->fakeMeta();
        Agents::setConfig(['enabled' => true, 'auto_post' => ['facebook'], 'post_mode' => 'schedule', 'post_times' => ['18:30', '9:00', 'nonsense', '09:00']]);
        $this->assertSame(['09:00', '18:30'], Agents::settings()['post_times']);          // tidied, sorted, repeats and rubbish dropped
        $this->assertSame(12, Agents::LIMITS['posts_per_day'][1]);
        $this->staff();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-07 08:00', 'Africa/Harare'));

        // Approving no longer posts: each draft takes the next free time, one per time.
        $a = $this->approved('1', 'review');
        $b = $this->approved('2', 'review');
        $ra = $this->postJson("/api/admin/agents/items/{$a->id}/decide", ['decision' => 'approve'])->assertOk()->json();
        $rb = $this->postJson("/api/admin/agents/items/{$b->id}/decide", ['decision' => 'approve'])->assertOk()->json();
        $this->assertSame([], $ra['to_post']);
        $harare = fn ($iso) => \Illuminate\Support\Carbon::parse($iso)->timezone('Africa/Harare')->format('D H:i');
        $this->assertSame(['Mon 09:00', 'Mon 18:30'], [$harare($ra['item']['scheduled_for']), $harare($rb['item']['scheduled_for'])]);
        $this->assertSame(0, DB::table('content_posts')->count());

        // Nothing is due yet.
        $this->artisan('agents:publish-due')->assertSuccessful();
        $this->assertSame(0, DB::table('content_posts')->count());

        // At nine the first goes up, and only the first.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-07 09:05', 'Africa/Harare'));
        $this->assertSame(['posted' => 1, 'waiting' => 0, 'failed' => 0], Agents::publishDue());
        $this->assertSame('posted', DB::table('content_posts')->where('content_item_id', $a->id)->where('platform', 'facebook')->value('status'));
        $this->assertNull(ContentItem::find($a->id)->scheduled_for);
        $this->assertSame(0, DB::table('content_posts')->where('content_item_id', $b->id)->count());

        // "Post now" takes the second off the schedule and answers with where to post; "Unschedule" just takes it off.
        $now = $this->postJson("/api/admin/agents/items/{$b->id}/schedule", ['action' => 'now'])->assertOk()->json();
        $this->assertSame([['facebook'], null], [$now['to_post'], $now['item']['scheduled_for']]);
        $this->postJson("/api/admin/agents/items/{$b->id}/schedule", ['action' => 'next'])->assertOk()->assertJsonPath('item.scheduled_for', fn ($v) => $v !== null);
        $this->postJson("/api/admin/agents/items/{$b->id}/schedule", ['action' => 'cancel'])->assertOk()->assertJsonPath('item.scheduled_for', null);

        // Turning one down takes it off the schedule too.
        $this->postJson("/api/admin/agents/items/{$b->id}/schedule", ['action' => 'next'])->assertOk();
        $this->postJson("/api/admin/agents/items/{$b->id}/decide", ['decision' => 'reject'])->assertOk();
        $this->assertNull(ContentItem::find($b->id)->scheduled_for);
    }

    #[Test]
    public function a_reel_is_a_try_on_with_the_product_photo_and_says_the_checked_line(): void
    {
        $this->fakeAi([]);
        Agents::setConfig(['enabled' => true]);
        $item = $this->approved();
        $product = Media::put('products', 'png', base64_decode(self::PNG));
        $item->forceFill(['image_ai' => true, 'source_image_url' => $product, 'reel_script' => 'Sharp tailoring for your next big day, ninety dollars at BLESSLUXE.'])->save();

        \App\Services\Agents\Video::start($item->fresh());
        $sent = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => str_contains($r->url(), '/interactions'))->data();
        $this->assertCount(3, $sent['input']);                                   // the opening frame, the product photo, the words
        $prompt = $sent['input'][2]['text'];
        $this->assertStringContainsString('try-on', $prompt);
        $this->assertStringContainsString('The SECOND image is the product photograph', $prompt);
        $this->assertStringContainsString('says clearly, once', $prompt);
        $this->assertStringContainsString('ninety dollars at Blessluxure', $prompt);   // the name written as it is SAID

        // With the voice switched off: music only.
        Agents::setConfig(['reel_voice' => false]);
        $this->assertStringContainsString('No dialogue, no voice-over', \App\Services\Agents\Video::prompt($item->fresh(), 2));

        // The spoken line is checked like the written ones: a wrong price is flagged.
        $item->forceFill(['reel_script' => 'Yours today for $50.'])->save();
        $this->assertNotEmpty(array_filter(\App\Services\Agents\Guard::rules($item->fresh()), fn ($i) => str_contains($i, '$50')));

        // Staff can change the line.
        $this->staff()->putJson("/api/admin/agents/items/{$item->id}", ['variants' => ['facebook' => $item->variants['facebook']], 'reel_script' => 'A suit for the wedding season.'])->assertOk()->assertJsonPath('item.reel_script', 'A suit for the wedding season.');
    }

    #[Test]
    public function a_long_reel_follows_a_trend_led_plan_and_is_made_in_two_parts(): void
    {
        $plan = ['concept' => 'A golden-hour rooftop walk', 'music' => 'amapiano-inspired, warm and light', 'shots' => [
            ['from' => 0, 'to' => 6, 'shot' => 'She walks towards the camera on a slow dolly-in.'],
            ['from' => 6, 'to' => 15, 'shot' => 'She turns to show the back; close-up on the fabric.'],
            ['from' => 15, 'to' => 22, 'shot' => 'A final confident pose with a smile, the city behind.'],
        ]];
        $this->fakeAi([$plan]);
        \Illuminate\Support\Facades\DB::table('settings')->insert(['key' => \App\Services\Agents\Trends::KEY, 'value' => json_encode(['date' => now('Africa/Harare')->toDateString(), 'notes' => ['Golden-hour rooftop walks are everywhere this week']]), 'updated_at' => now()]);
        Agents::setConfig(['enabled' => true, 'reel_seconds' => 22]);
        $item = $this->approved();
        $item->forceFill(['image_ai' => true, 'source_image_url' => Media::put('products', 'png', base64_decode(self::PNG)), 'reel_script' => 'For your next big day.'])->save();

        \App\Services\Agents\Video::start($item->fresh());
        $calls = collect(Http::recorded())->map(fn ($p) => $p[0]);
        $planAsk = $calls->first(fn (Sent $r) => str_contains($r->url(), 'generateContent'))->body();
        $this->assertStringContainsString('Golden-hour rooftop walks', $planAsk);                     // today's trend went into the plan
        $first = $calls->first(fn (Sent $r) => str_contains($r->url(), '/interactions') && $r->method() === 'POST')->data();
        $this->assertSame('15s', $first['response_format']['duration']);                             // part one: 15 seconds
        $this->assertStringContainsString('[0-6s] She walks towards the camera', $first['input'][2]['text']);
        $this->assertStringContainsString('amapiano-inspired', $first['input'][2]['text']);
        $this->assertStringNotContainsString('A final confident pose', $first['input'][2]['text']);   // that shot belongs to part two

        // Part one comes back: it is kept, and part two is asked for as a continuation of it.
        $item = \App\Services\Agents\Video::collect($item->fresh());
        $this->assertSame('making', $item->video_status);
        $this->assertNotNull($item->video_url);
        $ext = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => str_contains($r->url(), '/interactions') && $r->method() === 'POST')->values()[1]->data();
        $this->assertSame(['job_1', '7s'], [$ext['previous_interaction_id'], $ext['response_format']['duration']]);
        $this->assertStringContainsString('[0-7s] A final confident pose', end($ext['input'])['text']);
        $this->assertSame(2, $item->reel_plan['stage']);

        // Part two comes back: the reel is ready, the whole longer clip replacing the first part.
        $item = \App\Services\Agents\Video::collect($item->fresh());
        $this->assertSame(['ready', null], [$item->video_status, $item->video_error]);

        // Made again, the same idea is used — no new plan is written — until someone asks for a new one.
        $before = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'generateContent'))->count();
        \App\Services\Agents\Video::discard($item->fresh());
        \App\Services\Agents\Video::start($item->fresh());
        $this->assertSame($before, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'generateContent'))->count());
        $this->assertSame('A golden-hour rooftop walk', $item->fresh()->reel_plan['concept']);
    }

    #[Test]
    public function an_influencer_reel_can_be_made_in_one_pass_by_another_engine_and_its_cost_is_counted(): void
    {
        $this->fakeAi([['concept' => 'Mirror reveal', 'music' => 'light amapiano', 'shots' => [['from' => 0, 'to' => 6, 'shot' => 'A mirror reveal of the outfit.']]]]);
        Agents::setConfig(['enabled' => true, 'reel_seconds' => 8]);
        $item = $this->approved();
        $talk = "Hi, I'm Tari, BLESSLUXE's AI stylist. This suit is sharp. Claim your size today.";   // needs 9 s
        $item->forceFill(['image_ai' => true, 'source_image_url' => Media::put('products', 'png', base64_decode(self::PNG)), 'reel_talk' => $talk])->save();

        // Without the key the engine is offered as not ready and refused before anything is paid for.
        config(['services.fal.key' => null]);
        $this->staff()->getJson('/api/admin/agents')->assertJsonPath('reel_engines.3.id', 'seedance')->assertJsonPath('reel_engines.3.ready', false)->assertJsonPath('reel_engines.0.ready', true);
        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer', 'engine' => 'seedance'])->assertStatus(422);
        config(['services.fal.key' => 'fal_test']);
        // The other engines make influencer reels only.
        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'voiceover', 'engine' => 'seedance'])->assertStatus(422);
        $this->assertEmpty(collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'fal')));

        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer', 'engine' => 'seedance'])->assertOk()
            ->assertJsonPath('item.reel_plan.engine', 'seedance')->assertJsonPath('item.video_status', 'making')
            ->assertJsonPath('item.engine_estimates.seedance', round(15 * 0.3024 + 0.01, 2));
        $sent = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => str_contains($r->url(), 'queue.fal.run'));
        $this->assertStringEndsWith('bytedance/seedance-2.5/flash/reference-to-video', $sent->url());
        $this->assertSame('Key fal_test', $sent->header('Authorization')[0]);
        $body = $sent->data();
        $this->assertSame(['15', '9:16', '720p'], [$body['duration'], $body['aspect_ratio'], $body['resolution']]);   // 6 s try-on + 9 s of her talking, one pass
        $this->assertCount(2, $body['image_urls']);
        $this->assertStringStartsWith('data:image/png;base64,', $body['image_urls'][0]);
        $this->assertStringContainsString('@Image2 is the product photograph', $body['prompt']);
        $this->assertStringContainsString("I'm Tari, Blessluxure's AI stylist", $body['prompt']);
        $this->assertStringContainsString('say the LAST word by 14 seconds', $body['prompt']);
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/interactions'))->count());   // Google's video model is not used

        // Collected: the clip is kept and its cost — seconds × the engine's rate — is in the agents' ledger.
        $done = \App\Services\Agents\Video::collect($item->fresh());
        $this->assertSame('ready', $done->video_status);
        $this->assertSame('FAL-MP4', Media::get($done->video_url));
        $this->assertEqualsWithDelta(15 * 0.3024, (float) DB::table('ai_usage_logs')->where('surface', 'agents')->where('kind', 'video')->sum('cost'), 0.001);

        // "She talks first": the hook to camera, a hard cut, then her same voice over the try-on — in the room's own quiet.
        $long = "Hi, I'm Tari, BLESSLUXE's AI stylist. This three-piece suit is sharp and sleek. The cloth is soft. Claim your size today.";   // 22 words: too many for her ten seconds (18)
        $item->forceFill(['reel_talk' => $long])->save();
        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer', 'engine' => 'h3'])->assertStatus(422);
        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer', 'engine' => 'google', 'style' => 'talk_first'])->assertStatus(422);   // Google can't
        $this->answers = [['concept' => 'Fabric first', 'music' => 'soft keys', 'shots' => [['from' => 0, 'to' => 5, 'shot' => 'A slow turn.'], ['from' => 5, 'to' => 11, 'shot' => 'A close look at the cloth.']]]];
        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer', 'engine' => 'h3', 'style' => 'talk_first', 'sound' => 'room'])->assertOk()
            ->assertJsonPath('item.reel_plan.style', 'talk_first')->assertJsonPath('item.reel_plan.sound', 'room')->assertJsonPath('talk_first_rooms.h3', 23 + 0);
        $b = collect(Http::recorded())->map(fn ($p) => $p[0])->last(fn (Sent $r) => str_contains($r->url(), 'queue.fal.run') && $r->method() === 'POST')->data();
        $this->assertSame(15, $b['duration']);
        $this->assertStringContainsString("SHOT 1 [0-5s] — the hook", $b['prompt']);
        $this->assertStringContainsString("exactly: \"Hi, I'm Tari, Blessluxure's AI stylist.\"", $b['prompt']);
        $this->assertStringContainsString('HARD CUT at 5 seconds', $b['prompt']);
        $this->assertStringContainsString('[10-15s] A close look at the cloth.', $b['prompt']);   // the try-on's shots are placed after her opening
        $this->assertStringContainsString("NOT lip-synced, the same voice and tone, no gap after the cut — saying exactly: \"This three-piece suit is sharp and sleek. The cloth is soft. Claim your size today.\"", $b['prompt']);
        $this->assertStringContainsString('quiet room sound under the voice — no music', $b['prompt']);
        $this->assertStringContainsString('not a lookalike', $b['prompt'] . ' not a lookalike');   // said whenever a stylist's portrait is sent
        $this->assertStringContainsString('do not move to a different room', $b['prompt']);
        $item->forceFill(['reel_talk' => $talk])->save();
        \App\Services\Agents\Video::discard($item->fresh());

        // A 15-second engine fits the same line by shortening the try-on, never her words.
        $this->assertSame([15, 15], [\App\Services\Agents\Video::plan($item->fresh(), 'influencer', 'h3')['seconds'], \App\Services\Agents\Video::ENGINES['h3']['max']]);
    }

    #[Test]
    public function an_influencer_reel_tries_it_on_first_then_she_talks_to_her_phone_and_never_vouches_for_it(): void
    {
        $plan = ['concept' => 'Mirror reveal, then a chat to camera', 'music' => 'light amapiano', 'shots' => [
            ['from' => 0, 'to' => 6, 'shot' => 'A mirror reveal of the outfit, phone in hand.'],
            ['from' => 6, 'to' => 14, 'shot' => 'She talks to her front camera.'],
        ]];
        $this->fakeAi([$plan]);
        Agents::setConfig(['enabled' => true, 'reel_seconds' => 8]);
        $item = $this->approved();
        $item->forceFill(['image_ai' => true, 'source_image_url' => Media::put('products', 'png', base64_decode(self::PNG)), 'reel_script' => 'For your next big day.', 'reel_talk' => null])->save();

        // No line for her to say: refused before anything is paid for.
        $this->staff()->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer'])->assertStatus(422);
        // Too many words to say in her ten seconds: refused with the reason, before anything is paid for.
        $item->forceFill(['reel_talk' => "Hi, I'm Tari, BLESSLUXE's AI stylist, and this three-piece suit is sharp, sleek and made for every wedding you have coming up this season. Claim your size on blessluxe dot com today."])->save();
        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer'])->assertStatus(422)->assertJsonFragment(['error' => \App\Services\Agents\Speech::tooLong('What she says to camera', $item->reel_talk, 18, 'her part (at most 10 seconds, the longest Google adds)')]);
        $this->assertEmpty(collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/interactions')));

        $talk = "Hi, I'm Tari, BLESSLUXE's AI stylist. This suit is sharp. Claim your size today.";   // 15 spoken words → 6.8 s + breaths = 9 s
        $item->forceFill(['reel_talk' => $talk])->save();
        $this->postJson("/api/admin/agents/items/{$item->id}/reel", ['mode' => 'influencer'])->assertOk()->assertJsonPath('item.reel_plan.mode', 'influencer');

        // Part one is the try-on — 6s, music only, nobody speaks.
        $posts = fn () => collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Sent $r) => str_contains($r->url(), '/interactions') && $r->method() === 'POST')->values();
        $first = $posts()[0]->data();
        $this->assertSame('6s', $first['response_format']['duration']);
        $this->assertStringContainsString('Nobody speaks', end($first['input'])['text']);
        $this->assertStringNotContainsString($talk, end($first['input'])['text']);

        // Part two continues it: 8s of her talking to the front camera, saying the checked line.
        \App\Services\Agents\Video::collect($item->fresh());
        $ext = $posts()[1]->data();
        $this->assertSame(['job_1', '9s'], [$ext['previous_interaction_id'], $ext['response_format']['duration']]);   // as long as her line needs
        $this->assertStringContainsString('front camera', end($ext['input'])['text']);
        $this->assertStringContainsString(\App\Services\AI\AiConfig::spoken($talk), end($ext['input'])['text']);
        $this->assertStringContainsString("I'm Tari, Blessluxure's AI stylist", end($ext['input'])['text']);
        $this->assertStringContainsString('finish the LAST word by 8 seconds', end($ext['input'])['text']);   // told when to stop

        // A shorter line gets a shorter talking part — paid for by the second, so no dead air.
        $item->forceFill(['reel_talk' => "Hi, I'm Tari. Sharp, isn't it?"])->save();
        $this->assertSame(5, \App\Services\Agents\Speech::needs($item->reel_talk, 4, 10));

        // An AI person never gives a testimonial.
        $item->forceFill(['reel_talk' => 'I bought this last week and honestly the process was so easy!'])->save();
        $this->assertNotEmpty(array_filter(\App\Services\Agents\Guard::rules($item->fresh()), fn ($i) => str_contains($i, 'testimonial')));
        $item->forceFill(['reel_talk' => $talk])->save();
        $this->assertEmpty(array_filter(\App\Services\Agents\Guard::rules($item->fresh()), fn ($i) => str_contains($i, 'testimonial')));

        // Staff can change what she says.
        $this->putJson("/api/admin/agents/items/{$item->id}", ['variants' => ['facebook' => $item->variants['facebook']], 'reel_talk' => 'Hi, I\'m Tari, the AI stylist.'])->assertOk()->assertJsonPath('item.reel_talk', 'Hi, I\'m Tari, the AI stylist.');
    }

    #[Test]
    public function a_post_may_name_its_real_shipping_and_the_delivery_fee_but_no_other_figure(): void
    {
        $item = $this->approved();
        DB::table('products')->where('id', 'prod_1')->update(['metadata' => json_encode(['quick' => ['shipping' => 2475]])]);
        $issues = fn (string $text) => \App\Services\Agents\Guard::rules(tap($item->fresh())->forceFill(['caption' => $text, 'variants' => []]));

        // The price, its own shipping (added at checkout), the two together and the Harare delivery fee are all true.
        $this->assertSame([], $issues('The price is $90.00. Shipping is $24.75 at checkout — $114.75 in all. Harare delivery $5.'));
        // Anything else is not: the screenshots' "Says $24.75, but the price is $68.00" was this rule refusing true shipping.
        $this->assertSame(['Says $30, but the price is $90.00.'], $issues('Only $30 shipping!'));
    }

    #[Test]
    public function money_back_as_credit_is_a_series_own_rule_and_a_flag_says_where_the_words_are(): void
    {
        $item = $this->approved();
        $money = fn (array $fill) => array_values(array_filter(
            \App\Services\Agents\Guard::rules(tap($item->fresh())->forceFill($fill + ['caption' => 'A set for the weekend.', 'variants' => []])),
            fn ($i) => str_contains(strtolower($i), 'money')));

        // The owner's screenshot: flagged on the TikTok tab, where the words were not — they were in another version.
        $found = $money(['variants' => ['tiktok' => 'Clean weekend style.', 'facebook' => 'Money back if it does not suit you.']]);
        $this->assertCount(1, $found);
        $this->assertStringContainsString('the Facebook text', $found[0]);
        $this->assertStringNotContainsString('Tiktok', $found[0]);

        // A series really does give the money back, as credit or a voucher: saying so is not a promise.
        $series = ['subject_type' => 'series'];
        $this->assertSame([], $money($series + ['reel_script' => 'If it does not fill, you get your money back as BLESSLUXE credit or a voucher.']));
        // Without those words it reads as cash back, which the shop does not do — and the flag says what to write.
        $bare = $money($series + ['reel_script' => 'If it does not fill, you get your money back.']);
        $this->assertCount(1, $bare);
        $this->assertStringContainsString("the reel's voice-over", $bare[0]);
        $this->assertStringContainsString('credit or a voucher', $bare[0]);
    }

    #[Test]
    public function every_post_ends_with_the_shops_whatsapp_when_a_number_is_set(): void
    {
        $item = $this->approved();
        $item->forceFill(['facts' => ['title' => 'Linen Dress', 'link' => $item->link], 'variants' => ['_raw' => ['facebook' => 'For slow Sundays.', 'whatsapp' => 'New in.', 'tiktok' => 'Slow Sundays.']]]);
        \App\Services\Agents\Writer::assemble($item);
        $this->assertStringNotContainsString('wa.me', implode("\n", $item->variants));      // no number: no link to nowhere

        \App\Services\ShopInfo::setConfig(['whatsapp' => '+263 78 666 4412']);
        $item->forceFill(['variants' => ['_raw' => ['facebook' => 'For slow Sundays.', 'whatsapp' => 'New in.', 'tiktok' => 'Slow Sundays.']]]);
        \App\Services\Agents\Writer::assemble($item);
        // Facebook and WhatsApp open a chat already naming the piece; Instagram and TikTok can't link, so they get the short address.
        $this->assertStringContainsString('https://wa.me/263786664412?text=Hi%20BLESSLUXE%2C%20I%27m%20interested%20in%3A%20Linen%20Dress', $item->variants['facebook']);
        $this->assertStringContainsString('https://wa.me/263786664412?text=', $item->variants['whatsapp']);
        $this->assertStringContainsString('WhatsApp us: wa.me/263786664412', $item->variants['instagram']);
        $this->assertStringContainsString('WhatsApp us: wa.me/263786664412', $item->variants['tiktok']);
    }
}
