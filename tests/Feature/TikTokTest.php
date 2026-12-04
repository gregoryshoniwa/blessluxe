<?php

namespace Tests\Feature;

use App\Models\ContentItem;
use App\Models\User;
use App\Services\Agents\TikTok;
use App\Services\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The shop's TikTok account: a person signs it in, the tokens are kept
 * encrypted and renewed safely, and a draft is posted only with the choices
 * TikTok requires a person to make for every post.
 */
class TikTokTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** What the pretend TikTok is told to do, and what it was sent. */
    private array $tiktok = ['status' => 'PUBLISH_COMPLETE', 'refuse' => null, 'privacy' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY'], 'duet_off' => false];
    private array $sent = [];
    private int $tokens = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'app.url' => 'https://shop.test', 'services.tiktok.client_key' => 'ck', 'services.tiktok.client_secret' => 'cs-secret',
            'services.meta_social.token' => null, 'services.meta_social.page_id' => null]);
        Cache::flush();

        // ONE callback: Laravel calls every stub for each request.
        Http::fake(function (Sent $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->sent[] = ['at' => $r->method() . ' ' . $path, 'body' => $r->data(), 'headers' => $r->headers(), 'raw' => $r->body()];
            $ok = fn (array $data) => Http::response(['data' => $data, 'error' => ['code' => 'ok', 'message' => '']]);
            $no = fn (string $code, int $status = 403) => Http::response(['data' => [], 'error' => ['code' => $code, 'message' => 'said TikTok']], $status);

            return match (true) {
                str_ends_with($path, '/oauth/token/') => ($r->data()['grant_type'] === 'authorization_code' && $r->data()['code'] !== 'good-code')
                    ? Http::response(['error' => 'invalid_grant', 'error_description' => 'Authorization code is expired.'], 400)
                    : Http::response(['access_token' => 'act.' . ++$this->tokens, 'refresh_token' => 'rft.' . $this->tokens, 'open_id' => 'open-1',
                        'scope' => 'user.info.basic,video.publish', 'expires_in' => 86400, 'refresh_expires_in' => 31536000, 'token_type' => 'Bearer']),
                str_ends_with($path, '/oauth/revoke/') => Http::response([]),
                str_ends_with($path, '/user/info/') => $ok(['user' => ['open_id' => 'open-1', 'display_name' => 'Bless Luxe', 'avatar_url' => 'https://cdn.test/a.jpg']]),
                str_ends_with($path, '/creator_info/query/') => $ok(['creator_nickname' => 'Bless Luxe', 'creator_username' => 'blessluxeconnect', 'creator_avatar_url' => 'https://cdn.test/a.jpg',
                    'privacy_level_options' => $this->tiktok['privacy'], 'comment_disabled' => false, 'duet_disabled' => $this->tiktok['duet_off'], 'stitch_disabled' => false, 'max_video_post_duration_sec' => 600]),
                str_ends_with($path, '/video/init/') => $this->tiktok['refuse'] ? $no($this->tiktok['refuse']) : $ok(['publish_id' => 'v_pub_1', 'upload_url' => 'https://upload.tiktok.test/put?x=1']),
                str_ends_with($path, '/content/init/') => $this->tiktok['refuse'] ? $no($this->tiktok['refuse']) : $ok(['publish_id' => 'p_pub_1']),
                $path === '/put' => Http::response('', 201),
                str_ends_with($path, '/status/fetch/') => $ok(['status' => $this->tiktok['status'], 'fail_reason' => $this->tiktok['status'] === 'FAILED' ? 'picture_size_check_failed' : '',
                    'publicaly_available_post_id' => $this->tiktok['status'] === 'PUBLISH_COMPLETE' ? [7301] : []]),
                default => Http::response(['unexpected' => $path], 500),
            };
        });
    }

    private function staff(): static
    {
        return $this->actingAs(User::factory()->create(), 'web');
    }

    private function calls(string $ending): array
    {
        return array_values(array_filter($this->sent, fn ($c) => str_ends_with($c['at'], $ending)));
    }

    /** Sign the shop's account in the way a person would: off to TikTok, and back with a code. */
    private function connect(): void
    {
        $to = $this->get('/api/admin/agents/tiktok/connect')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->get('/api/admin/agents/tiktok/callback?code=good-code&state=' . $q['state'])->assertRedirect('/admin/agents?tiktok=' . urlencode('connected:Bless Luxe'));
    }

    private function approved(array $extra = []): ContentItem
    {
        $photo = Media::put('products', 'png', base64_decode(self::PNG));
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Piece 1', 'handle' => 'piece-1', 'status' => 'published', 'thumbnail' => $photo, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 9000, 'created_at' => now()]);
        DB::table('headings')->insert(['id' => 'h_w', 'name' => 'Women', 'handle' => 'women', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insert(['id' => 'c_w', 'heading_id' => 'h_w', 'name' => 'Dresses', 'handle' => 'dresses', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_catalogue_map')->insert(['product_id' => 'prod_1', 'catalogue_id' => 'c_w']);
        $link = 'https://shop.test/shop/piece-1';

        return ContentItem::create(['status' => 'approved', 'subject_type' => 'product', 'subject_id' => 'prod_1', 'product_id' => 'prod_1', 'title' => 'Piece 1',
            'caption' => 'Yours for $90.00.', 'link' => $link, 'image_url' => $photo, 'image_ai' => true,
            'facts' => ['price' => '$90.00', 'price_cents' => 9000, 'link' => $link], 'variants' => ['tiktok' => 'New in.']] + $extra);
    }

    /** The choices a person makes on the posting screen. */
    private function choices(array $over = []): array
    {
        return $over + ['caption' => 'New in. $90.00', 'privacy' => 'SELF_ONLY', 'comment' => true, 'duet' => false, 'stitch' => false, 'commercial' => true, 'your_brand' => true, 'branded' => false, 'consent' => true];
    }

    #[Test]
    public function a_person_signs_the_account_in_and_the_tokens_are_kept_where_nobody_can_read_them(): void
    {
        $this->staff();
        $this->assertFalse($this->getJson('/api/admin/agents/tiktok')->assertOk()->json('connection.connected'));

        // Off to TikTok: our key, both permissions, the registered address, and a state only this browser holds.
        $to = $this->get('/api/admin/agents/tiktok/connect')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://www.tiktok.com/v2/auth/authorize/', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->assertSame(['ck', 'user.info.basic,video.publish', 'code', 'https://shop.test/api/admin/agents/tiktok/callback'], [$q['client_key'], $q['scope'], $q['response_type'], $q['redirect_uri']]);

        // An answer we didn't ask for connects nothing — and uses the state up.
        $this->get('/api/admin/agents/tiktok/callback?code=good-code&state=someone-elses')->assertRedirect();
        $this->get('/api/admin/agents/tiktok/callback?code=good-code&state=' . $q['state'])->assertRedirect();
        $this->assertFalse(TikTok::connection()['connected']);
        $this->assertSame([], $this->calls('/oauth/token/'));

        // The person said no at TikTok; then a code TikTok refuses.
        $state = fn () => (function ($to) { parse_str((string) parse_url($to, PHP_URL_QUERY), $q); return $q['state']; })($this->get('/api/admin/agents/tiktok/connect')->headers->get('Location'));
        $this->get('/api/admin/agents/tiktok/callback?error=access_denied&error_description=User+said+no&state=' . $state())->assertRedirect();
        $this->get('/api/admin/agents/tiktok/callback?code=stale&state=' . $state())->assertRedirect();
        $this->assertFalse(TikTok::connection()['connected']);

        $this->connect();
        $c = $this->getJson('/api/admin/agents/tiktok')->json('connection');
        $this->assertSame([true, 'Bless Luxe'], [$c['connected'], $c['name']]);
        // The secret went to TikTok's token desk and nowhere else; what is stored can't be read off the table.
        $this->assertSame('cs-secret', $this->calls('/oauth/token/')[1]['body']['client_secret']);
        $stored = (string) DB::table('settings')->where('key', TikTok::KEY)->value('value');
        $this->assertStringNotContainsString('act.', $stored);
        $this->assertStringNotContainsString('rft.', $stored);
        $this->assertStringNotContainsString('act.', json_encode($c));

        // Disconnecting forgets it here and tells TikTok.
        $this->deleteJson('/api/admin/agents/tiktok')->assertOk()->assertJsonPath('connection.connected', false);
        $this->assertNull(DB::table('settings')->where('key', TikTok::KEY)->value('value'));
        $this->assertCount(1, $this->calls('/oauth/revoke/'));
    }

    #[Test]
    public function a_tired_token_is_renewed_once_and_both_new_tokens_replace_the_old(): void
    {
        $this->staff();
        $this->connect();
        $this->assertSame('Bless Luxe', $this->getJson('/api/admin/agents/tiktok?creator=1')->json('creator.nickname'));
        $this->assertCount(1, $this->calls('/oauth/token/'));                         // a fresh token is simply used

        $this->travel(25)->hours();                                                    // past the access token's day
        $creator = $this->getJson('/api/admin/agents/tiktok?creator=1')->json('creator');
        $renewals = array_values(array_filter($this->calls('/oauth/token/'), fn ($c) => $c['body']['grant_type'] === 'refresh_token'));
        $this->assertCount(1, $renewals);
        $this->assertSame('rft.1', $renewals[0]['body']['refresh_token']);
        $this->assertSame('Bearer act.2', $this->calls('/creator_info/query/')[1]['headers']['Authorization'][0]);
        $this->assertSame([['value' => 'PUBLIC_TO_EVERYONE', 'label' => 'Everyone'], ['value' => 'MUTUAL_FOLLOW_FRIENDS', 'label' => 'Friends'], ['value' => 'SELF_ONLY', 'label' => 'Only me']], $creator['privacy']);

        // The next renewal uses the NEW refresh token — the old one is dead once used.
        $this->travel(25)->hours();
        $this->getJson('/api/admin/agents/tiktok?creator=1')->assertOk();
        $renewals = array_values(array_filter($this->calls('/oauth/token/'), fn ($c) => $c['body']['grant_type'] === 'refresh_token'));
        $this->assertSame('rft.2', $renewals[1]['body']['refresh_token']);
    }

    #[Test]
    public function nothing_is_posted_without_every_choice_tiktok_requires_a_person_to_make(): void
    {
        $this->staff();
        $item = $this->approved();
        $post = fn (array $c) => $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $c);

        // Not connected: nothing leaves.
        $post($this->choices())->assertStatus(422);
        $this->connect();

        $post($this->choices(['consent' => false]))->assertStatus(422)->assertJsonValidationErrors('consent');
        $post(array_diff_key($this->choices(), ['privacy' => 1]))->assertStatus(422)->assertJsonValidationErrors('privacy');     // no default: it must be chosen
        $post($this->choices(['privacy' => 'FOLLOWER_OF_CREATOR']))->assertStatus(422);                                            // not one THIS account offers
        $post($this->choices(['your_brand' => false, 'branded' => false]))->assertStatus(422)->assertJsonPath('error', 'You need to indicate if your content promotes yourself, a third party, or both.');
        $post($this->choices(['branded' => true]))->assertStatus(422)->assertJsonPath('result.error', 'Branded content visibility cannot be set to private.');
        $post($this->choices(['caption' => 'Now only $50!']))->assertStatus(422);                                                // the Guard: the price is $90
        $this->assertStringContainsString('the price is $90.00', DB::table('content_posts')->where('platform', 'tiktok')->value('error'));

        // A draft nobody approved can't be posted at all.
        $item->update(['status' => 'review']);
        $post($this->choices())->assertStatus(422);

        $this->assertSame([], $this->calls('/video/init/'));
        $this->assertSame([], $this->calls('/content/init/'));
    }

    #[Test]
    public function a_picture_is_fetched_by_tiktok_from_our_own_domain_and_posted_once(): void
    {
        $this->staff();
        $this->connect();
        $item = $this->approved();

        $r = $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $this->choices())->assertOk()->json();
        $this->assertSame('posted', $r['result']['status']);
        $this->assertSame('https://www.tiktok.com/@blessluxeconnect/photo/7301', $r['result']['permalink']);

        $sent = $this->calls('/content/init/')[0]['body'];
        $this->assertSame(['PHOTO', 'DIRECT_POST', true], [$sent['media_type'], $sent['post_mode'], $sent['is_aigc']]);          // an AI picture wears TikTok's AI label
        $this->assertSame(['SELF_ONLY', false, true, false], [$sent['post_info']['privacy_level'], $sent['post_info']['disable_comment'], $sent['post_info']['brand_organic_toggle'], $sent['post_info']['brand_content_toggle']]);
        $this->assertSame('New in. $90.00', $sent['post_info']['description']);
        $this->assertSame('New in. $90.00', $item->fresh()->variants['tiktok']);                                                 // what was typed is kept
        $this->assertSame('posted', $item->fresh()->status);                                                                    // nothing else was owed

        // The address handed to TikTok is on OUR domain and answers with a JPEG itself — no redirect.
        $url = $sent['source_info']['photo_images'][0];
        $this->assertStringStartsWith('https://shop.test/api/store/agents/tiktok-picture/', $url);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $pic = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->buffer($pic->getContent()));
        $this->get(preg_replace('/[0-9a-f]{32}\.jpg$/', str_repeat('0', 32) . '.jpg', $path))->assertNotFound();                  // a guessed key opens nothing

        // Pressed again: the same post is handed back, nothing is sent twice.
        $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $this->choices())->assertOk()->assertJsonPath('result.status', 'posted');
        $this->assertCount(1, $this->calls('/content/init/'));
        $this->assertSame(1, DB::table('content_posts')->where('platform', 'tiktok')->count());
    }

    #[Test]
    public function a_reel_is_sent_as_bytes_and_the_page_asks_until_tiktok_has_finished(): void
    {
        $this->staff();
        $this->connect();
        $this->tiktok['duet_off'] = true;
        $this->tiktok['status'] = 'PROCESSING_UPLOAD';
        $item = $this->approved(['video_status' => 'ready', 'video_url' => Media::put('agents/reels', 'mp4', 'MP4-BYTES'), 'image_ai' => false]);

        $r = $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $this->choices(['privacy' => 'PUBLIC_TO_EVERYONE', 'duet' => true, 'stitch' => true, 'comment' => false]))->assertOk()->json();
        $this->assertSame('posting', $r['result']['status']);                           // TikTok is still working on it: not a failure
        $this->assertSame('posting', $r['post']['status']);

        $init = $this->calls('/video/init/')[0]['body'];
        $this->assertSame(['source' => 'FILE_UPLOAD', 'video_size' => 9, 'chunk_size' => 9, 'total_chunk_count' => 1], $init['source_info']);
        // Stitch was ticked; duet was ticked too but the ACCOUNT has duets off; comments were left off; a reel is always AI-made.
        $this->assertSame([true, false, true, true], [$init['post_info']['disable_duet'], $init['post_info']['disable_stitch'], $init['post_info']['disable_comment'], $init['post_info']['is_aigc']]);
        $put = $this->calls('PUT /put')[0];
        $this->assertSame(['bytes 0-8/9', 'MP4-BYTES'], [$put['headers']['Content-Range'][0], $put['raw']]);

        // Pressing Post again while TikTok has it asks how it went — it never uploads a second copy.
        $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $this->choices(['privacy' => 'PUBLIC_TO_EVERYONE']))->assertOk()->assertJsonPath('result.status', 'posting');
        $this->assertCount(1, $this->calls('/video/init/'));

        $this->tiktok['status'] = 'PUBLISH_COMPLETE';
        $s = $this->getJson("/api/admin/agents/items/{$item->id}/tiktok")->assertOk()->json();
        $this->assertSame(['posted', 'https://www.tiktok.com/@blessluxeconnect/video/7301', 'posted'], [$s['result']['status'], $s['result']['permalink'], $s['item_status']]);
    }

    #[Test]
    public function tiktoks_refusals_are_said_in_plain_words_and_the_draft_can_be_tried_again(): void
    {
        $this->staff();
        $this->connect();
        $item = $this->approved();

        // Before TikTok has reviewed the app it only takes private posts on a private account.
        $this->tiktok['refuse'] = 'unaudited_client_can_only_post_to_private_accounts';
        $r = $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $this->choices(['privacy' => 'PUBLIC_TO_EVERYONE']))->assertStatus(422)->json();
        $this->assertStringContainsString('has not reviewed the app yet', $r['result']['error']);
        $this->assertSame('failed', $r['post']['status']);

        // Taken, then failed in processing: the reason is kept and the next press starts afresh.
        $this->tiktok['refuse'] = null;
        $this->tiktok['status'] = 'FAILED';
        $r = $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $this->choices())->assertStatus(422)->json();
        $this->assertSame("TikTok refused the picture's size.", $r['result']['error']);

        $this->tiktok['status'] = 'PUBLISH_COMPLETE';
        $this->postJson("/api/admin/agents/items/{$item->id}/tiktok", $this->choices())->assertOk()->assertJsonPath('result.status', 'posted');
        $this->assertCount(3, $this->calls('/content/init/'));                          // refused, failed, taken — one row throughout
        $this->assertSame(1, DB::table('content_posts')->where('platform', 'tiktok')->count());
    }
}
