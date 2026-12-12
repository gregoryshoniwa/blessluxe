<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\ShopInfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A LOOKBOOK: several pieces in one post — a Facebook album, an Instagram carousel.
 *
 * It is put together from drafts a person has ALREADY approved (the owner asked for album
 * posts like the AI fashion pages make, Dec 2026, and chose real pieces over invented
 * dresses). That choice is the whole design:
 *  - every picture in it is of a piece the shop sells, was compared with its product
 *    photo by the Guard, and was looked at by a person — nothing new is generated, so a
 *    lookbook costs one small text call, not a picture each;
 *  - the Director only chooses WHICH of those drafts go together and writes a title and
 *    one line. It is shown our short references (l1, l2…), never a price: the list of
 *    pieces, prices and links under the line is written by code from the live records;
 *  - a piece that has sold out or been taken down since is LEFT OUT when it is posted,
 *    and a lookbook with fewer than MIN left is refused;
 *  - a lookbook is itself a draft: nothing is posted until a person approves it.
 */
class Lookbooks
{
    public const MIN = 3;
    public const MAX = 6;
    /** Drafts older than this aren't offered: the feed has moved on. */
    public const RECENT_DAYS = 30;
    public const TAGS = '#BLESSLUXE #ZimFashion #HarareFashion #Lookbook';

    /** The drafts a lookbook may be made from: approved or posted, with a picture, still buyable; one per piece, newest first. */
    public static function candidates(): array
    {
        $out = [];
        $seen = [];
        foreach (ContentItem::whereIn('status', ['approved', 'posted'])->whereNotNull('image_url')->where('created_at', '>=', now()->subDays(self::RECENT_DAYS))->orderByDesc('created_at')->limit(40)->get() as $i) {
            $key = $i->subject_type . ':' . $i->subject_id;
            if (isset($seen[$key]) || ! Brief::facts($i->subject_type, $i->subject_id)) continue;
            $seen[$key] = true;
            $out[] = $i;
            if (count($out) >= 14) break;
        }

        return $out;
    }

