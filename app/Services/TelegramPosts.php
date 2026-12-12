<?php

namespace App\Services;

use App\Http\Controllers\Api\PackController;
use App\Models\PackCampaign;
use App\Support\Sizes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The shop's Telegram channel: ONE post per series, kept true.
 *
 * A bot (made with @BotFather, an admin of the channel) posts each open series
 * — its photo, price, shipping, the size board and a "Hold your size" button —
 * and EDITS that same post as sizes are held and paid, so the channel reads like
 * the series page and never fills with stale posts.
 *
 *  - Every word is written here from the live records; no model is asked.
 *  - A taken size shows two initials, exactly as the series page does. Never a
 *    name, a phone or anything else about a person.
 *  - Only the shop's own series (not an affiliate's), and only the FIRST run of
 *    a series: the runs that open by themselves are the same piece, and the
 *    post's button leads to the page that offers them.
 *  - Once: `telegram_posts` has one row per series, claimed before Telegram is
 *    called. A post staff delete in Telegram is never put back.
 *  - A new series is posted by the sweep (`telegram:sync` runs every five minutes),
 *    at the pace STAFF set — `per_run` series every `every_minutes` (1 a day by
 *    default; `settings` key `telegram.posts`) so the channel is not flooded; a size
 *    held, freed or approved edits its post right after the request (`later`).
 *  - No token, or TELEGRAM_POSTS=false: all of it is a no-op.
 *
 * A department can have its own channel (TELEGRAM_CHANNEL_WOMEN / _MEN / _KIDS);
 * without one its series go to the main channel, tagged #women / #men / #kids.
 */
class TelegramPosts
{
    private const KEY = 'telegram.posts';
    /** How fast NEW series go up — staff's choice (the strip above Quick → Series). Edits to posts already up are never slowed. */
    public const DEFAULTS = ['per_run' => 1, 'every_minutes' => 1440];   // one a day (the owner's starting pace)
    public const LIMITS = ['per_run' => [1, 10], 'every_minutes' => [5, 1440]];
    public const MAX_EDITS = 25;       // posts looked at again per sweep
    private const CAPTION = 1024;      // Telegram's limit for a photo's caption

    public static function on(): bool
    {
        return (bool) config('services.telegram.posts', true) && self::token() !== '' && self::channel(null) !== null;
    }

    private static function token(): string
    {
        return trim((string) config('services.telegram.bot_token'));
    }

    /** The chat a department's series go to: its own channel if one is set, else the main one. */
    public static function channel(?string $department): ?string
    {
        $own = $department ? config("services.telegram.channels.{$department}") : null;

        return self::chat($own) ?? self::chat(config('services.telegram.channel'));
    }

    /** "@name", "name", "https://t.me/name" or "-100123…" → what the Bot API takes. */
    public static function chat(?string $given): ?string
    {
        $v = trim((string) $given);
        if ($v === '') return null;
        if (preg_match('~^-?\d{5,20}$~', $v)) return $v;
        $v = preg_replace('~^(https?://)?(t\.me|telegram\.me)/(s/)?~i', '', $v);
        $v = ltrim((string) $v, '@');

        return preg_match('~^[A-Za-z][A-Za-z0-9_]{3,31}$~', $v) ? '@' . $v : null;
    }

    /** @return array{per_run: int, every_minutes: int} */
    public static function settings(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        $out = [];
        foreach (self::DEFAULTS as $k => $default) {
            [$min, $max] = self::LIMITS[$k];
            $out[$k] = max($min, min($max, (int) (is_array($saved) && isset($saved[$k]) ? $saved[$k] : $default)));
        }

        return $out;
    }

