<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TelegramDrafts;
use App\Services\TelegramTell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A supplier's post forwarded to the bot by a linked staff member becomes a DRAFT series — and nobody else's does. */
class TelegramDraftsTest extends TestCase
{
    use RefreshDatabase;

    private array $calls = [];
    private array $read = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['filesystems.default' => 'local', 'services.telegram.bot_token' => '123:SECRET', 'services.telegram.channel' => null,
            'services.google_ai.key' => 'test', 'app.url' => 'https://blessluxe.com']);
        putenv('GOOGLE_AI_API_KEY=test');
        TelegramDrafts::$quiet = 0;
        $jpeg = $this->jpeg();
        $this->read = ['title' => 'Linen Two-Piece Suit', 'description' => 'Relaxed linen.', 'cost' => 60, 'single_price' => 85, 'currency' => 'USD',
            'supplier_name' => null, 'supplier_phone' => null, 'origin' => 'TR', 'size_runs' => [['46', '48', '50', '52']], 'catalogue_id' => null,
            'reference' => null, 'colours' => [], 'confidence_note' => null];

        // ONE fake for everything.
        Http::fake(function ($request) use ($jpeg) {
            $url = $request->url();
            if (str_contains($url, 'generativelanguage')) {
                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->read)]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]]);
            }
            if (str_contains($url, '/file/bot')) return Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']);
            if (str_starts_with($url, 'https://t.me/')) return Http::response('<meta property="og:title" content="Mario Casas"><div class="tgme_page_description">Wholesale menswear 🇹🇷<br>WhatsApp: <a href="https://wa.me/905362390091">+90 536 239 00 91</a></div>');
            $method = basename(parse_url($url, PHP_URL_PATH));
            $this->calls[] = [$method, $request->data()];
            if ($method === 'getMe') return Http::response(['ok' => true, 'result' => ['id' => 1, 'username' => 'BlessluxeBot']]);
            if ($method === 'getFile') return Http::response(['ok' => true, 'result' => ['file_path' => 'photos/' . $request->data()['file_id'] . '.jpg', 'file_size' => strlen($jpeg)]]);

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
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

    private function webhook(array $message)
    {
        return $this->postJson('/api/store/telegram/webhook', ['message' => $message + ['chat' => ['id' => 555, 'type' => 'private'], 'from' => ['first_name' => 'Greg']]],
            ['X-Telegram-Bot-Api-Secret-Token' => TelegramTell::secret()])->assertOk();
    }

    private function said(): array
    {
        return collect($this->calls)->filter(fn ($c) => in_array($c[0], ['sendMessage', 'sendPhoto'], true))->map(fn ($c) => $c[1]['text'] ?? $c[1]['caption'] ?? '')->values()->all();
    }

    private function forward(string $photo, array $extra = []): array
    {
        return ['message_id' => rand(1, 9999), 'photo' => [['file_id' => $photo . '_small', 'width' => 90, 'height' => 90], ['file_id' => $photo, 'width' => 1080, 'height' => 1350]],
            'forward_origin' => ['type' => 'channel', 'chat' => ['id' => -100123, 'title' => 'Mario Casas Wholesale', 'username' => 'mariocasas'], 'message_id' => 77]] + $extra;
    }

    #[Test]
    public function only_a_linked_staff_chat_makes_drafts_and_a_forwarded_album_becomes_one_unpublished_series(): void
    {
        // A stranger's forwarded photos do nothing.
        $this->webhook($this->forward('p1', ['caption' => 'Seri $60 46-52']));
        $this->assertSame(0, DB::table('products')->count());

        // Staff link from the admin page: a one-time Start link.
        $admin = User::factory()->create(['name' => 'Owner']);
        $this->actingAs($admin, 'web');
        $url = $this->postJson('/api/admin/quick/telegram/drafts/link')->assertOk()->json('url');
        $this->assertStringStartsWith('https://t.me/BlessluxeBot?start=staff', $url);
        $code = substr($url, strlen('https://t.me/BlessluxeBot?start='));
        $this->webhook(['text' => '/start ' . $code]);
        $this->assertStringContainsString('Linked to Owner', implode("\n", $this->said()));
        // The link works once.
        $this->webhook(['text' => '/start ' . $code, 'chat' => ['id' => 999, 'type' => 'private']]);
        $this->assertSame(1, DB::table('telegram_staff_chats')->count());
        $this->assertSame('Greg', $this->getJson('/api/admin/quick/telegram/drafts')->assertOk()->json('linked.0.telegram_name'));

        // As posts really arrive: an album's photos one message each, then the caption as a message of its own.
        $this->webhook($this->forward('p1', ['media_group_id' => 'G1']));
        $this->assertStringContainsString('Got 1 photo', collect($this->said())->last());
        $this->webhook($this->forward('p2', ['media_group_id' => 'G1']));
        $this->assertStringContainsString('Got 1 photo', collect($this->said())->last());   // asked once, not per photo
        $this->assertSame(0, DB::table('products')->count());
        $this->webhook(['message_id' => 78, 'text' => "Z💎PRİCE = 60 \$\nİ💎SİZE = 46-48-50-52", 'forward_origin' => ['type' => 'channel', 'chat' => ['id' => -100123, 'title' => 'Mario Casas Wholesale', 'username' => 'mariocasas'], 'message_id' => 78]]);

        $p = DB::table('products')->where('title', 'Linen Two-Piece Suit')->first();
        $this->assertNotNull($p);
        $this->assertSame('draft', $p->status);
        $meta = json_decode($p->metadata, true);
        $this->assertSame('mariocasas:77', $meta['telegram_post']);
        $this->assertSame($admin->id, $meta['telegram_forward']['by']);
        $this->assertSame(0, DB::table('pack_campaigns')->where('status', 'open')->count());       // nothing on sale
        $this->assertSame('Mario Casas Wholesale', DB::table('suppliers')->value('name'));
        $this->assertSame('+905362390091', DB::table('suppliers')->value('phone'));            // from the channel's own description
        $this->assertStringContainsString('+905362390091', $this->said()[count($this->said()) - 1]);
        $this->assertSame(2, DB::table('product_images')->where('product_id', $p->id)->count());
        $this->assertSame(['p1', 'p2'], collect($this->calls)->where(0, 'getFile')->pluck('1.file_id')->values()->all());   // the largest size of each
        $last = collect($this->calls)->last(fn ($c) => $c[0] === 'sendMessage')[1];
        $this->assertStringContainsString('Draft saved — not on sale', $last['text']);
        $this->assertSame('https://blessluxe.com/admin/quick?edit=' . $p->id, json_decode($last['reply_markup'], true)['inline_keyboard'][0][0]['url']);

        // The same post again opens the first draft; nothing new is made.
        $this->webhook($this->forward('p3', ['caption' => 'again']));
        $this->assertSame(1, DB::table('products')->where('title', 'Linen Two-Piece Suit')->count());
        $this->assertStringContainsString('already a draft', implode("\n", $this->said()));

        // A post the reader can't price says why and saves nothing.
        $this->read['cost'] = null;
        $this->webhook(['message_id' => 5, 'photo' => [['file_id' => 'p9', 'width' => 500, 'height' => 500]], 'caption' => 'New in!']);
        $this->assertStringContainsString('no price', collect($this->said())->last());
        $this->read['cost'] = 53;

        // Words first, photos after, works too; /draft reads photos alone; /cancel starts again.
        $this->webhook(['text' => 'hello']);
        $this->assertStringContainsString('Now forward the post', collect($this->said())->last());
        $this->webhook(['text' => '/cancel']);
        $this->webhook(['message_id' => 6, 'photo' => [['file_id' => 'p10', 'width' => 500, 'height' => 500]]]);
        $before = DB::table('products')->count();
        $this->webhook(['text' => '/draft']);
        $this->assertSame($before + 1, DB::table('products')->count());

        // Photos nobody sent words for are drafted by the five-minute sweep.
        $this->webhook(['message_id' => 7, 'photo' => [['file_id' => 'p11', 'width' => 500, 'height' => 500]]]);
        $this->assertSame(0, TelegramDrafts::sweep());
        $this->travel(TelegramDrafts::GIVE_UP + 1)->minutes();
        $this->assertSame(1, TelegramDrafts::sweep());
        $this->assertSame($before + 2, DB::table('products')->count());

        $this->webhook(['text' => '/unlink']);
        $this->assertSame(0, DB::table('telegram_staff_chats')->count());
    }

    #[Test]
    public function a_suppliers_number_is_found_in_the_words_and_a_size_run_or_a_code_is_not_one(): void
    {
        $this->assertSame('+905362390091', TelegramDrafts::phoneIn('Order: wa.me/905362390091'));
        $this->assertSame('+905362390091', TelegramDrafts::phoneIn('WhatsApp 0536 239 00 91'));
        $this->assertSame('+905362390091', TelegramDrafts::phoneIn('📞 +90 (536) 239-00-91'));
        $this->assertSame('+905362390091', TelegramDrafts::phoneIn('Bilgi için 0090 536 239 00 91'));
        $this->assertSame('+905362390091', TelegramDrafts::phoneIn('0536 239 00 91 ile iletişim'));
        $this->assertNull(TelegramDrafts::phoneIn("SIZE = 44-46-48-50-52\nPRICE = 53 $\nCODE = 539196"));
        $this->assertNull(TelegramDrafts::phoneIn('4-14 years 6 pieces in serie 12$'));
    }

    #[Test]
    public function the_token_never_reaches_a_log_or_an_answer(): void
    {
        $this->assertStringNotContainsString('SECRET', json_encode(app(\App\Http\Controllers\Api\Admin\QuickSeriesController::class)->telegramDrafts()));
    }
}