    /**
     * Have the Director put one together. One text call; with no usable answer the newest
     * pieces are used, so a press is never wasted.
     */
    public static function make(?string $adminId = null): array
    {
        if (! Agents::settings()['enabled']) throw new \RuntimeException('The agents are switched off.');
        $pool = self::candidates();
        if (count($pool) < self::MIN) throw new \RuntimeException('A lookbook needs at least ' . self::MIN . ' approved drafts from the last ' . self::RECENT_DAYS . ' days (' . count($pool) . ' so far). Approve a few more drafts first.');

        $list = [];
        foreach ($pool as $n => $i) {
            $list[] = 'l' . ($n + 1) . ': ' . $i->title . ' — ' . trim(($i->facts['department'] ?? '') . ' ' . ($i->facts['catalogue'] ?? '')) . ($i->subject_type === 'series' ? ' (a series)' : '');
        }
        $min = self::MIN;
        $max = min(self::MAX, count($pool));
        $voice = Agents::settings()['voice'];
        $cost = 0.0;
        $a = [];
        try {
            [$a, $cost] = Agents::ask(
                "You are the creative director of BLESSLUXE, a luxury fashion shop in Zimbabwe. You are putting together a LOOKBOOK: one social post showing several pieces that go together (an occasion, a season, a mood, a colour story).\n"
                . "Choose between {$min} and {$max} of the pieces listed, by their reference, in the order they should appear — the strongest first. Prefer pieces from the same department that suit one theme.\n"
                . "Write a title of at most 6 words and ONE warm, natural sentence of at most 25 words that introduces the set, the way a stylist would say it.\n"
                . "RULES: never mention a price, a discount, delivery, stock or urgency; never claim anyone bought, wore or loved a piece; no hashtags, no emojis, no links.\n"
                . ($voice !== '' ? "How the brand speaks: {$voice}\n" : '')
                . 'Answer with JSON only: {"pieces": ["l2", "l5", …], "title": "…", "intro": "…"}',
                "THE PIECES:\n" . implode("\n", $list),
                ['temperature' => 0.8],
            );
        } catch (OutOfBudget $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::info('[agents] the Director did not answer for a lookbook — the newest pieces are used', ['why' => $e->getMessage()]);
        }

        $chosen = [];
        foreach ((array) ($a['pieces'] ?? []) as $ref) {
            if (is_string($ref) && preg_match('/^l(\d+)$/i', trim($ref), $m) && isset($pool[(int) $m[1] - 1])) $chosen[(int) $m[1] - 1] = $pool[(int) $m[1] - 1];
        }
        $chosen = array_slice(array_values($chosen), 0, self::MAX);
        if (count($chosen) < self::MIN) $chosen = array_slice($pool, 0, min(self::MAX, max(self::MIN, 5)));

        $title = self::clean((string) ($a['title'] ?? ''), 80);
        $intro = self::clean((string) ($a['intro'] ?? ''), 300);
        // A line that breaks the rules is not kept; the list under it still says everything true.
        if ($intro !== '' && self::problems($title . ' ' . $intro)) $intro = '';
        if ($title === '' || self::problems($title)) $title = 'This week at BLESSLUXE';

        $id = (string) Str::ulid();
        DB::table('lookbooks')->insert(['id' => $id, 'status' => 'review', 'title' => $title, 'intro' => $intro ?: null, 'item_ids' => json_encode(array_map(fn ($i) => (string) $i->id, $chosen)),
            'cost' => $cost, 'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);

        return self::find($id);
    }

    private static function clean(string $s, int $max): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', preg_replace('~https?://\S+|#\w+~u', '', strip_tags($s)))), $max, '');
    }

    /** What a title or line may not say: a figure (prices are written by code), or a promise the shop doesn't make. */
    public static function problems(string $text): array
    {
        $issues = [];
        if (preg_match('/\$\s?\d|\b\d+\s?(usd|dollars?)\b/i', $text)) $issues[] = 'Leave prices out of the title and the line — each piece\'s price is written under it from the shop\'s records.';
        foreach (['free delivery', 'free shipping', 'discount', '% off', 'on sale', 'half price', 'guarantee', 'selling fast', 'last chance', 'limited stock', 'only a few left'] as $p) {
            if (str_contains(Str::lower($text), $p)) $issues[] = "It says \"{$p}\", which the shop doesn't promise.";
        }
        if (Guard::testimonial($text)) $issues[] = 'It reads as a testimonial.';

        return $issues;
    }

    /**
     * The pieces as they stand NOW: each draft with its live facts; one that can no longer
     * be bought is left out.
     *
     * @return list<array{item: ContentItem, facts: array}>
     */
    public static function pieces(object $lookbook): array
    {
        $ids = (array) json_decode((string) $lookbook->item_ids, true);
        $items = ContentItem::whereIn('id', $ids)->get()->keyBy('id');
        $out = [];
        foreach ($ids as $id) {
            $i = $items[$id] ?? null;
            if (! $i || ! $i->image_url || $i->status === 'rejected') continue;
            $facts = Brief::facts($i->subject_type, $i->subject_id);
            if ($facts) $out[] = ['item' => $i, 'facts' => $facts];
        }

        return $out;
    }

    /** The words for one platform, written by code: the line, then each piece with its live price. */
    public static function caption(object $lookbook, string $platform): string
    {
        $pieces = self::pieces($lookbook);
        $lines = [];
        $notes = [];
        foreach ($pieces as $n => $p) {
            $what = ($n + 1) . '. ' . $p['facts']['title'] . ' — ' . $p['facts']['price'] . ($p['facts']['type'] === 'series' ? ' (series)' : '');
            $lines[] = $platform === 'facebook' ? $what . "\n" . $p['facts']['link'] . '?utm_source=facebook&utm_medium=agents&utm_campaign=lookbook-' . $lookbook->id : $what;
            // Who is in a picture, and that it was made with AI — the same words the draft carries.
            if ($p['item']->image_ai) {
                $persona = Personas::of($p['item']);
                $notes[$persona ? Personas::line($persona) : Writer::AI_LINE] = true;
            }
        }
        $wa = ShopInfo::whatsappLink();
        $site = preg_replace('~^https?://~', '', rtrim((string) config('app.url'), '/'));
        $tail = $platform === 'facebook'
            ? ($wa ? "\n\n💬 Questions? WhatsApp us: " . ShopInfo::whatsappLink('Hi BLESSLUXE, I\'m interested in a piece from "' . $lookbook->title . '"') : '')
            : "\n\n" . $site . '/shop' . ($wa ? "\n💬 WhatsApp us: " . preg_replace('~^https://~', '', $wa) : '');
        $tail .= ShopInfo::telegramLine($platform !== 'facebook', $platform === 'facebook' && $tail === '' ? "\n\n" : "\n");

        return trim($lookbook->title . ($lookbook->intro ? "\n\n" . $lookbook->intro : '') . "\n\n" . implode($platform === 'facebook' ? "\n\n" : "\n", $lines)
            . "\n\nSwipe through, then tap the one you love." . $tail . ($notes ? "\n\n" . implode("\n", array_keys($notes)) : '') . ($platform === 'instagram' ? "\n\n" . self::TAGS : ''));
    }

    public static function find(string $id): ?array
    {
        $l = DB::table('lookbooks')->where('id', $id)->first();

        return $l ? self::shape($l) : null;
    }

    public static function shape(object $l): array
    {
        $pieces = self::pieces($l);
        $all = count((array) json_decode((string) $l->item_ids, true));

        return [
            'id' => (string) $l->id, 'status' => $l->status, 'title' => $l->title, 'intro' => (string) $l->intro,
            'pieces' => array_map(fn ($p) => ['id' => (string) $p['item']->id, 'title' => $p['facts']['title'], 'price' => $p['facts']['price'], 'image_url' => $p['item']->image_url, 'series' => $p['facts']['type'] === 'series'], $pieces),
            // Pieces that sold out or were taken down since it was made: they are left out of the post.
            'dropped' => $all - count($pieces),
            'captions' => ['facebook' => self::caption($l, 'facebook'), 'instagram' => self::caption($l, 'instagram')],
            'issues' => array_merge(self::problems($l->title . ' ' . $l->intro), count($pieces) < self::MIN ? ['Only ' . count($pieces) . ' of its pieces can still be bought — a lookbook needs ' . self::MIN . '.'] : []),
            'posts' => Publisher::posts((string) $l->id),
            'cost' => round((float) $l->cost, 4),
            'created_at' => \Illuminate\Support\Carbon::parse($l->created_at)->toIso8601String(),
        ];
    }

    /** Post an approved lookbook to one platform: once (the row is claimed first), with the pieces as they stand now. */
    public static function publish(string $id, string $platform, ?string $adminId = null): array
    {
        $result = fn (string $status, ?string $permalink, ?string $error) => ['status' => $status, 'permalink' => $permalink, 'error' => $error];
        $l = DB::table('lookbooks')->where('id', $id)->first();
        if (! $l || ! in_array($platform, Publisher::PLATFORMS, true)) return $result('failed', null, 'Unknown lookbook or platform.');
        if (! in_array($l->status, ['approved', 'posted'], true)) return $result('failed', null, 'Only an approved lookbook can be posted.');
        $connection = Publisher::connections()[$platform];
        if (! $connection['connected']) return $result('failed', null, (string) $connection['error']);

        $existing = DB::table('content_posts')->where('content_item_id', $id)->where('platform', $platform)->first();
        if ($existing?->status === 'posted') return $result('posted', $existing->permalink, null);
        if ($existing?->status === 'posting' && now()->subMinutes(3)->lt($existing->updated_at)) return $result('posting', null, 'This is being posted right now.');
        try {
            $existing
                ? DB::table('content_posts')->where('id', $existing->id)->update(['status' => 'posting', 'error' => null, 'admin_id' => $adminId, 'updated_at' => now()])
                : DB::table('content_posts')->insert(['content_item_id' => $id, 'platform' => $platform, 'status' => 'posting', 'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return $result('posting', null, 'This is being posted right now.');
        }
        $row = fn (array $patch) => DB::table('content_posts')->where('content_item_id', $id)->where('platform', $platform)->update($patch + ['updated_at' => now()]);
        $fail = function (string $why) use ($row, $result) {
            $row(['status' => 'failed', 'error' => $why]);

            return $result('failed', null, $why);
        };

        $pieces = self::pieces($l);
        if (count($pieces) < self::MIN) return $fail('Not posted — only ' . count($pieces) . ' of its pieces can still be bought. Make a new lookbook.');
        if ($why = self::problems($l->title . ' ' . $l->intro)) return $fail('Not posted — ' . $why[0]);

        try {
            set_time_limit(120);
            $items = array_map(fn ($p) => $p['item'], $pieces);
            [$postId, $permalink] = $platform === 'facebook'
                ? Publisher::albumToFacebook($items, self::caption($l, 'facebook'))
                : Publisher::albumToInstagram($items, self::caption($l, 'instagram'), (string) $connection['id']);
            $row(['status' => 'posted', 'external_id' => $postId, 'permalink' => $permalink, 'error' => null]);
            if ($l->status === 'approved') DB::table('lookbooks')->where('id', $id)->update(['status' => 'posted', 'posted_at' => now(), 'updated_at' => now()]);

            return $result('posted', $permalink, null);
        } catch (\Throwable $e) {
            $error = Str::limit(Publisher::scrub($e->getMessage()), 400, '…');
            Log::warning('[agents] could not post a lookbook', ['lookbook' => $id, 'platform' => $platform, 'error' => $error]);

            return $fail($error);
        }
    }
}
