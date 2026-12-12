<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TelegramPosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Telegram channel: one post per series, written from the records, edited
 * as sizes are taken — and nothing about a person but two initials.
 */
class TelegramPostsTest extends TestCase
{
    use RefreshDatabase;

    /** Every call made to Telegram: [method, fields]. */
    private array $calls = [];
    /** What Telegram answers next time, by method (default: ok). */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.telegram.bot_token' => '123:SECRET', 'services.telegram.channel' => 'https://t.me/blessluxeseries', 'app.url' => 'https://blessluxe.com']);
        // ONE fake for everything (Laravel runs every stub for each request).
        Http::fake(function ($request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $fields = $request->isMultipart() ? collect($request->data())->mapWithKeys(fn ($p) => [$p['name'] => $p['name'] === 'photo' ? '(bytes)' : $p['contents']])->all() : $request->data();
            $this->calls[] = [$method, $fields];
            if (isset($this->answers[$method])) { [$status, $body] = $this->answers[$method]; return Http::response($body, $status); }

            return Http::response(['ok' => true, 'result' => ['message_id' => 100 + count($this->calls)]]);
        });

        DB::table('headings')->insert(['id' => 'h_w', 'name' => 'Women', 'handle' => 'women', 'rank' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insert(['id' => 'c_d', 'heading_id' => 'h_w', 'name' => 'Dresses', 'handle' => 'dresses', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Silk Gown', 'handle' => 'silk-gown', 'status' => 'published', 'sourcing' => 'import', 'thumbnail' => 'https://cdn.example/gown.jpg', 'description' => 'A <b>long</b> silk gown & belt.', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_catalogue_map')->insert(['catalogue_id' => 'c_d', 'product_id' => 'prod_1']);
        DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'One size', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 9450, 'created_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'prod_1', 'title' => 'Gown run', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'GOWN1', 'title' => 'Silk Gown', 'status' => 'open', 'expires_at' => now()->addDays(10), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['M', 'S'] as $size) {
            DB::table('pack_slots')->insert(['id' => "slot_$size", 'pack_campaign_id' => 'camp_1', 'variant_id' => 'var_1', 'size_label' => $size, 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function hold(string $size, string $name = 'Rudo Moyo')
    {
        return $this->postJson("/api/store/series/GOWN1/slots/slot_$size/reserve", ['name' => $name, 'phone' => '0772000001', 'email' => 'rudo@guest.test']);
    }

    private function last(string $method): ?array
    {
        return collect($this->calls)->last(fn ($c) => $c[0] === $method)[1] ?? null;
    }

    #[Test]
    public function a_series_is_posted_once_with_its_facts_and_edited_as_sizes_are_held(): void
    {
        $this->assertSame(1, TelegramPosts::sweep()['posted']);
        $sent = $this->last('sendPhoto');
        $this->assertSame('@blessluxeseries', $sent['chat_id']);
        $this->assertSame('https://cdn.example/gown.jpg', $sent['photo']);
        $caption = $sent['caption'];
        $this->assertStringContainsString('<b>Silk Gown · sizes S–M</b>', $caption);            // in size order, whatever order they were made
        $this->assertStringContainsString('#series #women', $caption);
        $this->assertStringContainsString('<b>$94.50</b> a piece', $caption);
        $this->assertStringContainsString('A long silk gown &amp; belt.', $caption);            // words only, escaped
        $this->assertStringContainsString('0 of 2 sizes taken', $caption);
        $this->assertStringNotContainsStringIgnoringCase('free shipping', $caption);
        $this->assertSame(['inline_keyboard' => [[['text' => 'Hold your size', 'url' => 'https://blessluxe.com/shop/series/GOWN1']]]], json_decode($sent['reply_markup'], true));

        // Again: nothing new to say, so Telegram is not called.
        $before = count($this->calls);
        $this->assertSame(['posted' => 0, 'edited' => 0], array_intersect_key(TelegramPosts::sweep(), ['posted' => 1, 'edited' => 1]));
        $this->assertCount($before, $this->calls);

        // Someone holds S: the SAME message is edited, right after the request — initials, never the name or the phone.
        $this->hold('S')->assertOk();
        $edit = $this->last('editMessageCaption');
        $this->assertNotNull($edit);
        $this->assertSame((int) DB::table('telegram_posts')->value('message_id'), (int) $edit['message_id']);
        $this->assertStringContainsString('<b>S</b> — 🟡 held · RM', $edit['caption']);
        $this->assertStringContainsString('<b>M</b> — 🟢 open', $edit['caption']);
        $this->assertStringContainsString('1 of 2 sizes taken', $edit['caption']);
        foreach (['Rudo', 'Moyo', '0772000001', 'rudo@guest.test'] as $private) $this->assertStringNotContainsString($private, $edit['caption']);
        $this->assertCount(1, collect($this->calls)->where(0, 'sendPhoto'));
        $this->assertSame(1, DB::table('telegram_posts')->count());
    }

    #[Test]
    public function a_full_series_points_at_the_next_run_and_a_closed_one_says_so(): void
    {
        TelegramPosts::sweep();
        $this->hold('S')->assertOk();
        $this->flushSession();
        $this->hold('M', 'Tari Ncube')->assertOk();
        $edit = $this->last('editMessageCaption');
        $this->assertStringContainsString('Every size is held', $edit['caption']);
        $this->assertSame('Hold a size in the next run', json_decode($edit['reply_markup'], true)['inline_keyboard'][0][0]['text']);

        // A run that opened by itself is never a post of its own — it moves the first run's line.
        $this->flushSession();
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/next', ['name' => 'Chipo Dube', 'phone' => '0772000003', 'email' => 'chipo@guest.test'])->assertOk();
        TelegramPosts::sweep();
        $this->assertSame(1, DB::table('telegram_posts')->count());
        $this->assertCount(1, collect($this->calls)->where(0, 'sendPhoto'));
        $this->assertStringContainsString('<b>S</b> — 🟡 held · RM · +1 in line', $this->last('editMessageCaption')['caption']);

        DB::table('pack_campaigns')->where('id', 'camp_1')->update(['status' => 'cancelled']);
        TelegramPosts::sweep();
        $closed = $this->last('editMessageCaption');
        $this->assertStringContainsString('This series has closed', $closed['caption']);
        $this->assertStringNotContainsString('RM', $closed['caption']);
        $this->assertSame('https://blessluxe.com/shop/series', json_decode($closed['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertSame('closed', DB::table('telegram_posts')->value('state'));
    }

    #[Test]
    public function what_is_not_the_shops_to_post_stays_off_the_channel_and_a_deleted_post_is_not_put_back(): void
    {
        // An affiliate's own series, a series with no photo, and with no token at all.
        DB::table('pack_campaigns')->where('id', 'camp_1')->update(['owner_affiliate_id' => 'aff_1']);
        $this->assertSame(0, TelegramPosts::sweep()['posted']);
        DB::table('pack_campaigns')->where('id', 'camp_1')->update(['owner_affiliate_id' => null]);
        DB::table('products')->update(['thumbnail' => null]);
        $this->assertSame(0, TelegramPosts::sweep()['posted']);
        DB::table('products')->update(['thumbnail' => 'https://cdn.example/gown.jpg']);
        config(['services.telegram.bot_token' => '']);
        $this->assertSame(0, TelegramPosts::sweep()['posted']);
        $this->assertSame([], $this->calls);

        // Telegram refuses: its reason is kept, and the next sweep tries the same row again.
        config(['services.telegram.bot_token' => '123:SECRET']);
        $this->answers['sendPhoto'] = [400, ['ok' => false, 'description' => 'Bad Request: chat not found']];
        $r = TelegramPosts::sweep();
        $this->assertSame([0, 1], [$r['posted'], $r['failed']]);
        $this->assertSame(['failed', 'Bad Request: chat not found'], [DB::table('telegram_posts')->value('state'), DB::table('telegram_posts')->value('error')]);
        unset($this->answers['sendPhoto']);
        $this->assertSame(1, TelegramPosts::sweep()['posted']);
        $this->assertSame(1, DB::table('telegram_posts')->count());

        // Staff delete the post in Telegram: it is marked gone and never sent again.
        $this->answers['editMessageCaption'] = [400, ['ok' => false, 'description' => 'Bad Request: message to edit not found']];
        $this->hold('S')->assertOk();
        $this->assertSame('gone', DB::table('telegram_posts')->value('state'));
        unset($this->answers['editMessageCaption']);
        $sends = collect($this->calls)->where(0, 'sendPhoto')->count();
        TelegramPosts::sweep();
        $this->assertSame($sends, collect($this->calls)->where(0, 'sendPhoto')->count());
    }

    #[Test]
    public function a_department_with_its_own_channel_gets_its_series_and_staff_see_the_state(): void
    {
        config(['services.telegram.channels.women' => '@blessluxewomen']);
        TelegramPosts::sweep();
        $this->assertSame('@blessluxewomen', $this->last('sendPhoto')['chat_id']);

        $this->getJson('/api/admin/quick/telegram')->assertStatus(401);
        $this->answers['getMe'] = [200, ['ok' => true, 'result' => ['id' => 7, 'username' => 'blessluxe_bot']]];
        $this->answers['getChat'] = [200, ['ok' => true, 'result' => ['title' => 'BLESSLUXE Series']]];
        $this->answers['getChatMember'] = [200, ['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true, 'can_edit_messages' => false]]];
        $s = $this->actingAs(User::factory()->create(), 'web')->getJson('/api/admin/quick/telegram')->assertOk()->json();
        $this->assertSame([true, 1, 0, false], [$s['on'], $s['posted'], $s['waiting'], $s['check']['ok']]);
        $this->assertStringContainsString('Manage Messages', $s['check']['problem']);
        $this->assertStringNotContainsString('SECRET', json_encode($s));
    }

    #[Test]
    public function new_series_go_up_at_the_pace_staff_set_while_edits_are_never_slowed(): void
    {
        foreach (['camp_2' => 'GOWN2', 'camp_3' => 'GOWN3'] as $id => $code) {
            DB::table('pack_campaigns')->insert(['id' => $id, 'pack_definition_id' => 'def_1', 'public_code' => $code, 'title' => 'Silk Gown ' . $code, 'status' => 'open', 'created_at' => now()->addSecond(), 'updated_at' => now()]);
            DB::table('pack_slots')->insert(['id' => "slot_$id", 'pack_campaign_id' => $id, 'variant_id' => 'var_1', 'size_label' => 'S', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
        // The default: one a day — but a held size still edits its post.
        $this->assertSame([1, 2], [($r = TelegramPosts::sweep())['posted'], $r['waiting']]);
        $this->assertSame(0, TelegramPosts::sweep()['posted']);
        $this->hold('S')->assertOk();
        $this->assertNotNull($this->last('editMessageCaption'));
        $this->travel(61)->minutes();
        $this->assertSame(0, TelegramPosts::sweep()['posted']);
        $this->travel(24)->hours();
        $this->assertSame(1, TelegramPosts::sweep()['posted']);

        // Staff choose the pace, within bounds; the button posts the next without waiting.
        $staff = $this->actingAs(User::factory()->create(), 'web');
        $staff->putJson('/api/admin/quick/telegram', ['per_run' => 50, 'every_minutes' => 1])->assertStatus(422);
        $s = $staff->putJson('/api/admin/quick/telegram', ['per_run' => 2, 'every_minutes' => 240])->assertOk()->json();
        $this->assertSame(['per_run' => 2, 'every_minutes' => 240], $s['pace']);
        $this->assertNotNull($s['next_at']);
        $this->assertSame(0, TelegramPosts::sweep()['posted']);
        $staff->postJson('/api/admin/quick/telegram/sync')->assertOk()->assertJsonPath('posted', 1);
        $this->assertSame(3, DB::table('telegram_posts')->count());
    }

    #[Test]
    public function staff_post_one_series_by_hand_or_post_it_again(): void
    {
        $staff = $this->actingAs(User::factory()->create(), 'web');
        // Not up yet: it goes up now, whatever the pace.
        $staff->postJson('/api/admin/quick/series/camp_1/telegram')->assertOk()->assertJsonPath('did', 'posted');
        $first = (int) DB::table('telegram_posts')->value('message_id');
        $this->assertSame('posted', collect($staff->getJson('/api/admin/quick/series')->json('rows'))->firstWhere('id', 'camp_1')['telegram']);

        // Again: the old post comes down and ONE new one goes up.
        $staff->postJson('/api/admin/quick/series/camp_1/telegram')->assertOk()->assertJsonPath('did', 'reposted');
        $this->assertSame($first, (int) $this->last('deleteMessage')['message_id']);
        $this->assertSame(1, DB::table('telegram_posts')->count());
        $this->assertNotSame($first, (int) DB::table('telegram_posts')->value('message_id'));
        $this->assertCount(2, collect($this->calls)->where(0, 'sendPhoto'));

        // A post deleted in Telegram can be put back by a person; a closed series cannot be posted.
        DB::table('telegram_posts')->update(['state' => 'gone']);
        $staff->postJson('/api/admin/quick/series/camp_1/telegram')->assertOk();
        $this->assertSame('posted', DB::table('telegram_posts')->value('state'));
        DB::table('pack_campaigns')->where('id', 'camp_1')->update(['status' => 'cancelled']);
        $staff->postJson('/api/admin/quick/series/camp_1/telegram')->assertStatus(422);
    }

    #[Test]
    public function every_post_and_tutorial_caption_carries_the_channel_link_and_a_blank_one_carries_none(): void
    {
        $this->assertSame('https://t.me/blessluxe_series', \App\Services\ShopInfo::telegramLink());
        $caption = \App\Services\Agents\TutorialPosts::caption(['caption' => "How a series works.\n\n#BLESSLUXE #Harare"]);
        $this->assertStringContainsString("join our Telegram channel: t.me/blessluxe_series\n\n#BLESSLUXE", $caption);
        // The channel's own advert already names it: not said twice.
        $own = \App\Services\Agents\TutorialPosts::caption(['caption' => \App\Services\Agents\Tutorials::DEFINITIONS['telegram-channel']['caption']]);
        $this->assertSame(1, substr_count($own, 't.me/'));

        \App\Services\ShopInfo::setConfig(['telegram' => '']);
        $this->assertNull(\App\Services\ShopInfo::telegramLink());
        $this->assertStringNotContainsString('Telegram', \App\Services\Agents\TutorialPosts::caption(['caption' => 'How a series works.']));
    }

    #[Test]
    public function the_same_post_is_written_for_whatsapp_for_staff_to_paste_and_for_luxe_to_send_as_a_card(): void
    {
        // Works with no Telegram channel at all: it is the same words, not the same place.
        config(['services.telegram.channel' => null, 'services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1']);
        $this->hold('S')->assertOk();

        $card = TelegramPosts::forWhatsApp(\App\Models\PackCampaign::find('camp_1'));
        $this->assertStringContainsString('*Silk Gown · sizes S–M*', $card['text']);       // WhatsApp's bold
        $this->assertStringContainsString('*$94.50* a piece', $card['text']);
        $this->assertStringContainsString('A long silk gown & belt.', $card['text']);      // not escaped
        $this->assertStringContainsString('🟡 held · RM', $card['text']);
        $this->assertStringContainsString('1 of 2 sizes taken', $card['text']);
        $this->assertStringNotContainsString('#series', $card['text']);
        $this->assertStringNotContainsString('<', $card['text']);
        foreach (['Rudo', 'Moyo', '772000001', 'rudo@guest.test'] as $private) $this->assertStringNotContainsString($private, $card['text']);
        $this->assertStringNotContainsStringIgnoringCase('free shipping', $card['text']);

        // Staff: the words end with the link (a pasted post has no button). Staff only.
        $this->getJson('/api/admin/quick/series/camp_1/whatsapp')->assertStatus(401);
        $d = $this->actingAs(User::factory()->create(), 'web')->getJson('/api/admin/quick/series/camp_1/whatsapp')->assertOk()->json();
        $this->assertStringEndsWith('Hold your size: https://blessluxe.com/shop/series/GOWN1', $d['text']);
        $this->assertSame('/api/admin/quick/series/camp_1/whatsapp.jpg', $d['photo_file']);

        // LUXE: a series her words link to goes out as a card — photo by our public JPEG address, the words, a button.
        $this->calls = [];
        $this->answers['messages'] = [200, ['messages' => [['id' => 'wamid.1']]]];
        $this->assertSame(1, \App\Services\WhatsApp::seriesCards('263772000009', 'Have a look: https://blessluxe.com/shop/series/gown1 and https://blessluxe.com/shop/silk-gown'));
        $sent = collect($this->calls)->last()[1];
        $this->assertSame('cta_url', $sent['interactive']['type']);
        $this->assertSame('https://blessluxe.com/api/store/series/GOWN1/card.jpg', $sent['interactive']['header']['image']['link']);
        $this->assertSame(['display_text' => 'Hold your size', 'url' => 'https://blessluxe.com/shop/series/GOWN1'], $sent['interactive']['action']['parameters']);
        $this->assertStringContainsString('1 of 2 sizes taken', $sent['interactive']['body']['text']);
        // A series that isn't one, or a closed one, sends nothing.
        $this->assertSame(0, \App\Services\WhatsApp::seriesCards('263772000009', 'https://blessluxe.com/shop/series/NOPE9'));
    }

    #[Test]
    public function a_holder_who_presses_start_on_the_bot_gets_the_series_news_there_and_nobody_else_can_link_their_sizes(): void
    {
        $this->answers['getMe'] = [200, ['ok' => true, 'result' => ['username' => 'BlessluxeBot']]];
        $webhook = fn (array $message, ?string $secret = null) => $this->postJson('/api/store/telegram/webhook', ['message' => $message], ['X-Telegram-Bot-Api-Secret-Token' => $secret ?? \App\Services\TelegramTell::secret()]);
        $texts = fn (string $chat) => collect($this->calls)->filter(fn ($c) => in_array($c[0], ['sendMessage', 'sendPhoto'], true) && (string) $c[1]['chat_id'] === $chat)->map(fn ($c) => $c[1]['caption'] ?? $c[1]['text'])->values()->all();

        // Nobody holding a size is offered it; a holder is, and it is off until they press Start.
        $this->assertNull($this->getJson('/api/store/series/GOWN1')->json('campaign.my_telegram'));
        $this->postJson('/api/store/series/GOWN1/telegram', ['on' => true])->assertStatus(403);
        $this->hold('S')->assertOk();
        $this->assertFalse($this->getJson('/api/store/series/GOWN1')->json('campaign.my_telegram'));

        // The page is given the bot's address with a one-time code; the webhook was registered by itself.
        $url = $this->postJson('/api/store/series/GOWN1/telegram', ['on' => true])->assertOk()->json('url');
        $this->assertStringStartsWith('https://t.me/BlessluxeBot?start=', $url);
        $this->assertSame('https://blessluxe.com/api/store/telegram/webhook', $this->last('setWebhook')['url']);
        $code = substr($url, strlen('https://t.me/BlessluxeBot?start='));

        // Telegram's calls are trusted only by the secret; a guessed code links nothing.
        $webhook(['chat' => ['id' => 555, 'type' => 'private'], 'from' => ['first_name' => 'Rudo'], 'text' => "/start $code"], 'wrong')->assertStatus(403);
        $webhook(['chat' => ['id' => 666, 'type' => 'private'], 'from' => ['first_name' => 'Eve'], 'text' => '/start ' . str_repeat('x', 40)])->assertOk();
        $this->assertSame(0, DB::table('telegram_contacts')->count());

        // Start with the real code: linked, greeted, and told at once where their size stands — photo, board, button.
        $webhook(['chat' => ['id' => 555, 'type' => 'private'], 'from' => ['first_name' => 'Rudo'], 'text' => "/start $code"])->assertOk();
        $this->assertTrue($this->getJson('/api/store/series/GOWN1')->json('campaign.my_telegram'));
        $mine = $texts('555');
        $this->assertStringContainsString("You're in", $mine[0]);
        $this->assertStringContainsString('<b>Size S is yours.', $mine[1]);
        $this->assertStringContainsString('<b>M</b> — 🟢 open', $mine[1]);
        $held = collect($this->calls)->last(fn ($c) => $c[0] === 'sendPhoto' && (string) $c[1]['chat_id'] === '555')[1];
        $this->assertSame('See my size', json_decode($held['reply_markup'], true)['inline_keyboard'][0][0]['text']);
        // The code worked once.
        $webhook(['chat' => ['id' => 777, 'type' => 'private'], 'from' => ['first_name' => 'Eve'], 'text' => "/start $code"])->assertOk();
        $this->assertSame(1, DB::table('telegram_contacts')->count());

        // Someone else takes the last size: Rudo hears it there, once, and never who.
        $this->flushSession();
        $this->postJson('/api/store/series/GOWN1/slots/slot_M/reserve', ['name' => 'Tendai Zulu', 'phone' => '0773000009', 'email' => 'tendai@guest.test'])->assertOk();
        $last = collect($texts('555'))->last();
        $this->assertStringContainsString('Another size was taken: all 2 sizes are now taken', $last);
        foreach (['Tendai', 'Zulu', '773000009'] as $private) $this->assertStringNotContainsString($private, $last);
        $count = count($texts('555'));
        $this->assertSame(0, \App\Services\SeriesHolds::tellProgress('slot_M'));
        $this->assertCount($count, $texts('555'));

        // /stop ends it.
        $webhook(['chat' => ['id' => 555, 'type' => 'private'], 'from' => ['first_name' => 'Rudo'], 'text' => '/stop'])->assertOk();
        $this->assertNotNull(DB::table('telegram_contacts')->where('chat_id', '555')->value('stopped_at'));
        $before = count($texts('555'));
        $this->actingAs(User::factory()->create(), 'web')->postJson('/api/admin/series/campaigns/camp_1/approve')->assertOk();
        $this->assertCount($before, $texts('555'));
    }
}
