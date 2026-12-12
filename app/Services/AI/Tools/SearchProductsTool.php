<?php

namespace App\Services\AI\Tools;

use App\Models\Product;
use App\Services\AI\AgentContext;

class SearchProductsTool extends AiTool
{
    public function definition(): array
    {
        return [
            'name' => 'search_products',
            'description' => "Search everything BLESSLUXE sells right now. The answer has TWO lists: `products` (pieces bought one at a time) and `series` (open group buys — a piece sold only by joining its series, each at /shop/series/{code}). A department can have series and no single pieces, or the other way round — so NEVER say the shop has no women's, men's or children's wear until BOTH lists are empty for it; `on_offer` counts what is open in every department. Supports Women, Men, Children, Sale departments and garment-level categories. Use this for any catalog claim — never hallucinate the assortment.",
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'query'      => ['type' => 'string', 'description' => 'Free-text search'],
                    'category'   => ['type' => 'string', 'description' => 'Heading or catalogue handle (women, men, children, sale, dresses, …).'],
                    'colors'     => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The colour(s) the shopper asked for. Each result then says `in_colour_asked`: yes, no or not on record.'],
                    'sizes'      => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Size filter'],
                    'price_min'  => ['type' => 'number', 'description' => 'Minimum price in dollars'],
                    'price_max'  => ['type' => 'number', 'description' => 'Maximum price in dollars'],
                    'sort_by'    => ['type' => 'string', 'enum' => ['newest', 'price-asc', 'price-desc', 'featured'], 'description' => 'Sort order'],
                    'limit'      => ['type' => 'number', 'description' => 'Max results (1–12).'],
                ],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        $limit = max(1, min(12, (int) ($params['limit'] ?? 6)));
        $query = trim((string) ($params['query'] ?? ''));
        $category = trim((string) ($params['category'] ?? ''));

        // LUXE must not recommend what the shop it is standing in doesn't sell.
        $q = \App\Services\AffiliatePricing::scopeToShop(Product::query()->soldSingly()->where('status', 'published'));
        if ($query !== '') {
            $q->where(function ($qq) use ($query) {
                $qq->where('title', 'like', "%{$query}%")
                   ->orWhere('subtitle', 'like', "%{$query}%")
                   ->orWhere('handle', 'like', "%{$query}%");
            });
        }
        if ($category !== '') {
            $q->whereHas('catalogues', function ($qq) use ($category) {
                $qq->where('handle', $category)
                   ->orWhereHas('heading', fn ($qh) => $qh->where('handle', $category));
            });
        }
        $sort = $params['sort_by'] ?? 'featured';
        match ($sort) {
            'newest'     => $q->orderByDesc('created_at'),
            'price-asc'  => $q->orderBy('created_at'),
            'price-desc' => $q->orderByDesc('created_at'),
            default      => $q->orderByDesc('created_at'),
        };

        $q->with([
            'variants' => fn ($qq) => $qq->orderBy('created_at'),
            'variants.prices' => fn ($qq) => $qq->where('currency_code', 'usd'),
        ]);

        $wanted = array_values(array_filter(array_map(fn ($c) => trim((string) $c), (array) ($params['colors'] ?? []))));
        $products = $q->limit($limit)->get()->map(function ($p) use ($wanted) {
            $colours = \App\Services\AI\Colours::fromVariants($p->variants->pluck('title'));
            $price = optional($p->variants->first()?->prices->first())->amount;
            $inStock = $p->variants->contains(fn ($v) => ! $v->manage_inventory || $v->inventory_quantity > 0);
            return [
                'id'         => $p->id,
                'handle'     => $p->handle,
                'title'      => $p->title,
                'subtitle'   => $p->subtitle,
                'thumbnail'  => $p->thumbnail,
                'price'      => $price,
                'price_label'=> $price !== null ? '$' . number_format($price / 100, 2) : null,
                'inStock'    => $inStock,
                'shipping'   => $p->sourcing === 'import' ? self::shippingWords($p) : 'already in Zimbabwe — no shipping to pay',
            ] + \App\Services\AI\Colours::fields($colours) + ($wanted ? ['in_colour_asked' => \App\Services\AI\Colours::has($colours, $wanted)] : []);
        })->all();

        $series = self::series($query, $category, $limit, $wanted);

        return $this->ok([
            'products' => $products,
            'count'    => count($products),
            // Group buys: most of the shop's range lives here. Each is joined on its own page, never added to a bag.
            'series'       => $series,
            'series_count' => count($series),
            // Colour is only what `colours` says. Asked for one: `in_colour_asked` is yes / no / not on record for each piece.
            'colour_rule'  => 'Only name a colour listed in a piece\'s `colours`. If the colour they asked for is not listed, say plainly that it doesn\'t come in that colour and name the colours it does come in. Never offer a piece as being in a colour it isn\'t listed in.',
            // What is really on offer, by department — so "nothing matched" is never mistaken for "we don't sell it".
            'on_offer'     => self::onOffer(),
        ]);
    }