    public static function setConfig(array $patch): array
    {
        $now = self::settings();
        foreach (self::DEFAULTS as $k => $_) {
            if (isset($patch[$k]) && is_numeric($patch[$k])) $now[$k] = (int) $patch[$k];
        }
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($now), 'updated_at' => now()]);

        return self::settings();
    }

    /** When the next new series may go up by itself: the last one's time plus the gap staff chose (null = now). */
    public static function nextNewAt(): ?\Illuminate\Support\Carbon
    {
        $last = DB::table('telegram_posts')->max('posted_at');
        if (! $last) return null;
        $at = \Illuminate\Support\Carbon::parse($last)->addMinutes(self::settings()['every_minutes']);

        return $at->isFuture() ? $at : null;
    }

    // ─── What is posted ────────────────────────────────────────────────────

    /**
     * The post for one series as it stands now: caption (HTML), button, photo,
     * where it goes — or null when it must not be posted at all.
     *
     * @return array{chat: string, caption: string, button: ?array, photo: ?string, open: bool}|null
     */
    public static function compose(PackCampaign $c, bool $anywhere = false): ?array
    {
        $c->loadMissing([
            'definition:id,title,description',
            'slots' => fn ($s) => $s->whereNull('deleted_at'),
            'slots.customer:id,first_name,last_name',
            'slots.variant.prices' => fn ($p) => $p->where('currency_code', 'usd'),
            'slots.variant.product.catalogues.heading',
            'slots.variant.product.images' => fn ($i) => $i->orderBy('rank'),
        ]);
        $slots = Sizes::sort($c->slots, 'size_label');
        $product = $slots->first()?->variant?->product;
        $price = $slots->map(fn ($s) => optional($s->variant?->prices->first())->amount)->filter()->min();
        $photo = $c->cover_url ?: $product?->thumbnail ?: $product?->images->first()?->url;
        if (! $product || ! $price || ! $photo) return null;

        $department = self::department($product);
        $chat = self::channel($department);
        // `$anywhere`: the same words for somewhere that isn't the Telegram channel (the WhatsApp card).
        if (! $chat && ! $anywhere) return null;
        $chat = (string) $chat;

        $site = rtrim((string) config('app.url'), '/');
        $page = $site . '/shop/series/' . $c->public_code;
        $title = SeriesHolds::title($c);
        $labels = $slots->pluck('size_label')->filter()->unique()->values();
        $run = $labels->count() > 1 ? ' · sizes ' . $labels->first() . '–' . $labels->last() : '';
        $colours = collect((array) $c->colours)->pluck('name')->filter()->all();
        $promise = Couriers::promise($product->sourcing, QuickSeries::shippingShare($product));
        $taken = $slots->where('status', '!=', 'available')->count();
        $gone = $c->deleted_at || ! in_array($c->status, ['open', 'filled'], true) || ($c->status === 'open' && $c->expires_at && $c->expires_at->isPast());
        $phase = $gone ? 'closed' : SeriesHolds::phase($c);
        $line = $gone ? [] : SeriesHolds::line($c);

        $head = '<b>' . self::esc($title . $run) . '</b>' . "\n" . '#series' . ($department ? ' #' . $department : '');
        $money = '<b>$' . number_format($price / 100, 2) . '</b> a piece · ' . self::esc($promise['label'] . ' · ' . $promise['eta']) . "\n" . self::esc(trim($promise['note']));
        $about = Str::limit(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($c->definition?->description ?: $product->description)), ENT_QUOTES, 'UTF-8'))), 220, '…');
        $colourLine = $colours ? 'Colours: ' . implode(', ', $colours) . ' — you choose as you hold.' : ($c->colour ? 'Colour: ' . $c->colour . '.' : '');

        if ($gone) {
            $caption = implode("\n\n", array_filter([$head, '<i>This series has closed.</i> See what is open now on the site.']));

            return ['chat' => $chat, 'caption' => $caption, 'button' => ['text' => 'See the open series', 'url' => $site . '/shop/series'], 'photo' => $photo, 'open' => false];
        }

        $board = $slots->map(function ($s) use ($line) {
            $who = PackController::slotInitials($s);
            $behind = (int) ($line[(string) $s->size_label]['behind'] ?? 0);
            $state = match ($s->status) {
                'available' => '🟢 open',
                'paid'      => '✅ paid' . ($who ? ' · ' . $who : ''),
                default     => '🟡 held' . ($who ? ' · ' . $who : ''),
            };

            return '<b>' . self::esc((string) $s->size_label) . '</b> — ' . self::esc($state) . ($behind ? " · +{$behind} in line" : '');
        })->implode("\n");

        [$status, $button] = match ($phase) {
            'filled'   => ['<b>This run is full and is being ordered.</b> Want one? Hold your size in the next run.', 'Hold a size in the next run'],
            'paying'   => ['<b>Confirmed with the supplier</b> — the holders are paying now. Want one? Hold your size in the next run.', 'Hold a size in the next run'],
            'checking' => ['<b>Every size is held.</b> We are confirming the run with the supplier. Want one? Tap in and hold your size in the next run.', 'Hold a size in the next run'],
            default    => ["{$taken} of {$slots->count()} sizes taken. Holding a size costs nothing: you pay only once every size is taken and we have confirmed the run with the supplier."
                . ($c->expires_at ? ' Open until ' . $c->expires_at->copy()->timezone('Africa/Harare')->format('D j M') . '.' : ''), 'Hold your size'],
        };

        $build = fn (string $about) => implode("\n\n", array_filter([$head, $money, self::esc($about), self::esc($colourLine), $board, $status]));
        $caption = $build($about);
        if (mb_strlen(strip_tags($caption)) > self::CAPTION - 20) $caption = $build('');   // the size board matters more than the description

        return ['chat' => $chat, 'caption' => $caption, 'button' => ['text' => $button, 'url' => $page], 'photo' => $photo, 'open' => true];
    }

    /**
     * The same post for WHATSAPP: the caption in WhatsApp's own marks (*bold*, _italic_), no hashtags,
     * the button's words and address, and the photo. Written from the same live records by the same
     * code as the Telegram post, so the two can never say different things. WhatsApp can't edit a
     * message once sent — whoever uses this sends what is true at that moment.
     *
     * @return array{text: string, button: string, url: string, photo: string, open: bool}|null
     */
    public static function forWhatsApp(PackCampaign $c): ?array
    {
        $post = self::compose($c, true);
        if (! $post) return null;
        $text = preg_replace('/^#\S+( #\S+)*$/m', '', $post['caption']);
        $text = preg_replace(['~</?b>~', '~</?i>~'], ['*', '_'], $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        $text = trim(preg_replace("/\n{3,}/", "\n\n", preg_replace("/[ \t]+\n/", "\n", $text)));

        return ['text' => $text, 'button' => $post['button']['text'], 'url' => $post['button']['url'], 'photo' => $post['photo'], 'open' => $post['open']];
    }

    /** A series' photo as JPEG bytes (WhatsApp shows no WebP) — or null when we don't hold the file. */
    public static function photoJpeg(PackCampaign $c): ?string
    {
        $post = self::compose($c, true);
        try {
            return $post ? self::jpeg(Media::get($post['photo'])) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** women | men | kids, from where the piece is filed — the hashtag, and which channel. */
    private static function department($product): ?string
    {
        $catalogue = $product->catalogues->first(fn ($c) => $c->heading && ! $c->heading->is_sale) ?? $product->catalogues->first();
        $name = Str::lower((string) $catalogue?->heading?->name);

        return match (true) {
            str_contains($name, 'women') => 'women',
            str_contains($name, 'men')   => 'men',
            str_contains($name, 'child') || str_contains($name, 'kid') => 'kids',
            default => null,
        };
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
    }

    // ─── Posting and keeping true ──────────────────────────────────────────

    /** After this request has answered: bring one series' post up to date. Never a reason for the request to fail. */
    public static function later(?string $campaignId): void
    {
        if (! $campaignId || ! self::on()) return;
        defer(function () use ($campaignId) {
            try { self::sync($campaignId, false); } catch (\Throwable $e) { Log::warning('[telegram] ' . $e->getMessage()); }
        });
    }

    /**
     * One series: post it if it never was (and `$mayPost`), else edit its post when what it says has changed.
     *
     * @return string posted | edited | same | skipped | failed | wait
     */
    public static function sync(string $campaignId, bool $mayPost = true): string
    {
        if (! self::on()) return 'skipped';
        $c = PackCampaign::withTrashed()->find($campaignId);
        if (! $c) return 'skipped';
        // A run that opened by itself is the same piece: it moves its first run's post (the line), never has its own.
        if ($c->run_of) return self::sync($c->run_of, false);

        $row = DB::table('telegram_posts')->where('pack_campaign_id', $c->id)->first();
        if ($row && in_array($row->state, ['gone', 'closed'], true)) return 'skipped';
        if (! $row && (! $mayPost || $c->owner_affiliate_id || $c->deleted_at || $c->status !== 'open' || ($c->expires_at && $c->expires_at->isPast()))) return 'skipped';

        $post = self::compose($c);
        if (! $post) return 'skipped';
        $hash = sha1($post['caption'] . '|' . json_encode($post['button']));
        $markup = json_encode(['inline_keyboard' => [[$post['button']]]]);

        if (! $row || ! $row->message_id) {
            if (! $mayPost) return 'skipped';
            // Claimed first: two sweeps at once post it once.
            if (! $row) {
                $id = (string) Str::ulid();
                if (! DB::table('telegram_posts')->insertOrIgnore(['id' => $id, 'pack_campaign_id' => $c->id, 'chat' => $post['chat'], 'state' => 'posting', 'created_at' => now(), 'updated_at' => now()])) return 'skipped';
            } elseif (! DB::table('telegram_posts')->where('id', $row->id)->where('state', 'failed')->update(['state' => 'posting', 'updated_at' => now()])) {
                return 'skipped';   // someone else is posting it now
            } else {
                $id = $row->id;
            }

            $r = self::sendPhoto($post['chat'], $post['photo'], $post['caption'], $markup);
            if (! $r['ok']) {
                DB::table('telegram_posts')->where('id', $id)->update(['state' => 'failed', 'error' => Str::limit($r['error'], 480), 'updated_at' => now()]);

                return $r['wait'] ? 'wait' : 'failed';
            }
            DB::table('telegram_posts')->where('id', $id)->update([
                'state' => $post['open'] ? 'posted' : 'closed', 'chat' => $post['chat'], 'message_id' => $r['message_id'],
                'hash' => $hash, 'error' => null, 'posted_at' => now(), 'updated_at' => now(),
            ]);

            return 'posted';
        }

        if ($row->hash === $hash) return 'same';
        $r = self::call('editMessageCaption', ['chat_id' => $row->chat, 'message_id' => (int) $row->message_id, 'caption' => $post['caption'], 'parse_mode' => 'HTML', 'reply_markup' => $markup]);
        if (! $r['ok'] && str_contains($r['error'], 'not modified')) $r['ok'] = true;
        if (! $r['ok']) {
            // Staff deleted the post in Telegram: that is their decision, and it is not put back.
            $deleted = (bool) preg_match('~message to edit not found|message can\'t be edited|MESSAGE_ID_INVALID~i', $r['error']);
            DB::table('telegram_posts')->where('id', $row->id)->update(['state' => $deleted ? 'gone' : $row->state, 'error' => Str::limit($r['error'], 480), 'updated_at' => now()]);

            return $r['wait'] ? 'wait' : 'failed';
        }
        DB::table('telegram_posts')->where('id', $row->id)->update(['hash' => $hash, 'state' => $post['open'] ? 'posted' : 'closed', 'error' => null, 'updated_at' => now()]);

        return 'edited';
    }

    /**
     * A person pressed the Telegram button on ONE series: post it now, whatever the pace — or, when it
     * is already up (or its post was deleted, or failed), take the old post down and put it up again
     * as a new one at the foot of the channel. A run that opened by itself posts its first run.
     *
     * @return array{ok: bool, did?: string, error?: string}
     */
    public static function repost(string $campaignId): array
    {
        if (! self::on()) return ['ok' => false, 'error' => 'Telegram is not connected.'];
        $c = PackCampaign::find($campaignId);
        if ($c?->run_of) $c = PackCampaign::find($c->run_of);
        if (! $c) return ['ok' => false, 'error' => 'That series is not there any more.'];
        if ($c->owner_affiliate_id) return ['ok' => false, 'error' => 'An affiliate\'s own series is not posted to the shop\'s channel.'];
        if ($c->status !== 'open' || ($c->expires_at && $c->expires_at->isPast())) return ['ok' => false, 'error' => 'Only an open series can be posted.'];
        if (! self::compose($c)) return ['ok' => false, 'error' => 'This series has no photo or no price yet, so there is nothing to post.'];

        $lock = Cache::lock('telegram:repost:' . $c->id, 60);
        if (! $lock->get()) return ['ok' => false, 'error' => 'It is being posted right now.'];
        try {
            $row = DB::table('telegram_posts')->where('pack_campaign_id', $c->id)->first();
            $again = (bool) $row?->message_id;
            // The old post comes down first (Telegram refuses after 48 hours — then it simply stays, and a new one goes up).
            if ($again) self::call('deleteMessage', ['chat_id' => $row->chat, 'message_id' => (int) $row->message_id]);
            if ($row) DB::table('telegram_posts')->where('id', $row->id)->delete();

            $r = self::sync($c->id, true);
            if ($r !== 'posted') return ['ok' => false, 'error' => DB::table('telegram_posts')->where('pack_campaign_id', $c->id)->value('error') ?: 'Telegram did not take the post.'];

            return ['ok' => true, 'did' => $again ? 'reposted' : 'posted'];
        } finally {
            $lock->release();
        }
    }

    /** posted | closed | gone | failed | posting per series id — for the admin list's Telegram icon. */
    public static function states(iterable $campaignIds): array
    {
        return DB::table('telegram_posts')->whereIn('pack_campaign_id', collect($campaignIds)->all())->pluck('state', 'pack_campaign_id')->all();
    }

    /**
     * The sweep: every live post is checked against the series, then — when the gap
     * staff chose since the last new post has passed — up to `per_run` series that
     * have no post yet go up, oldest first.
     *
     * @return array{posted: int, edited: int, failed: int, waiting: int, error: ?string}
     */
    public static function sweep(bool $now = false): array
    {
        $out = ['posted' => 0, 'edited' => 0, 'failed' => 0, 'waiting' => 0, 'error' => null];
        if (! self::on()) return $out + ['off' => true];
        $lock = Cache::lock('telegram:sweep', 120);
        if (! $lock->get()) return $out;

        try {
            $live = DB::table('telegram_posts')->where('state', 'posted')->orderBy('updated_at')->limit(self::MAX_EDITS)->pluck('pack_campaign_id');
            foreach ($live as $id) {
                $r = self::sync($id, false);
                if ($r === 'edited') $out['edited']++;
                if ($r === 'failed') $out['failed']++;
                if ($r === 'wait') return $out + ['error' => 'Telegram asked us to slow down. The rest follow on the next run.'];
                // Looked at: it goes to the back of the queue, so a long channel is covered across runs.
                DB::table('telegram_posts')->where('pack_campaign_id', $id)->where('state', 'posted')->update(['updated_at' => now()]);
            }

            // New series go up at the pace staff chose; a press of the button (`$now`) posts one batch regardless.
            $new = ! $now && self::nextNewAt() ? collect() : self::unposted()->orderBy('pack_campaigns.created_at')->limit(self::settings()['per_run'])->pluck('pack_campaigns.id');
            foreach ($new as $id) {
                $r = self::sync($id, true);
                if ($r === 'posted') $out['posted']++;
                if ($r === 'failed') $out['failed']++;
                if ($r === 'wait') break;
            }
            $out['waiting'] = self::unposted()->count();
            $out['error'] = DB::table('telegram_posts')->whereNotNull('error')->orderByDesc('updated_at')->value('error');
        } finally {
            $lock->release();
        }

        return $out;
    }

    /** Open series of the shop's own, first runs only, with no post yet (or one that failed to go up). */
    private static function unposted()
    {
        return DB::table('pack_campaigns')
            ->leftJoin('telegram_posts', 'telegram_posts.pack_campaign_id', '=', 'pack_campaigns.id')
            ->where('pack_campaigns.status', 'open')->whereNull('pack_campaigns.deleted_at')
            ->whereNull('pack_campaigns.owner_affiliate_id')->whereNull('pack_campaigns.run_of')
            ->where(fn ($q) => $q->whereNull('pack_campaigns.expires_at')->orWhere('pack_campaigns.expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('telegram_posts.id')->orWhere('telegram_posts.state', 'failed'));
    }

    // ─── For the admin page ────────────────────────────────────────────────

    /** What staff see above the series list: is it connected, how many are up, what went wrong last. */
    public static function status(bool $ask = false): array
    {
        $out = [
            'on' => self::on(),
            'has_token' => self::token() !== '',
            'channel' => self::chat(config('services.telegram.channel')),
            'posted' => DB::table('telegram_posts')->whereIn('state', ['posted', 'closed'])->count(),
            'waiting' => self::on() ? self::unposted()->count() : 0,
            'error' => DB::table('telegram_posts')->whereNotNull('error')->orderByDesc('updated_at')->value('error'),
            'pace' => self::settings(), 'limits' => self::LIMITS,
            'next_at' => self::nextNewAt()?->toIso8601String(),
        ];
        if ($ask && $out['on']) $out['check'] = Cache::remember('telegram:check', 60, fn () => self::check());

        return $out;
    }

    /**
     * Asks Telegram: is the token a bot, does it see the channel, may it post and edit there?
     *
     * @return array{ok: bool, bot: ?string, channel: ?string, problem: ?string}
     */
    public static function check(): array
    {
        $out = ['ok' => false, 'bot' => null, 'channel' => null, 'problem' => null];
        $me = self::call('getMe', []);
        if (! $me['ok']) return ['problem' => 'Telegram does not accept the bot token (TELEGRAM_BOT_TOKEN): ' . $me['error']] + $out;
        $out['bot'] = '@' . ($me['result']['username'] ?? '?');

        $chat = self::channel(null);
        $c = self::call('getChat', ['chat_id' => $chat]);
        if (! $c['ok']) return ['problem' => "The bot cannot see the channel {$chat} (TELEGRAM_CHANNEL). Is that its public username, and is the bot an admin there? Telegram says: " . $c['error']] + $out;
        $out['channel'] = (string) ($c['result']['title'] ?? $chat);

        $m = self::call('getChatMember', ['chat_id' => $chat, 'user_id' => $me['result']['id'] ?? 0]);
        $role = $m['result']['status'] ?? null;
        if (! $m['ok'] || ! in_array($role, ['administrator', 'creator'], true)) return ['problem' => "{$out['bot']} is not an admin of {$out['channel']}. Add it under Administrators."] + $out;
        if ($role === 'administrator' && (empty($m['result']['can_post_messages']) || empty($m['result']['can_edit_messages']))) {
            return ['problem' => "{$out['bot']} is an admin of {$out['channel']} but may not post and edit messages. Switch on Manage Messages for it."] + $out;
        }

        return ['ok' => true] + $out;
    }

    // ─── Telegram's Bot API ────────────────────────────────────────────────

    /** The photo goes up as BYTES where we hold the file (Telegram then never has to fetch our bucket), else by its address. */
    /** One Bot API call for the bot's other work (the webhook, a person's own messages). The token never leaves here. */
    public static function api(string $method, array $fields): array
    {
        return self::call($method, $fields);
    }

    /**
     * The bytes of a file someone sent the bot (a forwarded photo), by Telegram's file id. Telegram
     * serves it from an address that holds the token, so it is fetched here and nowhere else, never
     * logged. Null when it can't be had (gone, over Telegram's 20 MB bot limit, or not a picture-size file).
     */
    public static function file(string $fileId, int $maxBytes = 10_000_000): ?string
    {
        $f = self::call('getFile', ['file_id' => $fileId]);
        $path = (string) ($f['result']['file_path'] ?? '');
        if (! $f['ok'] || $path === '' || (int) ($f['result']['file_size'] ?? 0) > $maxBytes) return null;
        try {
            $res = Http::timeout(20)->connectTimeout(6)->get('https://api.telegram.org/file/bot' . self::token() . '/' . $path);
        } catch (\Throwable $e) {
            return null;
        }
        $bytes = $res->successful() ? $res->body() : '';

        return $bytes !== '' && strlen($bytes) <= $maxBytes ? $bytes : null;
    }

    /**
     * A message to ONE chat (someone who pressed Start on the bot): a photo with its caption when there
     * is one, else words; an optional button.
     *
     * @param array{text: string, url: string}|null $button
     */
    public static function direct(string $chat, ?string $photo, string $html, ?array $button): array
    {
        $markup = $button ? json_encode(['inline_keyboard' => [[['text' => $button['text'], 'url' => $button['url']]]]]) : null;
        if ($photo) {
            $r = self::sendPhoto($chat, $photo, $html, (string) ($markup ?? json_encode(['inline_keyboard' => []])));
            if ($r['ok']) return $r;
        }

        return self::call('sendMessage', array_filter(['chat_id' => $chat, 'text' => $html, 'parse_mode' => 'HTML', 'reply_markup' => $markup, 'disable_web_page_preview' => 'true']));
    }

    private static function sendPhoto(string $chat, string $photo, string $caption, string $markup): array
    {
        $fields = ['chat_id' => $chat, 'caption' => $caption, 'parse_mode' => 'HTML', 'reply_markup' => $markup];
        $bytes = null;
        try { $bytes = self::jpeg(Media::get($photo)); } catch (\Throwable) { /* by address instead */ }

        if ($bytes === null) {
            $url = preg_match('~^https?://~i', $photo) ? $photo : rtrim((string) config('app.url'), '/') . '/' . ltrim($photo, '/');
            $r = self::call('sendPhoto', $fields + ['photo' => $url]);
        } else {
            $r = self::call('sendPhoto', $fields, ['photo' => $bytes]);
        }

        return $r + ['message_id' => $r['result']['message_id'] ?? null];
    }

    /** Any picture we hold → a JPEG Telegram shows as a photo (a WebP would arrive as a sticker), longest side 2000. */
    private static function jpeg(?string $bytes): ?string
    {
        if ($bytes === null || $bytes === '' || ! function_exists('imagecreatefromstring')) return null;
        $im = @imagecreatefromstring($bytes);
        if (! $im) return null;
        $w = imagesx($im); $h = imagesy($im);
        $scale = min(1, 2000 / max($w, $h));
        $nw = max(1, (int) round($w * $scale)); $nh = max(1, (int) round($h * $scale));
        $canvas = imagecreatetruecolor($nw, $nh);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 250, 247, 242));   // cream under any transparency
        imagecopyresampled($canvas, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start(); imagejpeg($canvas, null, 88); $out = (string) ob_get_clean();
        imagedestroy($im); imagedestroy($canvas);

        return $out !== '' ? $out : null;
    }

    /**
     * One Bot API call. The token is part of Telegram's address, so an exception's
     * message (which would carry that address) is never logged or returned.
     *
     * @return array{ok: bool, result: mixed, error: string, wait: bool}
     */
    private static function call(string $method, array $fields, array $files = []): array
    {
        try {
            $http = Http::timeout(20)->connectTimeout(6);
            foreach ($files as $name => $bytes) $http = $http->attach($name, $bytes, 'photo.jpg');
            $url = 'https://api.telegram.org/bot' . self::token() . '/' . $method;
            $res = $files ? $http->post($url, $fields) : $http->asForm()->post($url, $fields);
            $body = (array) $res->json();
        } catch (\Throwable $e) {
            return ['ok' => false, 'result' => null, 'error' => 'Telegram could not be reached (' . class_basename($e) . ').', 'wait' => false];
        }
        if (! empty($body['ok'])) return ['ok' => true, 'result' => $body['result'] ?? null, 'error' => '', 'wait' => false];

        return ['ok' => false, 'result' => null, 'error' => (string) ($body['description'] ?? ('HTTP ' . $res->status())), 'wait' => $res->status() === 429];
    }
}
