<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Models\Product;
use App\Services\Couriers;
use App\Services\ProductEngagement;
use App\Support\Sizes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the agents are allowed to know. Everything a post says about a piece
 * or a series is read here, from the shop's own records, at the moment it is
 * needed — the model is never asked what something costs.
 */
class Brief
{
    public const NEW_DAYS = 14;

    /**
     * What could be posted about today, each with the reasons it might be
     * worth it. Pieces sold singly, published, in stock and with a photograph;
     * series that are open. Anything posted about in the last REST_DAYS is left out.
     *
     * @return list<array{type: string, id: string, product_id: ?string, title: string, signals: list<string>, price: ?string}>
     */
    public static function candidates(): array
    {
        $rested = ContentItem::where('created_at', '>=', now()->subDays(Agents::REST_DAYS))->whereNotIn('status', ['failed'])
            ->get(['subject_type', 'subject_id'])->map(fn ($i) => $i->subject_type . ':' . $i->subject_id)->flip();

        $base = fn () => Product::query()->soldSingly()->where('status', 'published')->whereNotNull('thumbnail')
            ->whereHas('variants', fn ($v) => $v->where('manage_inventory', false)->orWhere('inventory_quantity', '>', 0));

        $trending = ProductEngagement::trendingIds(8);
        $pools = [
            'new this fortnight' => $base()->where('created_at', '>=', now()->subDays(self::NEW_DAYS))->orderByDesc('created_at')->limit(8)->pluck('id')->all(),
            'trending with shoppers' => $base()->whereIn('id', $trending)->pluck('id')->all(),
            'a best seller' => $base()->where('purchases_count', '>', 0)->orderByDesc('purchases_count')->limit(8)->pluck('id')->all(),
        ];
        // A quiet shop still has something to say: fall back to the newest pieces.
        if (! array_filter($pools)) $pools['in the shop now'] = $base()->orderByDesc('created_at')->limit(8)->pluck('id')->all();

        $signals = [];
        foreach ($pools as $signal => $ids) foreach ($ids as $id) $signals[$id][] = $signal;

        $out = [];
        $products = Product::whereIn('id', array_keys($signals))->with(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd')])->get();
        foreach ($products as $p) {
            if (isset($rested['product:' . $p->id])) continue;
            $price = $p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min();
            if (! $price) continue;
            $s = $signals[$p->id];
            if ((int) $p->rating_count >= 3) $s[] = 'rated ' . number_format($p->rating_sum / $p->rating_count, 1) . ' by ' . $p->rating_count;
            $out[] = ['type' => 'product', 'id' => (string) $p->id, 'product_id' => (string) $p->id, 'title' => (string) $p->title, 'signals' => $s, 'price' => '$' . number_format($price / 100, 2)];
        }

        foreach (self::openSeries() as $c) {
            if (isset($rested['series:' . $c['id']])) continue;
            $s = [$c['claimed'] . ' of ' . $c['total'] . ' sizes taken'];
            if ($c['total'] - $c['claimed'] === 1) $s[] = 'ONE size left';
            if ($c['closes_in_hours'] !== null && $c['closes_in_hours'] <= 48) $s[] = 'closes in ' . $c['closes_in_hours'] . ' hours';
            $out[] = ['type' => 'series', 'id' => $c['id'], 'product_id' => $c['product_id'], 'title' => $c['title'], 'signals' => $s, 'price' => $c['price_label']];
        }

        return $out;
    }

    /**
     * The facts of one subject, as the Writer is told them and the Guard checks
     * them. Null when it can no longer be sold — the draft is then dropped.
     */
    public static function facts(string $type, string $id): ?array
    {
        return $type === 'series' ? self::seriesFacts($id) : self::productFacts($id);
    }

    private static function productFacts(string $id): ?array
    {
        $p = Product::query()->soldSingly()->where('status', 'published')
            ->with(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd'), 'catalogues.heading', 'images' => fn ($q) => $q->orderBy('rank')])->find($id);
        if (! $p) return null;
        $inStock = $p->variants->filter(fn ($v) => ! $v->manage_inventory || $v->inventory_quantity > 0);
        $price = $inStock->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min();
        if ($inStock->isEmpty() || ! $price) return null;

        $promise = Couriers::promise($p->sourcing, \App\Services\QuickSeries::shippingShare($p));
        $heading = $p->catalogues->map(fn ($c) => $c->heading)->filter()->first(fn ($h) => ! $h->is_sale);

        return array_filter([
            'type'        => 'product',
            'title'       => (string) $p->title,
            'price'       => '$' . number_format($price / 100, 2),
            'price_cents' => (int) $price,
            'shipping_cents' => \App\Services\QuickSeries::shippingShare($p),
            'sizes'       => self::sizes($inStock->pluck('title')),
            'delivery'    => $promise['note'],
            'about'       => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $p->description))), 500, '…') ?: null,
            'department'  => $heading?->name,
            'catalogue'   => $p->catalogues->first()?->name,
            'rating'      => (int) $p->rating_count >= 3 ? number_format($p->rating_sum / $p->rating_count, 1) . ' out of 5 from ' . $p->rating_count . ' shoppers' : null,
            'bought'      => (int) $p->purchases_count >= 3 ? $p->purchases_count . ' sold' : null,
            'photo'       => $p->thumbnail ?: $p->images->first()?->url,
            'link'        => rtrim((string) config('app.url'), '/') . '/shop/' . $p->handle,
        ], fn ($v) => $v !== null && $v !== []);
    }

    private static function seriesFacts(string $id): ?array
    {
        $c = collect(self::openSeries())->firstWhere('id', $id);
        if (! $c) return null;

        return array_filter([
            'type'        => 'series',
            'title'       => $c['title'],
            'price'       => $c['price_label'],
            'price_cents' => $c['price'],
            'shipping_cents' => $c['shipping_cents'] ?? null,
            'claimed'     => $c['claimed'] . ' of ' . $c['total'] . ' sizes are taken (held or paid)',
            'sizes'       => $c['open_sizes'],
            'closes'      => $c['closes_at'],
            'how'         => 'A series is a group buy, hold first and pay last: each buyer HOLDS one size, which costs nothing; when every size is held BLESSLUXE confirms the run with the supplier, and only then is everyone asked to pay (' . \App\Services\SeriesHolds::PAY_HOURS . ' hours to do it). When every size is paid the whole run is imported together at the series price. If it does not fill, or the supplier no longer has it, it closes and nobody has paid anything. No account needed.',
            // Said by the piece itself: in the price (their share of bringing the run in), or paid on collection. Never "free".
            'shipping'    => $c['shipping'] ?? 'Shipping will be paid on collection — never say delivery is free or included.',
            'department'  => $c['department'],
            'photo'       => $c['photo'],
            'link'        => rtrim((string) config('app.url'), '/') . '/shop/series/' . $c['code'],
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** Size labels in size order (XS→5XL, then numbers), each once. */
    private static function sizes($labels): array
    {
        return Sizes::sort(collect($labels)->filter()->unique()->map(fn ($l) => ['title' => (string) $l])->values())->pluck('title')->all();
    }

    /** Every open series with the state of its sizes, in a handful of queries. */
    private static function openSeries(): array
    {
        $campaigns = DB::table('pack_campaigns as c')->join('pack_definitions as d', 'd.id', '=', 'c.pack_definition_id')
            ->where('c.status', 'open')->whereNull('c.deleted_at')
            ->where(fn ($q) => $q->whereNull('c.expires_at')->orWhere('c.expires_at', '>', now()))
            ->get(['c.id', 'c.public_code', 'c.title', 'c.expires_at', 'd.title as definition_title', 'd.product_id']);
        if ($campaigns->isEmpty()) return [];

        $slots = DB::table('pack_slots as s')->join('product_variants as pv', 'pv.id', '=', 's.variant_id')
            ->leftJoin('variant_prices as vp', fn ($j) => $j->on('vp.variant_id', '=', 's.variant_id')->where('vp.currency_code', 'usd'))
            ->whereIn('s.pack_campaign_id', $campaigns->pluck('id'))->whereNull('s.deleted_at')
            ->get(['s.pack_campaign_id', 's.status', 's.size_label', 'vp.amount', 'pv.product_id'])->groupBy('pack_campaign_id');
        // The piece a series is for is the one its sizes belong to.
        foreach ($campaigns as $c) $c->product_id = $c->product_id ?: (($slots[$c->id] ?? collect())->first()?->product_id);
        $products = Product::whereIn('id', $campaigns->pluck('product_id')->filter())->with('catalogues.heading')->get()->keyBy('id');

        $out = [];
        foreach ($campaigns as $c) {
            $mine = $slots[$c->id] ?? collect();
            $price = $mine->pluck('amount')->filter()->min();
            if ($mine->isEmpty() || ! $price) continue;
            $product = $products[$c->product_id] ?? null;
            $out[] = [
                'id' => (string) $c->id, 'code' => (string) $c->public_code, 'product_id' => $c->product_id ? (string) $c->product_id : null,
                'title' => (string) ($c->title ?: $c->definition_title ?: $product?->title ?: 'Series'),
                'price' => (int) $price, 'price_label' => '$' . number_format($price / 100, 2),
                'total' => $mine->count(), 'claimed' => $mine->whereIn('status', ['reserved', 'paid'])->count(),
                'open_sizes' => self::sizes($mine->where('status', 'available')->pluck('size_label')),
                'closes_at' => $c->expires_at ? \Illuminate\Support\Carbon::parse($c->expires_at)->format('l j F, H:i') : null,
                'closes_in_hours' => $c->expires_at ? max(0, (int) now()->diffInHours($c->expires_at, false)) : null,
                'department' => $product?->catalogues->map(fn ($x) => $x->heading)->filter()->first(fn ($h) => ! $h->is_sale)?->name,
                'photo' => $product?->thumbnail,
                'shipping_cents' => \App\Services\QuickSeries::shippingShare($product),
                'shipping' => ($share = \App\Services\QuickSeries::shippingShare($product)) ? 'Shipping is NOT in this price: $' . number_format($share / 100, 2) . ' is added at checkout — each buyer\'s equal share of bringing the run in. Never call the price "all in".' : null,
            ];
        }

        return $out;
    }
}