    /**
     * Open series matching the search, one per piece (a piece in two size runs is
     * two series with the same picture — the nearest to shipping speaks for it).
     * None inside an affiliate's hand-picked shop: series are BLESSLUXE's own.
     */
    private static function series(string $query, string $category, int $limit, array $wanted = []): array
    {
        if (self::curated()) return [];

        $q = self::openSeries()->with(['definition:id,title', 'slots' => fn ($s) => $s->whereNull('deleted_at'), 'slots.variant.prices' => fn ($p) => $p->where('currency_code', 'usd'), 'slots.variant.product:id,metadata,sourcing']);
        $viaProduct = fn ($cb) => $q->whereHas('slots', fn ($s) => $s->whereNull('deleted_at')->whereHas('variant.product', $cb));
        if ($category !== '') {
            $viaProduct(fn ($p) => $p->whereHas('catalogues', fn ($c) => $c->where('handle', $category)->orWhereHas('heading', fn ($h) => $h->where('handle', $category))));
        }
        if ($query !== '') {
            $like = "%{$query}%";
            $q->where(fn ($w) => $w->where('title', 'like', $like)
                ->orWhereHas('definition', fn ($d) => $d->where('title', 'like', $like)->orWhere('description', 'like', $like))
                // "dress" finds a series filed under Dresses, "women" one filed under Women, whatever its title says.
                ->orWhereHas('slots.variant.product.catalogues', fn ($c) => $c->where('name', 'like', $like)->orWhereHas('heading', fn ($h) => $h->where('name', 'like', $like))));
        }

        $out = [];
        foreach ($q->orderByDesc('id')->limit(120)->get() as $c) {
            $key = $c->pack_definition_id . '|' . $c->colour;
            $slots = $c->slots;
            // Held or paid: a size nobody else can take. Nobody pays until the series is complete and confirmed.
            $paid = $slots->whereIn('status', ['reserved', 'paid'])->count();
            if (isset($out[$key]) && $out[$key]['_paid'] >= $paid) continue;
            $price = $slots->map(fn ($s) => optional($s->variant?->prices->first())->amount)->filter()->min();
            $out[$key] = [
                '_paid'       => $paid,
                'code'        => $c->public_code,
                'title'       => $c->title ?? $c->definition?->title,
                'path'        => '/shop/series/' . $c->public_code,
                'price_label' => $price ? '$' . number_format($price / 100, 2) : null,
                'sizes_open'  => $slots->where('status', 'available')->pluck('size_label')->filter()->unique()->values()->all(),
                'claimed'     => $paid . ' of ' . $slots->count(),                       // sizes held or paid, of all
                'stage'       => ['collecting' => 'taking holds — holding a size is free, nobody pays yet', 'checking' => 'every size is held — being confirmed with the supplier, nobody pays yet', 'paying' => 'confirmed with the supplier — holders are paying; an open size can be held and paid for now'][\App\Services\SeriesHolds::phase($c, $slots->where('status', 'available')->count())] ?? null,
                'shipping'    => self::shippingWords($slots->first()?->variant?->product),
                'closes'      => $c->expires_at?->toFormattedDateString(),
            ] + \App\Services\AI\Colours::fields($colours = \App\Services\AI\Colours::ofSeries($c, $slots->map(fn ($s) => (string) $s->variant?->title)))
              + ($wanted ? ['in_colour_asked' => \App\Services\AI\Colours::has($colours, $wanted)] : []);
        }
        // The fullest first — the one closest to shipping is the one worth joining.
        usort($out, fn ($a, $b) => $b['_paid'] <=> $a['_paid']);

        return array_map(fn ($r) => array_diff_key($r, ['_paid' => 1]), array_slice(array_values($out), 0, $limit));
    }

    /** How many single pieces and open series each department has — two small grouped queries. */
    private static function onOffer(): array
    {
        $out = [];
        $singles = \Illuminate\Support\Facades\DB::table('product_catalogue_map as m')->join('catalogues as c', 'c.id', '=', 'm.catalogue_id')->join('headings as h', 'h.id', '=', 'c.heading_id')
            ->whereIn('m.product_id', \App\Services\AffiliatePricing::scopeToShop(Product::query()->soldSingly()->where('status', 'published'))->select('products.id'))
            ->groupBy('h.name')->selectRaw('h.name as department, count(distinct m.product_id) as n')->pluck('n', 'department');
        foreach ($singles as $department => $n) $out[$department]['single_pieces'] = (int) $n;

        if (! self::curated()) {
            $series = \Illuminate\Support\Facades\DB::table('pack_slots as s')->join('product_variants as v', 'v.id', '=', 's.variant_id')
                ->join('product_catalogue_map as m', 'm.product_id', '=', 'v.product_id')->join('catalogues as c', 'c.id', '=', 'm.catalogue_id')->join('headings as h', 'h.id', '=', 'c.heading_id')
                ->whereIn('s.pack_campaign_id', self::openSeries()->select('id'))->whereNull('s.deleted_at')
                ->groupBy('h.name')->selectRaw('h.name as department, count(distinct s.pack_campaign_id) as n')->pluck('n', 'department');
            foreach ($series as $department => $n) $out[$department]['open_series'] = (int) $n;
        }

        return array_map(fn ($d) => ['single_pieces' => $d['single_pieces'] ?? 0, 'open_series' => $d['open_series'] ?? 0], $out);
    }

    /** What the piece itself says about shipping — the one answer she may give. */
    private static function shippingWords(?Product $p): string
    {
        $share = \App\Services\QuickSeries::shippingShare($p);

        return $share ? '$' . number_format($share / 100, 2) . ' added at checkout (not in the price shown)' : 'not in the price — paid on collection';
    }

    private static function openSeries()
    {
        return \App\Models\PackCampaign::query()->where('status', 'open')->whereNull('deleted_at')->whereNull('owner_affiliate_id')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** Is this conversation inside an affiliate's hand-picked shop? Then it advertises only what they chose. */
    private static function curated(): bool
    {
        return \App\Services\AffiliatePricing::curatedProductIds(\App\Services\AffiliatePricing::viewing(request())) !== null;
    }
}
