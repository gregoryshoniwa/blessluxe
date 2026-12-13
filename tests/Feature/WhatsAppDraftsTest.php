<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WhatsAppDrafts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A supplier's post forwarded to the shop's WhatsApp by a LINKED staff number becomes a draft series — nobody else's does. */
class WhatsAppDraftsTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = '263771112223';
    private array $sent = [];
    private int $luxe = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['filesystems.default' => 'local', 'app.url' => 'https://blessluxe.com', 'services.whatsapp' => array_merge((array) config('services.whatsapp'), [
            'token' => 'tok_test', 'phone_number_id' => '111', 'app_secret' => 'shh', 'luxe' => true,
        ])]);
        putenv('GOOGLE_AI_API_KEY=test');
        WhatsAppDrafts::$quiet = 0;
        $jpeg = $this->jpeg();
        $read = ['title' => 'Linen Two-Piece Suit', 'description' => 'Relaxed linen.', 'cost' => 60, 'single_price' => 85, 'currency' => 'USD',
            'supplier_name' => null, 'supplier_phone' => null, 'origin' => 'TR', 'size_runs' => [['46', '48', '50', '52']], 'catalogue_id' => null,
            'reference' => null, 'colours' => [], 'confidence_note' => null];

        // ONE fake for everything: Google's reader and LUXE, Meta's media and message sends.
        Http::fake(function ($request) use ($jpeg, $read) {
            $url = $request->url();
            if (str_contains($url, 'generativelanguage')) {
                $isLuxe = isset($request->data()['tools'][0]['functionDeclarations']) || isset($request->data()['tools'][0]['function_declarations']);
                if ($isLuxe) $this->luxe++;

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => $isLuxe ? 'Hello! How can I help?' : json_encode($read)]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]]);
            }
            if (str_contains($url, 'lookaside.test')) return Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']);
            if (str_ends_with($url, '/messages')) {
                if (($request->data()['type'] ?? '') === 'text') $this->sent[] = $request->data()['text']['body'];

                return Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]);
            }
            // A media handle → where its bytes are.
            return Http::response(['url' => 'https://lookaside.test/' . basename($url), 'file_size' => strlen($jpeg), 'mime_type' => 'image/jpeg']);
        });
    }

    private function jpeg(): string
    {
        $im = imagecreatetruecolor(40, 60);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 180, 150));
        ob_start();
        imagejpeg($im);

        return (string) ob_get_clean();
    }

    private function deliver(array $message, string $from = self::STAFF)
    {
        static $n = 0;
        $body = json_encode(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '111'],
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Greg']]],
            'messages' => [$message + ['from' => $from, 'id' => 'wamid.in.' . (++$n)]],
        ]]]]]]);

        return $this->call('POST', '/api/store/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'shh')], $body)->assertOk();
    }

    private function photo(string $id, ?string $caption = null): array
    {
        return ['type' => 'image', 'image' => array_filter(['id' => $id, 'mime_type' => 'image/jpeg', 'caption' => $caption])];
    }

    private function words(string $text): array
    {
        return ['type' => 'text', 'text' => ['body' => $text]];
    }

    #[Test]
    public function only_a_linked_staff_number_drafts_and_a_forwarded_post_becomes_one_unpublished_series(): void
    {
        // A customer's photo with a price in its caption is a customer's photo.
        $this->deliver($this->photo('m0', 'Seri $60 46-52'), '263779999999');
        $this->assertSame(0, DB::table('products')->count());

        // Staff make the one-time words on the admin page, and send them from their own phone.
        $admin = User::factory()->create(['name' => 'Owner']);
        $this->actingAs($admin, 'web');
        $link = $this->postJson('/api/admin/quick/whatsapp/drafts/link')->assertOk()->json();
        $this->assertMatchesRegularExpression('/DRAFT-[A-Z0-9]{8}/', $link['words']);
        $this->deliver($this->words($link['words']));
        $this->assertStringContainsString('Linked to Owner', end($this->sent));
        $this->assertSame('+' . self::STAFF, $this->getJson('/api/admin/quick/whatsapp/drafts')->assertOk()->json('linked.0.phone'));
        // The code works once: someone else sending it is told it has expired, and is not linked.
        $this->deliver($this->words($link['words']), '263778888888');
        $this->assertStringContainsString('expired', end($this->sent));
        $this->assertSame(1, DB::table('whatsapp_staff_numbers')->count());

        // With no photos waiting, their words are still a chat with LUXE.
        $this->luxe = 0;
        $this->deliver($this->words('hello, what suits do you have?'));
        $this->assertSame(1, $this->luxe);

        // As posts really arrive: the photos one message each, then the words on their own.
        $this->deliver($this->photo('m1'));
        $this->assertStringContainsString('Got 1 photo', end($this->sent));
        $this->deliver($this->photo('m2'));
        $this->assertSame(0, DB::table('products')->count());
        $this->deliver($this->words("PRICE = 60 \$\nSIZE = 46-48-50-52"));
        $this->assertSame(1, $this->luxe);                                  // those words were the post's, not a question for LUXE

        $p = DB::table('products')->where('title', 'Linen Two-Piece Suit')->first();
        $this->assertNotNull($p);
        $this->assertSame('draft', $p->status);
        $this->assertSame(0, DB::table('pack_campaigns')->count());         // nothing is on sale
        $this->assertSame(2, DB::table('product_images')->where('product_id', $p->id)->count());
        $this->assertSame($admin->id, json_decode($p->metadata, true)['whatsapp_forward']['by']);
        $said = end($this->sent);
        $this->assertStringContainsString('Draft saved — not on sale', $said);
        $this->assertStringContainsString('https://blessluxe.com/admin/quick?edit=' . $p->id, $said);
        $this->assertNull(DB::table('whatsapp_staff_numbers')->value('batch'));

        // A photo whose caption has the words is a whole post in one message.
        $this->deliver($this->photo('m3', 'Seri $60 46-52'));
        $this->assertSame(2, DB::table('products')->where('status', 'draft')->where('title', 'Linen Two-Piece Suit')->count());

        // CANCEL clears photos that are waiting; UNLINK ends it, from the phone or the page.
        $this->deliver($this->photo('m4'));
        $this->deliver($this->words('cancel'));
        $this->assertNull(DB::table('whatsapp_staff_numbers')->value('batch'));
        $this->deliver($this->words('UNLINK'));
        $this->assertSame(0, DB::table('whatsapp_staff_numbers')->count());
        $before = DB::table('products')->count();
        $this->deliver($this->photo('m5', 'Seri $60 46-52'));
        $this->assertSame($before, DB::table('products')->count());
    }

    #[Test]
    public function photos_left_without_words_are_drafted_by_the_sweep_and_a_leaver_no_longer_drafts(): void
    {
        $admin = User::factory()->create(['name' => 'Owner', 'is_active' => true]);
        DB::table('whatsapp_staff_numbers')->insert(['phone' => self::STAFF, 'user_id' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->deliver($this->photo('m1'));
        $this->assertSame(0, WhatsAppDrafts::sweep());                      // not yet
        DB::table('whatsapp_staff_numbers')->update(['batch_at' => now()->subMinutes(10)]);
        $this->assertSame(1, WhatsAppDrafts::sweep());
        $this->assertSame(1, DB::table('products')->where('status', 'draft')->count());

        // Their account is switched off: the number is forgotten and the photo is just a photo.
        $admin->forceFill(['is_active' => false])->save();
        $this->deliver($this->photo('m2', 'Seri $60 46-52'));
        $this->assertSame(1, DB::table('products')->count());
        $this->assertSame(0, DB::table('whatsapp_staff_numbers')->count());
    }

    #[Test]
    public function an_affiliate_links_their_whatsapp_and_a_forward_becomes_a_draft_of_their_own_piece_to_approve_on_their_dashboard(): void
    {
        DB::table('customers')->insert(['id' => 'cust_jane', 'email' => 'jane@test.test', 'password' => bcrypt('x'), 'first_name' => 'Jane', 'last_name' => 'Moyo', 'loyalty_points' => 0, 'created_at' => now(), 'updated_at' => now()]);
        \App\Models\Affiliate::create(['id' => 'aff_1', 'code' => 'JANE10', 'email' => 'jane@test.test', 'first_name' => 'Jane', 'commission_rate' => 20, 'status' => 'active', 'customer_id' => 'cust_jane']);
        \App\Services\AffiliateOwn::setConfig(['enabled' => true, 'ai_cents' => 10]);
        \App\Services\StoreCredit::setConfig(['enabled' => true]);
        \App\Services\StoreCredit::credit('cust_jane', 100, 'topup', 'test:1');
        $jane = fn () => $this->actingAs(\App\Models\Customer::find('cust_jane'), 'customer');
        $phone = '263774445556';

        $this->assertNull($jane()->getJson('/api/account/affiliate/own')->json('whatsapp.linked'));
        $link = $jane()->postJson('/api/account/affiliate/own/whatsapp/link')->assertOk()->json();
        $this->deliver($this->words($link['words']), $phone);
        $this->assertStringContainsString('Linked to your BLESSLUXE shop', end($this->sent));
        $this->assertSame('+' . $phone, $jane()->getJson('/api/account/affiliate/own')->json('whatsapp.linked'));

        // A photo with its caption → HER draft, at her markup, her supplier, 10 cents of her credit.
        $this->deliver($this->photo('a1', "Seri \$60\n46-48-50-52"), $phone);
        $p = DB::table('products')->where('owner_affiliate_id', 'aff_1')->first();
        $this->assertSame('draft', $p->status);
        $this->assertSame(7800, (int) DB::table('variant_prices as vp')->join('product_variants as v', 'v.id', '=', 'vp.variant_id')->where('v.product_id', $p->id)->min('vp.amount'));   // $60 + 30%
        $this->assertSame('aff_1', DB::table('suppliers')->where('id', $p->supplier_id)->value('affiliate_id'));
        $this->assertSame(90, \App\Services\StoreCredit::balance('cust_jane'));
        $this->assertStringContainsString('https://blessluxe.com/affiliate/JANE10/dashboard?tab=own&drafts=1', end($this->sent));

        // It waits in HER drafts, not the shop's; she publishes it from her dashboard, as hers.
        $this->assertSame(1, $jane()->getJson('/api/account/affiliate/own/drafts')->json('total'));
        $admin = User::factory()->create();
        $this->actingAs($admin, 'web');
        $this->assertSame(0, $this->getJson('/api/admin/quick/drafts')->json('total'));
        $this->assertSame([], $this->getJson('/api/admin/quick/whatsapp/drafts')->json('linked'));   // staff's list never shows an affiliate's number
        $jane()->postJson("/api/account/affiliate/own/drafts/{$p->id}/publish")->assertOk();
        $this->assertSame(['aff_1'], DB::table('pack_campaigns')->pluck('owner_affiliate_id')->unique()->values()->all());

        // A photo she sends with no words is never drafted (or charged) by itself.
        $this->deliver($this->photo('a2'), $phone);
        DB::table('whatsapp_staff_numbers')->update(['batch_at' => now()->subMinutes(10)]);
        $this->assertSame(0, WhatsAppDrafts::sweep());
        $this->assertSame(90, \App\Services\StoreCredit::balance('cust_jane'));
        DB::table('whatsapp_staff_numbers')->update(['batch_at' => now()->subHours(2)]);
        WhatsAppDrafts::sweep();
        $this->assertNull(DB::table('whatsapp_staff_numbers')->value('batch'));

        // Own pieces switched off: her photos are a customer's again. Unlinking from the dashboard forgets the number.
        \App\Services\AffiliateOwn::setConfig(['enabled' => false]);
        $before = DB::table('products')->count();
        $this->deliver($this->photo('a3', 'Seri $50 S-XL'), $phone);
        $this->assertSame($before, DB::table('products')->count());
        $jane()->deleteJson('/api/account/affiliate/own/whatsapp')->assertOk();
        $this->assertSame(0, DB::table('whatsapp_staff_numbers')->count());
    }
}
