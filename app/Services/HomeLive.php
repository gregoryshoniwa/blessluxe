<?php

namespace App\Services;

use App\Http\Controllers\Api\PackController;
use App\Models\PackSlot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The live panel beside the home page's hero: what is happening in the shop, rolling past.
 * The owner asked for it (Dec 2026 — "the hero looks like a big waste of space"): sizes
 * taken in series, series one or two sizes from shipping, what buyers wrote, this month's
 * top buyers and top affiliates, pieces just sold.
 *
 * THE RULES IT KEEPS:
 *  - Every line is read from the records. Nothing is invented or repeated to look busy.
 *    Beside what CUSTOMERS did it carries what the SHOP did — series it opened, pieces that
 *    came in, a series' own closing date (the owner asked, Dec 2026: a new shop's panel was
 *    empty) — so it is full from stock alone; under MIN lines it is still not drawn at all.
 *  - A buyer is two initials, never a name — the series board's own rule (PAID sizes only,
 *    never a hold). A review carries the short name its writer already shows on the product
 *    page ("Rudo M."). A piece that sold names the piece, never the person.
 *  - An affiliate is shown by their SHOP's name, which is already public, and by rank only —
 *    never what they sold or earned.
 *  - No account's id leaves here either — a row's key is its place in the list (a test pins all of this).
 *  - No countdown, no "selling fast": a number here is a count that is true.
 */
class HomeLive
{
    public const MIN = 4;
    public const DAYS = 30;

    public static function feed(): array
    {
        return Cache::remember('home.live', 60, fn () => self::build());
    }

    public static function forget(): void
    {
        Cache::forget('home.live');
    }

    private static function build(): array
    {
        // What customers did, then what the SHOP did: series it opened, pieces that came in, real closing dates.
        // Those are as true as a sale, so a shop with stock but few buyers still has a full panel.
        $items = array_merge(self::joined(), self::filling(), self::reviews(), self::buyers(), self::affiliates(), self::sold(), self::closing(), self::series(), self::arrived());

        return ['items' => count($items) >= self::MIN ? $items : [], 'days' => self::DAYS, 'telegram' => ShopInfo::telegramLink()];
    }

    /** A piece that exists only as a series has no page of its own to link to. (Read as JSON: MySQL re-spaces it.) */
    private static function seriesOnly($metadata): bool
    {
        return (((array) json_decode((string) $metadata, true))['created_by'] ?? null) === 'quick_series';
    }

    /** The piece's own photo for each product id, in one query. */
    private static function thumbs(array $productIds): array
    {
        return $productIds ? DB::table('products')->whereIn('id', array_unique($productIds))->pluck('thumbnail', 'id')->all() : [];
    }

    /** Sizes TAKEN in the shop's own series (held, or paid) — initials, the size, the series. */
    private static function joined(): array
    {
        $slots = PackSlot::whereIn('pack_slots.status', ['reserved', 'paid'])->whereNull('pack_slots.deleted_at')->where('pack_slots.updated_at', '>=', now()->subDays(self::DAYS))
            ->whereHas('campaign', fn ($c) => $c->whereIn('status', ['open', 'filled'])->whereNull('owner_affiliate_id'))
            ->with(['customer:id,first_name,last_name', 'campaign:id,public_code,title,status,pack_definition_id', 'campaign.definition:id,title,product_id'])
            ->orderByDesc('pack_slots.updated_at')->limit(14)->get();
        $thumbs = self::thumbs($slots->map(fn ($s) => $s->campaign?->definition?->product_id)->filter()->all());

        return $slots->map(fn ($s) => [
            'kind' => 'joined', 'key' => 'j-' . $s->id, 'at' => $s->updated_at?->toIso8601String(),
            'who' => PackController::slotInitials($s), 'size' => $s->size_label,
            'title' => $s->campaign?->title ?: $s->campaign?->definition?->title, 'to' => '/shop/series/' . $s->campaign?->public_code,
            'image' => $thumbs[$s->campaign?->definition?->product_id] ?? null,
        ])->filter(fn ($i) => $i['title'])->values()->all();
    }

