<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Services\FittingRoom;
use App\Services\StoreCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Fitting Room charges store credit for every picture it makes. These pin
 * the money: paid before the model is asked, given back when no picture comes,
 * never made without funds — and the rules about whose photo it may be.
 */
class FittingRoomTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** What the photo check answers, and whether the picture call works. */
    private array $look = ['people' => 1, 'adult' => true, 'visible' => true, 'real' => true];
    private bool $renders = true;
    private int $images = 0;
    private bool $clipDone = false;
    private array $falBody = [];
    private bool $falFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'services.google_ai.key' => 'k', 'services.fal.key' => 'fal-test']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        // ONE fake for every model call (Laravel runs every stub for each request).
        Http::fake(function ($request) {
            // fal's queue (the other video engines): started, done, then the clip itself.
            if (str_contains($request->url(), 'queue.fal.run')) {
                if ($request->method() === 'POST') { $this->falBody = $request->data(); return Http::response(['request_id' => 'fal_1', 'status_url' => 'https://queue.fal.run/x/requests/fal_1/status', 'response_url' => 'https://queue.fal.run/x/requests/fal_1']); }

                if ($this->falFails && ! str_ends_with($request->url(), '/status')) return Http::response(['detail' => 'The model refused it.'], 422);

                return Http::response(str_ends_with($request->url(), '/status') ? ['status' => $this->clipDone ? 'COMPLETED' : 'IN_PROGRESS'] : (isset($this->falBody['image_urls']) && ! isset($this->falBody['duration']) ? ['images' => [['url' => 'https://v3.fal.media/files/fit.png']]] : ['video' => ['url' => 'https://v3.fal.media/files/clip.mp4']]));
            }
            if (str_contains($request->url(), 'fal.media')) return Http::response(str_ends_with($request->url(), '.png') ? base64_decode(self::PNG) : 'FAL-MP4');
            if (str_contains(json_encode($request->data()), 'responseModalities')) {
                $this->images++;

                return $this->renders
                    ? Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => self::PNG]]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 1290]])
                    : Http::response(['error' => ['message' => 'no']], 500);
            }

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->look)]]]]], 'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 20]]);
        });

        foreach (['cust_1' => 'Rudo', 'cust_2' => 'Tendai'] as $id => $name) {
            DB::table('customers')->insert(['id' => $id, 'email' => "$id@test.test", 'password' => bcrypt('x'), 'first_name' => $name, 'last_name' => 'Moyo', 'loyalty_points' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->piece('prod_1', 'Linen dress', 'Women');
        StoreCredit::setConfig(['enabled' => true]);
        // Most tests are about the quick engine; the queued one is chosen where it is what's tested.
        FittingRoom::setConfig(['picture_engine' => 'google']);
        // The tests' own prices, so the shop's defaults can change without rewriting every sum here.
        FittingRoom::setConfig(['price_cents' => 50, 'video_prices' => ['google' => 100, 'h3' => 120, 'horse' => 200, 'seedance' => 350]]);
    }

    private function piece(string $id, string $title, string $heading, array $meta = []): void
    {
        $h = strtolower($heading);
        DB::table('headings')->insertOrIgnore(['id' => "h_$h", 'name' => $heading, 'handle' => $h, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insertOrIgnore(['id' => "c_$h", 'heading_id' => "h_$h", 'name' => 'Dresses', 'handle' => "$h-dresses", 'created_at' => now(), 'updated_at' => now()]);
        $thumb = \App\Services\Media::put('products', 'png', base64_decode(self::PNG));
        DB::table('products')->insert(['id' => $id, 'title' => $title, 'handle' => $id, 'status' => 'published', 'thumbnail' => $thumb, 'metadata' => json_encode($meta), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_catalogue_map')->insert(['product_id' => $id, 'catalogue_id' => "c_$h"]);
    }

    private function as(string $id): static { Auth::forgetGuards(); return $this->actingAs(Customer::find($id), 'customer'); }

    private function photo(string $customer = 'cust_1'): string
    {
        return $this->as($customer)->post('/api/account/fitting-room/photos', ['photo' => UploadedFile::fake()->image('me.jpg', 600, 800), 'confirm' => '1'], ['Accept' => 'application/json'])
            ->assertOk()->json('photo.id');
    }

    private function fund(string $customer, int $cents): void { StoreCredit::credit($customer, $cents, 'topup', 'test:' . $customer . ':' . $cents . ':' . uniqid()); }

    #[Test]
    public function a_fitting_is_paid_from_store_credit_and_the_picture_is_kept(): void
    {
        $this->fund('cust_1', 200);
        $photo = $this->photo();

        $r = $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertOk();

        $this->assertSame(150, StoreCredit::balance('cust_1'));
        $this->assertSame('$1.50', $r->json('credit.balance_label'));
        $this->assertNotEmpty($r->json('result.url'));
        $this->assertSame('Linen dress', $r->json('result.pieces.0.title'));
        $this->assertSame(1, $this->images);
        // What it cost us is on the books under its own name.
        $this->assertGreaterThan(0, (float) DB::table('ai_usage_logs')->where('surface', 'fitting_room')->sum('cost'));

        // Saved, downloaded, and "try again" is a second, paid fitting.
        $id = $r->json('result.id');
        $this->as('cust_1')->putJson("/api/account/fitting-room/results/$id", ['saved' => true])->assertOk()->assertJsonPath('result.saved', true);
        $this->as('cust_1')->get("/api/account/fitting-room/results/$id/download")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertOk();
        $this->assertSame(100, StoreCredit::balance('cust_1'));
    }

    #[Test]
    public function without_the_funds_nothing_is_made(): void
    {
        $this->fund('cust_1', 30);
        $photo = $this->photo();

        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])
            ->assertStatus(402)->assertJsonPath('needs', 'funds');

        $this->assertSame(0, $this->images);
        $this->assertSame(30, StoreCredit::balance('cust_1'));
        $this->assertSame(0, DB::table('fittings')->count());
    }

    private function verify(string $customer): void { DB::table('customers')->where('id', $customer)->update(['email_verified_at' => now()]); }

    #[Test]
    public function while_store_credit_is_off_only_the_free_ai_credit_can_pay(): void
    {
        $this->fund('cust_1', 500);
        $photo = $this->photo();
        StoreCredit::setConfig(['enabled' => false]);

        // No free credit (the email isn't confirmed) and store credit is off: nothing is made.
        $fit = fn () => $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']]);
        $fit()->assertStatus(402)->assertJsonPath('needs', 'funds');
        $this->assertSame(0, $this->images);
        $this->as('cust_1')->getJson('/api/account/fitting-room')->assertJsonPath('credit.verify_for', '$1.00')->assertJsonPath('credit.free', 0);

        // Confirmed: the welcome dollar arrives and pays for two fittings at 50c, then it is used up.
        $this->verify('cust_1');
        $this->as('cust_1')->getJson('/api/account/fitting-room')->assertJsonPath('credit.free', 100)->assertJsonPath('credit.enabled', false)->assertJsonPath('credit.verify_for', null);
        $fit()->assertOk();
        $fit()->assertOk();
        $fit()->assertStatus(402);
        $this->assertSame(2, $this->images);
        $this->assertSame(0, \App\Services\AiCredit::balance('cust_1'));
        // The money they paid in was never touched.
        $this->assertSame(500, StoreCredit::balance('cust_1'));
    }

    #[Test]
    public function free_ai_credit_is_given_once_spent_first_and_given_back_the_way_it_came(): void
    {
        \App\Services\AiCredit::setConfig(['welcome_cents' => 30]);
        $this->verify('cust_1');
        $this->fund('cust_1', 200);
        $photo = $this->photo();
        $fit = fn () => $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']]);

        // 50c: 30 free + 20 of their own.
        $id = $fit()->assertOk()->json('result.id');
        $this->assertSame(0, \App\Services\AiCredit::balance('cust_1'));
        $this->assertSame(180, StoreCredit::balance('cust_1'));
        $this->assertSame(30, (int) DB::table('fittings')->where('id', $id)->value('free_cents'));
        // Given once: raising the amount later, or asking again, gives nothing more.
        \App\Services\AiCredit::setConfig(['welcome_cents' => 500]);
        $this->assertSame(0, \App\Services\AiCredit::balance('cust_1'));
        $this->assertSame(1, DB::table('ai_credit_ledger')->where('reason', 'welcome')->count());

        // Only the 20c they really paid is income; the free part is not.
        $report = \App\Services\AiProfit::report('month');
        $this->assertSame(20, $report['rows'][0]['income_cents']);
        $this->assertSame('$0.30', $report['free']['used']);

        // A failed fitting gives each part back where it came from.
        DB::table('customers')->where('id', 'cust_1')->update(['ai_credit' => 10]);
        $this->renders = false;
        $fit()->assertStatus(422);
        $this->assertSame(10, (int) DB::table('customers')->where('id', 'cust_1')->value('ai_credit'));
        $this->assertSame(180, StoreCredit::balance('cust_1'));
    }

    #[Test]
    public function free_ai_credit_has_no_way_in_or_out_but_the_ai(): void
    {
        // The whole surface: it is given by the shop and spent on AI. No route tops it up, sends it or pays an order with it.
        $routes = collect(app('router')->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($u) => str_contains($u, 'ai-credit') || str_contains($u, 'ai_credit'))->values()->all();
        $this->assertSame([], $routes);
        // Staff can only set the welcome amount inside its bounds.
        $this->assertSame(500, \App\Services\AiCredit::setConfig(['welcome_cents' => 99999])['welcome_cents']);
    }

    #[Test]
    public function a_picture_can_be_made_by_the_other_engine_which_is_waited_for(): void
    {
        FittingRoom::$pictureWait = 0;
        $this->fund('cust_1', 200);
        $photo = $this->photo();
        // Who makes the picture is staff's choice; the page is never told.
        FittingRoom::setConfig(['picture_engine' => 'best']);
        $this->assertSame('seedream', FittingRoom::pictureEngine());
        $state = $this->as('cust_1')->getJson('/api/account/fitting-room')->assertJsonMissingPath('picture_engines')->getContent();
        foreach (['Seedream', 'seedream', 'Google', 'MiniMax', 'Seedance', 'Happy Horse'] as $name) $this->assertStringNotContainsString($name, $state);

        // Paid when it starts; not there yet, so the page is told to keep asking.
        $r = $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertOk()->assertJsonPath('result.status', 'making');
        $id = $r->json('result.id');
        $this->assertSame(150, StoreCredit::balance('cust_1'));
        $this->assertSame(0, $this->images, 'Google was not asked for the picture');
        $this->assertCount(2, $this->falBody['image_urls']);
        $this->assertStringContainsString('change ONLY the clothes of the person in Figure 1', $this->falBody['prompt']);
        $this->assertStringContainsString('Linen dress (Figure 2)', $this->falBody['prompt']);
        $this->assertStringContainsString('never its model', $this->falBody['prompt']);
        $this->as('cust_1')->getJson('/api/account/fitting-room')->assertJsonPath('pending.0', $id)->assertJsonCount(0, 'results');
        $this->as('cust_1')->getJson("/api/account/fitting-room/results/$id")->assertOk()->assertJsonPath('result.status', 'making');
        // Somebody else can't ask after it.
        $this->as('cust_2')->getJson("/api/account/fitting-room/results/$id")->assertStatus(404);

        // There: kept once, its cost on the books once, however often the page asks.
        $this->clipDone = true;
        $d = $this->as('cust_1')->getJson("/api/account/fitting-room/results/$id")->assertOk()->assertJsonPath('result.status', 'ready')->assertJsonMissingPath('result.engine');
        $this->assertNotEmpty($d->json('result.url'));
        $this->assertCount(1, $d->json('results'));
        $this->as('cust_1')->getJson("/api/account/fitting-room/results/$id")->assertOk();
        $this->assertSame(1, DB::table('ai_usage_logs')->where('surface', 'fitting_room')->where('kind', 'image')->count());
        $this->assertSame(150, StoreCredit::balance('cust_1'));
        FittingRoom::$pictureWait = null;
    }

    #[Test]
    public function a_queued_picture_that_fails_or_never_comes_gives_the_money_back_once(): void
    {
        FittingRoom::$pictureWait = 0;
        FittingRoom::setConfig(['picture_engine' => 'seedream']);
        $this->fund('cust_1', 200);
        $photo = $this->photo();

        // Never comes: given up on after a few minutes.
        $id = $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertOk()->json('result.id');
        $this->assertSame(150, StoreCredit::balance('cust_1'));
        $this->travel(FittingRoom::PICTURE_GIVE_UP + 1)->minutes();
        $this->as('cust_1')->getJson("/api/account/fitting-room/results/$id")->assertOk()->assertJsonPath('result.status', 'failed');
        $this->as('cust_1')->getJson("/api/account/fitting-room/results/$id")->assertOk();
        $this->assertSame(200, StoreCredit::balance('cust_1'));

        // Refused by the model: the same.
        $this->clipDone = true; $this->falFails = true;
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertStatus(422);
        $this->assertSame(200, StoreCredit::balance('cust_1'));

        // Staff can send every picture to the quick engine instead.
        FittingRoom::setConfig(['picture_engine' => 'google']);
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertOk()->assertJsonPath('result.status', 'ready');
        $this->assertSame(1, $this->images);
        FittingRoom::$pictureWait = null;
    }

    #[Test]
    public function a_fitting_that_fails_gives_the_money_back(): void
    {
        $this->fund('cust_1', 100);
        $photo = $this->photo();
        $this->renders = false;

        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertStatus(422);

        $this->assertSame(100, StoreCredit::balance('cust_1'));
        $this->assertSame('failed', DB::table('fittings')->value('status'));
        $this->assertSame([], $this->as('cust_1')->getJson('/api/account/fitting-room')->json('results'));
    }

    #[Test]
    public function a_photo_must_be_one_adult_and_be_confirmed(): void
    {
        // No tick, no photo.
        $this->as('cust_1')->post('/api/account/fitting-room/photos', ['photo' => UploadedFile::fake()->image('me.jpg')], ['Accept' => 'application/json'])->assertStatus(422);

        $this->look['adult'] = false;
        $this->as('cust_1')->post('/api/account/fitting-room/photos', ['photo' => UploadedFile::fake()->image('me.jpg'), 'confirm' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error', "The Fitting Room is for adults only, so we can't use that photo.");

        $this->look = ['people' => 2, 'adult' => true, 'visible' => true];
        $this->as('cust_1')->post('/api/account/fitting-room/photos', ['photo' => UploadedFile::fake()->image('me.jpg'), 'confirm' => '1'], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, DB::table('fitting_photos')->count());
        // A refused photo is not left in storage.
        $this->assertSame([], Storage::disk('public')->allFiles('fitting'));
    }

    #[Test]
    public function childrens_pieces_are_never_offered_or_fitted_and_series_pieces_are(): void
    {
        $this->piece('prod_kid', 'Party frock', 'Children');
        $this->piece('prod_series', 'Series suit', 'Men', ['created_by' => 'quick_series']);
        $this->fund('cust_1', 500);
        $photo = $this->photo();

        $pieces = collect($this->as('cust_1')->getJson('/api/account/fitting-room/pieces')->assertOk()->json('pieces'));
        $this->assertEqualsCanonicalizing(['prod_1', 'prod_series'], $pieces->pluck('id')->all());
        $this->assertTrue($pieces->firstWhere('id', 'prod_series')['series']);

        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_kid']])->assertStatus(422);
        $this->assertSame(0, $this->images);
        $this->assertSame(500, StoreCredit::balance('cust_1'));
    }

    #[Test]
    public function photos_and_fittings_are_the_customers_own(): void
    {
        $this->fund('cust_1', 100);
        $photo = $this->photo('cust_1');
        $id = $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->json('result.id');

        // Someone else can't fit on it, see it, download it, save it or delete it.
        $this->fund('cust_2', 100);
        $this->as('cust_2')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertStatus(422);
        $this->assertSame([], $this->as('cust_2')->getJson('/api/account/fitting-room')->json('photos'));
        $this->as('cust_2')->get("/api/account/fitting-room/results/$id/download")->assertNotFound();
        $this->as('cust_2')->deleteJson("/api/account/fitting-room/results/$id")->assertOk();
        $this->as('cust_2')->deleteJson("/api/account/fitting-room/photos/$photo")->assertOk();
        $this->assertSame(1, DB::table('fittings')->count());
        $this->assertSame(1, DB::table('fitting_photos')->count());
        $this->assertSame(100, StoreCredit::balance('cust_2'));

        // And a visitor has nothing but the price.
        Auth::forgetGuards();
        $this->app['auth']->guard('customer')->logout();
        $this->getJson('/api/store/fitting-room')->assertOk()->assertJsonPath('price_label', '$0.50');
    }

    #[Test]
    public function a_look_changes_the_setting_never_the_person(): void
    {
        $mine = FittingRoom::prompt([[\App\Models\Product::find('prod_1'), []]], 'mine');
        $studio = FittingRoom::prompt([[\App\Models\Product::find('prod_1'), []]], 'studio');
        $this->assertStringContainsString('the whole background, framing and lighting', $mine);
        $this->assertStringContainsString("photographer's studio", $studio);
        $this->assertStringContainsString('not a lookalike', $studio);

        $this->fund('cust_1', 100);
        $photo = $this->photo();
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1'], 'look' => 'studio'])->assertOk()->assertJsonPath('result.look', 'studio');
        // A look we don't have is the plain one, not an error.
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1'], 'look' => 'the-moon'])->assertOk()->assertJsonPath('result.look', 'mine');
    }

    #[Test]
    public function a_video_of_a_fitting_is_paid_at_its_engines_price_and_collected_when_ready(): void
    {
        $this->fund('cust_1', 300);
        $photo = $this->photo();
        $fit = $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->json('result.id');   // 50c

        // The page is offered every engine this server can use, each at its own price — never our cost.
        $engines = collect($this->as('cust_1')->getJson('/api/account/fitting-room')->json('videos.engines'));
        $this->assertSame(['standard', 'smooth', 'lifelike', 'cinema'], $engines->pluck('id')->all());
        $this->assertSame(['Standard', 'Smooth', 'Lifelike', 'Cinema'], $engines->pluck('name')->all());
        $this->assertSame('$1.20', $engines->firstWhere('id', 'smooth')['price_label']);
        $this->assertArrayNotHasKey('cost', $engines->first());

        $clip = $this->as('cust_1')->postJson('/api/account/fitting-room/videos', ['fitting_id' => $fit, 'engine' => 'smooth', 'move' => 'turn'])->assertOk()->assertJsonPath('clip.status', 'making')->assertJsonPath('clip.engine', 'Smooth')->json('clip.id');
        $this->assertSame(130, StoreCredit::balance('cust_1'));
        $this->assertStringContainsString('Image 1', $this->falBody['prompt']);
        $this->assertSame(5, $this->falBody['duration']);

        // Still being made: nothing changes. Done: the clip is stored, its cost is on the books, and it downloads.
        $this->as('cust_1')->getJson("/api/account/fitting-room/videos/$clip")->assertOk()->assertJsonPath('clip.status', 'making');
        $this->clipDone = true;
        $this->as('cust_1')->getJson("/api/account/fitting-room/videos/$clip")->assertOk()->assertJsonPath('clip.status', 'ready');
        $this->assertEqualsWithDelta(0.40, (float) DB::table('ai_usage_logs')->where('surface', 'fitting_room')->where('kind', 'video')->value('cost'), 0.001);
        $this->as('cust_1')->get("/api/account/fitting-room/videos/$clip/download")->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->assertSame(130, StoreCredit::balance('cust_1'));

        // Not somebody else's to see; and without the funds none is started.
        $this->as('cust_2')->getJson("/api/account/fitting-room/videos/$clip")->assertNotFound();
        $this->as('cust_1')->postJson('/api/account/fitting-room/videos', ['fitting_id' => $fit, 'engine' => 'seedance', 'move' => 'walk'])->assertStatus(402)->assertJsonPath('needs', 'funds');
        $this->assertSame(1, DB::table('fitting_videos')->count());
    }

    #[Test]
    public function a_video_that_is_given_up_on_gives_the_money_back(): void
    {
        $this->fund('cust_1', 300);
        $fit = $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $this->photo(), 'product_ids' => ['prod_1']])->json('result.id');
        $clip = $this->as('cust_1')->postJson('/api/account/fitting-room/videos', ['fitting_id' => $fit, 'engine' => 'horse', 'move' => 'pose'])->assertOk()->json('clip.id');
        $this->assertSame(50, StoreCredit::balance('cust_1'));

        $this->travel(20)->minutes();
        $this->as('cust_1')->getJson("/api/account/fitting-room/videos/$clip")->assertOk()->assertJsonPath('clip.status', 'failed');
        $this->as('cust_1')->getJson("/api/account/fitting-room/videos/$clip")->assertOk();
        $this->assertSame(250, StoreCredit::balance('cust_1'));
    }

    #[Test]
    public function staff_set_the_price_inside_its_bounds(): void
    {
        $this->getJson('/api/admin/fitting-room')->assertUnauthorized();
        $admin = $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => bcrypt('secret')]), 'web');

        $admin->putJson('/api/admin/fitting-room', ['price_cents' => 75])->assertOk()->assertJsonPath('settings.price_cents', 75);
        $admin->putJson('/api/admin/fitting-room', ['price_cents' => 5])->assertStatus(422);
        $this->assertSame(75, FittingRoom::settings()['price_cents']);
        $admin->putJson('/api/admin/fitting-room', ['video_prices' => ['seedance' => 400]])->assertOk()->assertJsonPath('settings.video_prices.seedance', 400)->assertJsonPath('settings.video_prices.h3', 120);
        $admin->putJson('/api/admin/fitting-room', ['video_prices' => ['h3' => 10]])->assertStatus(422);
    }

    #[Test]
    public function staff_see_what_the_ai_took_in_against_what_it_cost(): void
    {
        $this->fund('cust_1', 400);
        $photo = $this->photo();
        $fit = $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->json('result.id');      // paid 50c
        $clip = $this->as('cust_1')->postJson('/api/account/fitting-room/videos', ['fitting_id' => $fit, 'engine' => 'h3', 'move' => 'turn'])->json('clip.id');   // paid $1.20
        $this->clipDone = true;
        $this->as('cust_1')->getJson("/api/account/fitting-room/videos/$clip")->assertJsonPath('clip.status', 'ready');
        // A fitting that fails is refunded: no income from it.
        $this->renders = false;
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1']])->assertStatus(422);

        Auth::forgetGuards();
        $this->getJson('/api/admin/ai-profit')->assertUnauthorized();
        $r = $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => bcrypt('secret')]), 'web')->getJson('/api/admin/ai-profit')->assertOk()->json();

        $rows = collect($r['rows'])->keyBy('name');
        $this->assertSame([1, '$0.50'], [$rows['Fittings (pictures)']['count'], $rows['Fittings (pictures)']['income']]);
        $this->assertSame(['$1.20', '$0.40', '$0.80', 67], [$rows['Videos · MiniMax H3 Max Turbo']['income'], $rows['Videos · MiniMax H3 Max Turbo']['cost'], $rows['Videos · MiniMax H3 Max Turbo']['profit'], $rows['Videos · MiniMax H3 Max Turbo']['margin']]);
        $this->assertSame('$1.70', $r['total']['income']);
        $cost = (float) DB::table('ai_usage_logs')->where('surface', 'fitting_room')->sum('cost');
        $this->assertEqualsWithDelta(1.70 - $cost, $r['total']['profit_value'], 0.01);
        $this->assertCount(6, $r['by_month']);
        $this->assertEqualsWithDelta(1.70, end($r['by_month'])['income'], 0.001);
    }

    #[Test]
    public function there_are_fifty_settings_and_each_only_changes_the_place(): void
    {
        $this->assertCount(50, FittingRoom::LOOKS);
        foreach (FittingRoom::LOOKS as $id => $l) {
            $this->assertLessThanOrEqual(20, strlen($id));
            $this->assertContains($l['group'], FittingRoom::GROUPS);
            if ($id === 'mine') continue;
            $this->assertStringContainsString('lens', $l['scene'], "$id says how it is shot");
            $this->assertDoesNotMatchRegularExpression('/\\b(she|her|his|woman|man|girl|boy|child|model)\\b/i', $l['scene'], "$id describes a place, not a person");
        }
        $offer = $this->getJson('/api/store/fitting-room')->assertOk()->assertJsonCount(50, 'looks')->assertJsonPath('custom.id', 'custom');
        $this->assertArrayNotHasKey('scene', $offer->json('looks.5'));
        $beach = FittingRoom::prompt([[\App\Models\Product::find('prod_1'), []]], 'beach');
        $this->assertStringContainsString('golden hour', $beach);
        $this->assertStringContainsString('Nobody else is in the picture', $beach);
        $this->assertStringContainsString('not a lookalike', FittingRoom::editPrompt([[\App\Models\Product::find('prod_1'), []]], 'paris'));
    }

    #[Test]
    public function a_setting_in_their_own_words_is_tidied_first_and_a_refusal_costs_nothing(): void
    {
        $this->fund('cust_1', 100);
        $photo = $this->photo();

        // Too little to go on: nothing is asked of the model and nothing is charged.
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1'], 'look' => 'custom', 'words' => 'sea'])->assertStatus(422);

        // Something we don't make: told why, in the model's words, still nothing charged.
        $this->look = ['ok' => false, 'why' => 'We can only change the place, not add other people.'];
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1'], 'look' => 'custom', 'words' => 'standing next to a famous singer'])
            ->assertStatus(422)->assertJsonPath('error', 'We can only change the place, not add other people.');
        $this->assertSame(100, StoreCredit::balance('cust_1'));
        $this->assertSame(0, $this->images);

        // A place: the tidied scene is what the picture is made from, and the fitting keeps their words.
        $this->look = ['ok' => true, 'scene' => 'a balcony over the sea at sunset, white curtains moving in the wind, the water glowing far below. Full-frame camera, 50mm lens at f/2'];
        $this->as('cust_1')->postJson('/api/account/fitting-room/fit', ['photo_id' => $photo, 'product_ids' => ['prod_1'], 'look' => 'custom', 'words' => 'a balcony over the sea at sunset'])
            ->assertOk()->assertJsonPath('result.look', 'custom')->assertJsonPath('result.words', 'a balcony over the sea at sunset')->assertJsonMissingPath('result.scene');
        $this->assertSame(50, StoreCredit::balance('cust_1'));
        $scene = DB::table('fittings')->where('look', 'custom')->value('scene');
        $this->assertStringContainsString('50mm lens', $scene);
        $this->assertStringContainsString('Nobody else is in the picture', $scene);
        $this->assertStringContainsString('balcony over the sea', FittingRoom::prompt([[\App\Models\Product::find('prod_1'), []]], $scene));
    }
}
