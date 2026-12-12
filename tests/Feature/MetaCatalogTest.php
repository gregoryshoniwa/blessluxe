<?php

namespace Tests\Feature;

use App\Services\MetaCatalog;
use App\Services\WhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The shop's catalogue as Meta reads it (the feed), and the same ids going out as
 * WhatsApp product cards — with links instead whenever Meta refuses a card.
 */
class MetaCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp' => array_merge((array) config('services.whatsapp'), [
            'token' => 'tok_test', 'phone_number_id' => '111', 'app_secret' => 'shh', 'verify_token' => 'v', 'luxe' => true, 'catalog_id' => 'cat_9',
        ]), 'app.url' => 'https://shop.test']);
        Cache::flush();

        DB::table('headings')->insert(['id' => 'h_w', 'name' => 'Women', 'handle' => 'women', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insert(['id' => 'c_d', 'heading_id' => 'h_w', 'name' => 'Dresses', 'handle' => 'dresses', 'created_at' => now(), 'updated_at' => now()]);

        // A piece sold singly, in Zimbabwe, two sizes (one sold out).
        $this->piece('prod_gown', 'Silk Gown & Sash', 'silk-gown', ['S' => 0, 'M' => 2], 9450);
        // A piece that exists only as a series, imported, with its shipping share.
        $this->piece('prod_suit', 'Linen Suit', 'linen-suit', ['38' => null, '40' => null], 6000, ['created_by' => 'quick_series', 'quick' => ['shipping' => 2400]], 'import');
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'prod_suit', 'title' => 'Linen Suit', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'SUIT1', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_slots')->insert(['id' => 'slot_38', 'pack_campaign_id' => 'camp_1', 'variant_id' => 'prod_suit_38', 'size_label' => '38', 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_slots')->insert(['id' => 'slot_40', 'pack_campaign_id' => 'camp_1', 'variant_id' => 'prod_suit_40', 'size_label' => '40', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);

        // Never in the feed: a draft, a piece with no photo, an affiliate's own piece, a closed series.
        $this->piece('prod_draft', 'Draft Dress', 'draft-dress', ['M' => 1], 5000, [], 'local', 'draft');
        $this->piece('prod_bare', 'No Photo Dress', 'no-photo', ['M' => 1], 5000, [], 'local', 'published', null);
        $this->piece('prod_own', 'Affiliate Dress', 'affiliate-dress', ['M' => 1], 5000);
        DB::table('products')->where('id', 'prod_own')->update(['owner_affiliate_id' => 'aff_x']);
        DB::table('pack_campaigns')->insert(['id' => 'camp_old', 'pack_definition_id' => 'def_1', 'public_code' => 'SUIT0', 'status' => 'closed', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function piece(string $id, string $title, string $handle, array $sizes, int $cents, array $meta = [], string $sourcing = 'local', string $status = 'published', ?string $photo = '/storage/products/x.jpg'): void
    {
        DB::table('products')->insert(['id' => $id, 'title' => $title, 'handle' => $handle, 'description' => '<p>Cut on the bias.</p>', 'thumbnail' => $photo, 'status' => $status, 'sourcing' => $sourcing, 'metadata' => json_encode($meta), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_catalogue_map')->insert(['product_id' => $id, 'catalogue_id' => 'c_d']);
        foreach ($sizes as $size => $stock) {
            DB::table('product_variants')->insert(['id' => "{$id}_{$size}", 'product_id' => $id, 'title' => (string) $size, 'manage_inventory' => $stock !== null, 'inventory_quantity' => (int) $stock, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('variant_prices')->insert(['id' => "vp_{$id}_{$size}", 'variant_id' => "{$id}_{$size}", 'currency_code' => 'usd', 'amount' => $cents, 'created_at' => now()]);
        }
    }

    private function inbound(array $message): void
    {
        $body = json_encode(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '111'],
            'contacts' => [['wa_id' => '263771234567', 'profile' => ['name' => 'Rudo']]],
            'messages' => [$message + ['from' => '263771234567', 'id' => 'wamid.in.' . uniqid()]],
        ]]]]]]);
        $this->call('POST', '/api/store/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'shh')], $body)->assertOk();
    }

    /** ONE callback for Meta and Gemini: Meta refuses product cards when told to. */
    private function fake(string $luxeSays, bool $refuseCards = false): void
    {
        Http::fake(function (Sent $r) use ($luxeSays, $refuseCards) {
            if (str_contains($r->url(), 'graph.facebook.com')) {
                if ($refuseCards && ($r->data()['type'] ?? '') === 'interactive') return Http::response(['error' => ['message' => 'Products not found in FB Catalog']], 400);

                return Http::response(['messages' => [['id' => 'wamid.out.' . uniqid()]]]);
            }

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $luxeSays]]]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5]]);
        });
    }

    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Sent $r) => str_contains($r->url(), 'graph.facebook.com') && isset($r->data()['to']))
            ->map(fn (Sent $r) => $r->data())->values()->all();
    }

    #[Test]
    public function the_feed_lists_what_is_on_sale_and_nothing_else(): void
    {
        $res = $this->get('/feeds/meta-catalog.xml')->assertOk();
        $this->assertStringContainsString('application/xml', $res->headers->get('Content-Type'));
        $xml = simplexml_load_string($res->getContent());
        $this->assertNotFalse($xml);
        $items = [];
        foreach ($xml->channel->item as $item) {
            $g = $item->children('http://base.google.com/ns/1.0');
            $items[(string) $g->id] = $g;
        }
        $this->assertEqualsCanonicalizing(['p-prod_gown', 's-camp_1'], array_keys($items));

        $gown = $items['p-prod_gown'];
        $this->assertSame('Silk Gown & Sash', (string) $gown->title);
        $this->assertSame('94.50 USD', (string) $gown->price);
        $this->assertSame('in stock', (string) $gown->availability);
        $this->assertSame('https://shop.test/shop/silk-gown', (string) $gown->link);
        $this->assertSame('https://shop.test/storage/products/x.jpg', (string) $gown->image_link);
        $this->assertSame('female', (string) $gown->gender);
        $this->assertSame('Women > Dresses', (string) $gown->product_type);
        $this->assertStringContainsString('Cut on the bias. Sizes: S, M.', (string) $gown->description);
        $this->assertStringNotContainsString('<p>', (string) $gown->description);

        // A series: its own page, the rule in words, the shipping said, never a stale count and never "free".
        $suit = $items['s-camp_1'];
        $this->assertSame('https://shop.test/shop/series/SUIT1', (string) $suit->link);
        $this->assertSame('60.00 USD', (string) $suit->price);
        $this->assertStringContainsString('(series)', (string) $suit->title);
        $this->assertStringContainsString('pays nothing until every size is taken', (string) $suit->description);
        $this->assertStringContainsString('Sizes open: 40.', (string) $suit->description);
        $this->assertStringContainsString('Shipping ($24.00) is added at checkout.', (string) $suit->description);
        $this->assertStringNotContainsStringIgnoringCase('free', $res->getContent());
        $this->assertStringNotContainsString('1 of 2', $res->getContent());

        // Sold out everywhere → still listed, as out of stock (so Meta hides it instead of keeping an old copy).
        DB::table('product_variants')->where('product_id', 'prod_gown')->update(['inventory_quantity' => 0]);
        MetaCatalog::forget();
        $this->assertStringContainsString('<g:availability>out of stock</g:availability>', $this->get('/feeds/meta-catalog.xml')->getContent());
    }

    #[Test]
    public function an_id_is_only_ever_ours_and_only_while_on_sale(): void
    {
        $this->assertSame('/shop/silk-gown', MetaCatalog::find('p-prod_gown')['path']);
        $this->assertSame('s-camp_1', MetaCatalog::idForPath('/shop/series/SUIT1'));
        $this->assertSame('p-prod_gown', MetaCatalog::idForPath('/shop/silk-gown'));
        foreach (['p-prod_draft', 'p-prod_own', 'p-prod_bare', 'p-prod_suit', 's-camp_old', 'x-1', '', 'p-../../etc'] as $bad) $this->assertNull(MetaCatalog::find($bad), $bad);
        $this->assertNull(MetaCatalog::idForPath('/shop/linen-suit'));   // series-only: it has no single card
        $this->assertNull(MetaCatalog::idForPath('/shop/series/SUIT0'));
    }

    #[Test]
    public function luxe_sends_the_pieces_she_points_to_as_cards(): void
    {
        $this->fake('This one is lovely: https://shop.test/shop/silk-gown — or join the series at /shop/series/SUIT1');
        $this->inbound(['type' => 'text', 'text' => ['body' => 'Show me something for a wedding']]);

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertSame('text', $sent[0]['type']);
        $this->assertSame('product_list', $sent[1]['interactive']['type']);
        $this->assertSame('cat_9', $sent[1]['interactive']['action']['catalog_id']);
        $this->assertSame(['p-prod_gown', 's-camp_1'], array_column($sent[1]['interactive']['action']['sections'][0]['product_items'], 'product_retailer_id'));
        // The inbox shows what the card was, read from our own records.
        $this->assertStringContainsString('Silk Gown & Sash — $94.50', DB::table('whatsapp_messages')->where('kind', 'products')->value('body'));
    }

    #[Test]
    public function one_piece_is_a_single_card_and_no_catalogue_means_links_as_before(): void
    {
        $this->fake('Have a look: https://shop.test/shop/silk-gown');
        $this->inbound(['type' => 'text', 'text' => ['body' => 'A gown?']]);
        $sent = $this->sent();
        $this->assertSame('product', $sent[1]['interactive']['type']);
        $this->assertSame('p-prod_gown', $sent[1]['interactive']['action']['product_retailer_id']);

        config(['services.whatsapp.catalog_id' => null]);
        $this->fake('Have a look: https://shop.test/shop/silk-gown');
        $this->inbound(['type' => 'text', 'text' => ['body' => 'Again?']]);
        $this->assertCount(1, $this->sent());
        $this->assertFalse(WhatsApp::cardsOn());
    }

    #[Test]
    public function a_refused_card_costs_nothing_and_cards_rest_for_a_while(): void
    {
        $this->fake('Have a look: https://shop.test/shop/silk-gown', refuseCards: true);
        $this->inbound(['type' => 'text', 'text' => ['body' => 'A gown?']]);

        // Her words (with her own link) went; the card was refused; nothing else was needed.
        $this->assertSame(['text', 'interactive'], array_column($this->sent(), 'type'));
        $this->assertFalse(WhatsApp::cardsOn());
        $this->assertSame('Products not found in FB Catalog', WhatsApp::cardsRefused());

        // While resting, no card is tried at all.
        $this->fake('And this: https://shop.test/shop/silk-gown', refuseCards: true);
        $this->inbound(['type' => 'text', 'text' => ['body' => 'More?']]);
        $this->assertSame(['text'], array_column($this->sent(), 'type'));
    }

    #[Test]
    public function a_question_from_the_catalogue_and_a_basket_reach_luxe_as_words(): void
    {
        $this->fake('It is — you can buy it on the site.');
        $this->inbound(['type' => 'text', 'text' => ['body' => 'Is this available?'], 'context' => ['referred_product' => ['catalog_id' => 'cat_9', 'product_retailer_id' => 'p-prod_gown']]]);
        $kept = DB::table('whatsapp_messages')->where('direction', 'in')->orderByDesc('id')->value('body');
        $this->assertStringContainsString('About this piece in our catalogue: Silk Gown & Sash — $94.50 — https://shop.test/shop/silk-gown', $kept);
        $asked = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Sent $r) => ! str_contains($r->url(), 'graph.facebook.com'));
        $this->assertStringContainsString('They are asking about this piece in our WhatsApp catalogue: Silk Gown & Sash', $asked->body());

        // A basket: said as a sentence with the links; an id that isn't ours is dropped.
        $this->fake('Lovely choice — finish it on the site.');
        $this->inbound(['type' => 'order', 'order' => ['catalog_id' => 'cat_9', 'text' => 'Please', 'product_items' => [
            ['product_retailer_id' => 'p-prod_gown', 'quantity' => 2, 'item_price' => 1, 'currency' => 'USD'],
            ['product_retailer_id' => 'p-nope', 'quantity' => 1],
        ]]]);
        $kept = DB::table('whatsapp_messages')->where('direction', 'in')->orderByDesc('id')->value('body');
        $this->assertStringContainsString("I'd like to order from your catalogue:\n2 × Silk Gown & Sash (\$94.50) https://shop.test/shop/silk-gown", $kept);
        $this->assertStringNotContainsString('nope', $kept);
        $this->assertGreaterThanOrEqual(1, count($this->sent()));   // she answered instead of "I can only read text"
    }
}