    /** Open series nearest to complete: how many sizes are taken (held or paid), how many are still open. */
    private static function filling(): array
    {
        $rows = DB::table('pack_campaigns as c')->join('pack_definitions as d', 'd.id', '=', 'c.pack_definition_id')
            ->join('pack_slots as s', fn ($j) => $j->on('s.pack_campaign_id', '=', 'c.id')->whereNull('s.deleted_at'))
            ->where('c.status', 'open')->whereNull('c.deleted_at')->whereNull('c.owner_affiliate_id')
            ->where(fn ($w) => $w->whereNull('c.expires_at')->orWhere('c.expires_at', '>', now()))
            ->groupBy('c.id', 'c.public_code', 'c.title', 'd.title', 'd.product_id', 'c.cover_url')
            ->selectRaw("c.id, c.public_code, c.title, d.title as piece, d.product_id, c.cover_url, COUNT(*) as total, SUM(CASE WHEN s.status IN ('reserved', 'paid') THEN 1 ELSE 0 END) as paid")
            ->havingRaw("SUM(CASE WHEN s.status IN ('reserved', 'paid') THEN 1 ELSE 0 END) > 0")
            ->orderByRaw("COUNT(*) - SUM(CASE WHEN s.status IN ('reserved', 'paid') THEN 1 ELSE 0 END)")->limit(6)->get();
        $thumbs = self::thumbs($rows->pluck('product_id')->all());

        return $rows->map(fn ($r) => [
            'kind' => 'filling', 'key' => 'f-' . $r->id, 'title' => $r->title ?: $r->piece, 'to' => '/shop/series/' . $r->public_code,
            'paid' => (int) $r->paid, 'total' => (int) $r->total, 'needs' => (int) $r->total - (int) $r->paid,
            'image' => $r->cover_url ?: ($thumbs[$r->product_id] ?? null),
        ])->filter(fn ($i) => $i['needs'] > 0)->values()->all();
    }

    /** What buyers wrote, as it is shown on the piece's own page — with the writer's stars when they left some. */
    private static function reviews(): array
    {
        return DB::table('product_comments as c')->join('products as p', 'p.id', '=', 'c.product_id')->join('customers as u', 'u.id', '=', 'c.customer_id')
            ->leftJoin('product_ratings as r', fn ($j) => $j->on('r.product_id', '=', 'c.product_id')->on('r.customer_id', '=', 'c.customer_id'))
            ->whereNull('c.hidden_at')->where('p.status', 'published')->whereNull('p.owner_affiliate_id')
            ->orderByDesc('c.created_at')->limit(8)
            ->get(['c.id', 'c.body', 'c.created_at', 'p.title', 'p.handle', 'p.thumbnail', 'p.metadata', 'u.first_name', 'u.last_name', 'r.stars'])
            ->filter(fn ($r) => mb_strlen(trim((string) $r->body)) >= 15 && ! self::seriesOnly($r->metadata))
            ->map(fn ($r) => [
                'kind' => 'review', 'key' => 'r-' . $r->id, 'at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
                'who' => (trim((string) $r->first_name) ?: 'A customer') . (trim((string) $r->last_name) !== '' ? ' ' . mb_strtoupper(mb_substr(trim($r->last_name), 0, 1)) . '.' : ''),
                'said' => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $r->body))), 110), 'stars' => $r->stars ? (int) $r->stars : null,
                'title' => $r->title, 'to' => '/shop/' . $r->handle, 'image' => $r->thumbnail,
            ])->values()->all();
    }

    /** Who bought the most pieces this month — two initials and a count. Account holders only. */
    private static function buyers(): array
    {
        return DB::table('orders as o')->join('order_line_items as l', 'l.order_id', '=', 'o.id')->join('customers as u', 'u.id', '=', 'o.customer_id')
            ->where('o.payment_status', 'paid')->whereNotIn('o.status', ['refunded', 'cancelled'])->where('o.created_at', '>=', now()->subDays(self::DAYS))
            ->groupBy('u.id', 'u.first_name', 'u.last_name')->selectRaw('u.id, u.first_name, u.last_name, SUM(l.quantity) as pieces')
            ->orderByDesc('pieces')->orderBy('u.id')->limit(5)->get()->values()
            ->map(fn ($r, $i) => ['kind' => 'buyer', 'key' => 'b-' . ($i + 1), 'rank' => $i + 1, 'who' => PackController::initials($r) ?: '··', 'pieces' => (int) $r->pieces])
            ->filter(fn ($b) => $b['pieces'] > 0)->values()->all();
    }

    /** The affiliates whose shops sold the most this month — the shop's public name and its place, never a figure. */
    private static function affiliates(): array
    {
        if (! SiteLinks::shows('affiliate')) return [];

        return DB::table('affiliate_sales as s')->join('affiliates as a', 'a.id', '=', 's.affiliate_id')
            ->where('a.status', 'active')->where('s.status', '!=', 'cancelled')->where('s.created_at', '>=', now()->subDays(self::DAYS))
            ->groupBy('a.id', 'a.code', 'a.storefront_title', 'a.first_name', 'a.last_name')->selectRaw('a.id, a.code, a.storefront_title, a.first_name, a.last_name, COUNT(*) as n')
            ->orderByDesc('n')->orderBy('a.id')->limit(5)->get()->values()
            ->map(fn ($a, $i) => [
                'kind' => 'affiliate', 'key' => 'a-' . ($i + 1), 'rank' => $i + 1, 'to' => '/affiliate/shop/' . $a->code,
                'who' => trim((string) $a->storefront_title) ?: (trim((string) $a->first_name) . (trim((string) $a->last_name) !== '' ? ' ' . mb_strtoupper(mb_substr(trim($a->last_name), 0, 1)) . '.' : '')) . '\'s shop',
            ])->all();
    }

    /** The shop's open series (first runs), as rows: sizes, how many are open, the price, the deadline. */
    private static function openSeries()
    {
        return DB::table('pack_campaigns as c')->join('pack_definitions as d', 'd.id', '=', 'c.pack_definition_id')
            ->join('pack_slots as s', fn ($j) => $j->on('s.pack_campaign_id', '=', 'c.id')->whereNull('s.deleted_at'))
            ->where('c.status', 'open')->whereNull('c.deleted_at')->whereNull('c.owner_affiliate_id')->whereNull('c.run_of')
            ->where(fn ($w) => $w->whereNull('c.expires_at')->orWhere('c.expires_at', '>', now()))
            ->groupBy('c.id', 'c.public_code', 'c.title', 'd.title', 'd.product_id', 'c.cover_url', 'c.created_at', 'c.expires_at')
            ->selectRaw("c.id, c.public_code, c.title, d.title as piece, d.product_id, c.cover_url, c.created_at, c.expires_at, COUNT(*) as total, SUM(CASE WHEN s.status = 'available' THEN 1 ELSE 0 END) as open")
            ->selectSub(fn ($x) => $x->from('pack_slots as ps')->join('variant_prices as vp', 'vp.variant_id', '=', 'ps.variant_id')->whereColumn('ps.pack_campaign_id', 'c.id')->whereNull('ps.deleted_at')->where('vp.currency_code', 'usd')->selectRaw('min(vp.amount)'), 'price')
            ->havingRaw("SUM(CASE WHEN s.status = 'available' THEN 1 ELSE 0 END) > 0");
    }

    private static function seriesLine(object $r, string $kind, array $thumbs, array $sizes): array
    {
        $run = \App\Support\Sizes::sort(collect($sizes[$r->id] ?? []), 'size_label')->pluck('size_label')->filter()->unique()->values();

        return [
            'kind' => $kind, 'key' => substr($kind, 0, 1) . 'o-' . $r->id, 'title' => $r->title ?: $r->piece, 'to' => '/shop/series/' . $r->public_code,
            'sizes' => $run->count() > 1 ? $run->first() . '–' . $run->last() : ($run->first() ?: null),
            'open' => (int) $r->open, 'total' => (int) $r->total, 'price' => $r->price ? '$' . number_format($r->price / 100, 2) : null,
            'at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
            'closes' => $r->expires_at ? \Illuminate\Support\Carbon::parse($r->expires_at)->toIso8601String() : null,
            'image' => $r->cover_url ?: ($thumbs[$r->product_id] ?? null),
        ];
    }

    private static function seriesLines($rows, callable $kind): array
    {
        $rows = $rows->unique('product_id')->values();
        $thumbs = self::thumbs($rows->pluck('product_id')->all());
        $sizes = DB::table('pack_slots')->whereIn('pack_campaign_id', $rows->pluck('id'))->whereNull('deleted_at')->get(['pack_campaign_id', 'size_label'])->groupBy('pack_campaign_id')->all();

        return $rows->map(fn ($r) => self::seriesLine($r, $kind($r), $thumbs, $sizes))->filter(fn ($i) => $i['title'])->values()->all();
    }

    /** Series the shop opened: "new" inside NEW_DAYS, simply "open" after — the newest first. */
    private static function series(): array
    {
        $fresh = now()->subDays(\App\Http\Controllers\Api\ProductController::NEW_DAYS);

        return self::seriesLines(self::openSeries()->orderByDesc('c.created_at')->limit(24)->get()->take(24),
            fn ($r) => \Illuminate\Support\Carbon::parse($r->created_at)->gte($fresh) ? 'opened' : 'open');
    }

    /** Series whose OWN deadline falls within a week, soonest first. A real date — nothing here counts down to a made-up one. */
    private static function closing(): array
    {
        return array_slice(self::seriesLines(self::openSeries()->whereNotNull('c.expires_at')->where('c.expires_at', '<=', now()->addDays(7))->orderBy('c.expires_at')->limit(12)->get(), fn () => 'closing'), 0, 6);
    }

    /** Pieces sold singly that came in during NEW_DAYS, with the price. */
    private static function arrived(): array
    {
        return \App\Models\Product::query()->soldSingly()->where('status', 'published')
            ->where('created_at', '>=', now()->subDays(\App\Http\Controllers\Api\ProductController::NEW_DAYS))
            ->whereNotNull('thumbnail')->orderByDesc('created_at')->limit(8)
            ->with(['variants.prices' => fn ($p) => $p->where('currency_code', 'usd')])->get()
            ->map(function ($p) {
                $price = $p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min();

                return [
                    'kind' => 'arrived', 'key' => 'n-' . $p->id, 'title' => $p->title, 'to' => '/shop/' . $p->handle, 'image' => $p->thumbnail,
                    'price' => $price ? '$' . number_format($price / 100, 2) : null, 'at' => $p->created_at?->toIso8601String(),
                    'local' => $p->sourcing !== 'import',
                ];
            })->all();
    }

    /** Pieces that just sold — the piece, never the person. */
    private static function sold(): array
    {
        return DB::table('order_line_items as l')->join('orders as o', 'o.id', '=', 'l.order_id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('o.payment_status', 'paid')->whereNotIn('o.status', ['refunded', 'cancelled'])->where('o.created_at', '>=', now()->subDays(14))
            ->where('p.status', 'published')->whereNull('p.owner_affiliate_id')
            ->orderByDesc('o.created_at')->limit(30)->get(['l.id', 'o.created_at', 'p.id as pid', 'p.title', 'p.handle', 'p.thumbnail', 'p.metadata'])
            ->filter(fn ($r) => ! self::seriesOnly($r->metadata))->unique('pid')->take(8)
            ->map(fn ($r) => ['kind' => 'sold', 'key' => 's-' . $r->id, 'at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(), 'title' => $r->title, 'to' => '/shop/' . $r->handle, 'image' => $r->thumbnail])
            ->values()->all();
    }
}
