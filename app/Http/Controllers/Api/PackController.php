<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CartLineItem;
use App\Models\PackCampaign;
use App\Models\PackSlot;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Public pack endpoints — the customer-facing group-buy flow.
 *
 *   GET   /store/packs/{code}                — view a campaign + its slots
 *   POST  /store/packs/{code}/slots/{id}/reserve  — 10-minute hold
 *   POST  /store/packs/{code}/slots/{id}/release  — drop the hold
 *
 * Reservation creates a cart_line_item for the matching variant tagged
 * with the slot_id in metadata so the checkout flow can flip the slot to
 * `paid` once the order materialises.
 */
class PackController extends Controller
{
    public const RESERVATION_MINUTES = 10;

    /**
     * Rating, hearts and sales of the piece a series is for — the same numbers
     * its product card shows, never a separate tally.
     *
     * @return array{rating:?array,likes:int,purchases:int}|null
     */
    public static function reputation($product): ?array
    {
        if (! $product) return null;
        $count = (int) ($product->rating_count ?? 0);
        $avg = $count > 0 ? round(((int) $product->rating_sum) / $count, 1) : null;

        return [
            'rating'    => $avg === null ? null : ['average' => $avg, 'average_label' => number_format($avg, 1), 'count' => $count],
            'likes'     => (int) ($product->likes_count ?? 0),
            'purchases' => (int) ($product->purchases_count ?? 0),
            'sourcing'  => \App\Services\Couriers::promise($product->sourcing ?? null, \App\Services\QuickSeries::shippingShare($product)),
        ];
    }

    /** "38–44" for a run's sizes, in size order. Null when there is only one or none. */
    private static function sizeRange($slots): ?string
    {
        $sizes = \App\Support\Sizes::sort(collect($slots)->pluck('size_label')->filter()->unique()->map(fn ($s) => ['title' => (string) $s])->values())->pluck('title');

        return $sizes->count() > 1 ? $sizes->first() . '–' . $sizes->last() : $sizes->first();
    }

    /** @return list<array{code: string, sizes: ?string, needs: int}> */
    private static function otherRuns(PackCampaign $campaign): array
    {
        $others = PackCampaign::where('pack_definition_id', $campaign->pack_definition_id)->where('id', '!=', $campaign->id)
            ->where('status', 'open')->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($campaign->colour, fn ($q) => $q->where('colour', $campaign->colour), fn ($q) => $q->whereNull('colour'))
            ->get(['id', 'public_code']);
        if ($others->isEmpty()) return [];
        $slots = PackSlot::whereIn('pack_campaign_id', $others->pluck('id'))->whereNull('deleted_at')->get(['pack_campaign_id', 'size_label', 'status'])->groupBy('pack_campaign_id');

        return $others->map(fn ($c) => [
            'code'  => $c->public_code,
            'sizes' => self::sizeRange($slots->get($c->id, collect())),
            'needs' => $slots->get($c->id, collect())->where('status', '!=', 'paid')->count(),
        ])->sortBy('sizes')->values()->all();
    }

    /** "RM" for Rudo Moyo. The most a public page ever says about a buyer. */
    /**
     * Two initials for a PAID size: the account's name, or — for someone who
     * bought without one — the initials kept from the name they checked out with.
     */
    public static function slotInitials(PackSlot $slot): ?string
    {
        return self::initials($slot->customer) ?: ($slot->buyer_initials ?: null);
    }

    /** "Rudo Moyo" → "RM". */
    public static function initialsOf(?string $name): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (! $parts) return null;
        $s = mb_strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));

        return $s !== '' ? $s : null;
    }

    /**
     * Who is acting on a size: the signed-in customer, and/or this browser's
     * own holder token — a guest has only the second.
     *
     * @return array{0: ?string, 1: string}  [customer id, holder token]
     */
    private static function holder(Request $request): array
    {
        $token = $request->session()->get('series_holder');
        if (! $token) {
            $token = Str::random(40);
            $request->session()->put('series_holder', $token);
        }

        return [optional(Auth::guard('customer')->user())->id, $token];
    }

    private static function holds(PackSlot|\stdClass $slot, ?string $customerId, ?string $token): bool
    {
        return ($customerId && $slot->customer_id === $customerId)
            || ($token && $slot->holder_token && hash_equals((string) $slot->holder_token, $token));
    }

    /** One person, however many sizes: their account, else the order they paid on. */
    private static function buyerKey(PackSlot $slot): string
    {
        return $slot->customer_id ?: ('o:' . ($slot->order_id ?: $slot->id));
    }

    public static function initials($customer): ?string
    {
        if (! $customer) return null;
        $a = mb_substr(trim((string) $customer->first_name), 0, 1);
        $b = mb_substr(trim((string) $customer->last_name), 0, 1);
        $out = mb_strtoupper($a . $b);

        return $out !== '' ? $out : null;
    }

    /**
     * Sweeps expired reservations back to `available`. Runs on every read so
     * we don't need a cron — the storefront page itself heals the campaign.
     */
    private function reapExpired(string $campaignId): void
    {
        PackSlot::where('pack_campaign_id', $campaignId)
            ->where('status', 'reserved')
            ->whereNotNull('reserved_until')
            ->where('reserved_until', '<', now())
            ->update([
                'status'        => 'available',
                'customer_id'   => null,
                'holder_token'  => null,
                'reserved_until' => null,
                'updated_at'    => now(),
            ]);
    }

    /**
     * GET /api/store/packs
     *
     * Public catalogue of open campaigns. Closed/filled/cancelled campaigns
     * are hidden — they're stale conversion targets.
     */
    public function index(Request $request)
    {
        // A curated affiliate shop sells only what that affiliate chose, and a
        // pack is never something they chose — so their shop lists none. (A
        // direct link to a pack still opens: that is someone following a link
        // they were sent, not this shop advertising it.)
        // …unless they picked the series' piece in "My shop": then its open series are part of their line.
        $viewing = \App\Services\AffiliatePricing::viewing($request);
        $picked = \App\Services\AffiliatePricing::curatedProductIds($viewing);

        $open = fn () => PackCampaign::query()
            ->where('status', 'open')
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            // An affiliate's own series is listed in their shop only.
            ->where(fn ($w) => $w->whereNull('owner_affiliate_id')->when($viewing, fn ($q) => $q->orWhere('owner_affiliate_id', $viewing->id)))
            ->when($picked !== null, fn ($q) => $q->whereHas('slots', fn ($s) => $s->whereNull('deleted_at')->whereHas('variant', fn ($v) => $v->whereIn('product_id', $picked))));

        if ($picked !== null && ! $open()->exists()) {
            return ['packs' => [], 'categories' => [], 'pagination' => null, 'hidden_by_storefront' => true];
        }

        // The filter tree is built from EVERYTHING open, not from this page of
        // results — a tab must never vanish because its series are on page two.
        $placedAll = self::categoriesOf($open()->pluck('id')->all());

        // ── Filters, all on the server, so paging and filtering can't disagree ──
        $q         = trim((string) $request->query('q', ''));
        $heading   = (string) $request->query('heading', '');
        $catalogue = (string) $request->query('catalogue', '');
        $where     = (string) $request->query('where', '');            // local | import
        $sort      = (string) $request->query('sort', 'closest');
        $limit     = max(1, min(48, (int) $request->query('limit', 12)));

        $query = $open()
            ->with(['definition:id,title,handle,description,pack_kind'])
            ->withCount([
                'slots',
                'slots as slots_available' => fn ($s) => $s->where('status', 'available'),
                'slots as slots_paid'      => fn ($s) => $s->where('status', 'paid'),
            ]);

        $viaProduct = fn ($cb) => $query->whereHas('slots', fn ($s) => $s->whereNull('deleted_at')->whereHas('variant.product', $cb));
        if ($heading !== '')   $viaProduct(fn ($p) => $p->whereHas('catalogues.heading', fn ($h) => $h->where('handle', $heading)));
        if ($catalogue !== '') $viaProduct(fn ($p) => $p->whereHas('catalogues', fn ($c) => $c->where('handle', $catalogue)));
        if ($where === 'import') $viaProduct(fn ($p) => $p->where('sourcing', \App\Services\Couriers::IMPORT));
        if ($where === 'local')  $viaProduct(fn ($p) => $p->where(fn ($w) => $w->whereNull('sourcing')->orWhere('sourcing', '!=', \App\Services\Couriers::IMPORT)));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->where(fn ($w) => $w
                ->where('title', 'like', $like)
                ->orWhere('public_code', 'like', $like)
                ->orWhereHas('definition', fn ($d) => $d->where('title', 'like', $like)->orWhere('description', 'like', $like))
                // "dress" finds a series in Dresses whatever its title says.
                ->orWhereHas('slots.variant.product.catalogues', fn ($c) => $c->where('name', 'like', $like)->orWhereHas('heading', fn ($h) => $h->where('name', 'like', $like))));
        }

        // ── One card per piece while browsing ──────────────────────────────
        // A piece in two size runs is two series with the same picture; side by
        // side they read as a mistake. Browsing shows ONE of them (the nearest
        // to shipping) and says how many runs there are — the series page links
        // to the others. A SEARCH shows every series: someone looking for
        // "44–50" must be able to find exactly that one. A piece's colours, when
        // each is its own series, are different pictures and stay separate.
        $seed = (int) $request->query('seed', now()->dayOfYear);
        $runsOf = [];
        if ($q === '') {
            $groups = (clone $query)->get(['id', 'pack_definition_id', 'colour'])->groupBy(fn ($c) => $c->pack_definition_id . '|' . $c->colour);
            $keep = [];
            foreach ($groups as $group) {
                $best = $group->sortBy(fn ($c) => [-(int) $c->slots_paid, crc32($c->id . $seed)])->first();
                $keep[] = $best->id;
                $runsOf[$best->id] = $group->count();
            }
            $query->whereIn('id', $keep);
        }

        // Equal series are shuffled rather than left in the order they were made,
        // so the same ones aren't always first. The shuffle is fixed by `seed` (the
        // page sends one per visit) so paging through it never repeats or skips.
        // A slice of the random id is a shuffle every database agrees on.
        $shuffle = fn ($query) => $query->orderByRaw('SUBSTR(id, ' . (6 + $seed % 10) . ', 5)');
        match ($sort) {
            // Nearly there first: the series two sizes short is the one worth joining.
            'closest' => $shuffle($query->orderByRaw('(slots_count - slots_paid) asc')),
            // A deadline first, soonest at the top; the undated after them.
            'ending'  => $shuffle($query->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')->orderBy('expires_at')),
            default   => $query->latest(),
        };

        // ── A mix of departments (the home page's "Filling now") ───────────
        // Sorted alone, ten places can all go to one department while another's
        // series are never seen. With `mix=1` the departments take turns — each
        // in the order above, so it is still the nearest to shipping of each —
        // and a department with nothing open simply has no turn.
        $mixed = null;
        if ($request->boolean('mix')) {
            $lanes = [];
            foreach ((clone $query)->setEagerLoads([])->get()->pluck('id') as $id) {
                $lanes[$placedAll[$id][0]['heading'] ?? ''][] = $id;
            }
            $mixed = [];
            while ($lanes && count($mixed) < $limit) {
                foreach (array_keys($lanes) as $lane) {
                    $mixed[] = array_shift($lanes[$lane]);
                    if (! $lanes[$lane]) unset($lanes[$lane]);
                    if (count($mixed) >= $limit) break;
                }
            }
            $query->whereIn('id', $mixed);
        }

        $paginator = $query->paginate($limit);
        $campaigns = $paginator->getCollection();
        if ($mixed !== null) $campaigns = $campaigns->sortBy(fn ($c) => array_search($c->id, $mixed))->values();
        $ids = $campaigns->pluck('id')->all();

        // The piece behind each card, and who is already in — one query each
        // for the whole page, never one per card.
        $heroes = PackSlot::whereIn('pack_campaign_id', $ids)->whereNull('deleted_at')
            ->with(['variant.product:id,thumbnail,sourcing,rating_count,rating_sum,likes_count,purchases_count', 'variant.product.media', 'variant.prices' => fn ($q) => $q->where('currency_code', 'usd')])
            ->orderBy('size_label')->get()->groupBy('pack_campaign_id');
        $people = PackSlot::whereIn('pack_campaign_id', $ids)->where('status', 'paid')
            ->with('customer:id,first_name,last_name')->get()->groupBy('pack_campaign_id')
            ->map(fn ($rows) => $rows->unique(fn ($r) => self::buyerKey($r))->map(fn ($r) => self::slotInitials($r))->filter()->values()->all());

        return [
            'categories' => self::facets($placedAll),
            // What the whole board is doing right now — the hook above the fold.
            'stats'      => self::stats($open),
            'activity'   => self::activity($open),
            'pagination' => [
                'page'      => $paginator->currentPage(),
                'per_page'  => $paginator->perPage(),
                'total'     => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more'  => $paginator->hasMorePages(),
            ],
            'packs' => $campaigns->map(function (PackCampaign $c) use ($placedAll, $heroes, $people, $runsOf) {
                $slots = $heroes->get($c->id, collect());
                // The tile's picture: the first size still open, else any.
                $hero = $slots->firstWhere('status', 'available') ?? $slots->first();
                $product = $hero?->variant?->product;
                $placed = $placedAll[$c->id] ?? [];
                // What one size costs: the card, the featured tile and the WhatsApp
                // share text all read it from here. The lowest, if sizes ever differ.
                $price = $slots->map(fn ($s) => optional($s->variant?->prices->first())->amount)->filter()->min();

                return [
                    'public_code'    => $c->public_code,
                    'reputation'     => ($rep = self::reputation($product)) ? $rep + ['price' => $price ? (int) $price : null, 'price_label' => $price ? '$' . number_format($price / 100, 2) : null] : null,
                    'video'          => $product ? \App\Http\Controllers\Api\ProductController::videoShape($product) : null,
                    'people'         => $people->get($c->id, []),
                    'title'          => $c->title ?? $c->definition?->title,
                    'description'    => $c->definition?->description,
                    // A series in one colour shows THAT colour's picture, not the piece's cover.
                    'thumbnail'      => $c->cover_url ?: $product?->thumbnail,
                    'colour'         => $c->colour,
                    'colours'        => array_column((array) $c->colours, 'name'),
                    // Which sizes this one is for, and how many size runs the piece has in all.
                    'sizes'          => self::sizeRange($slots),
                    'runs'           => $runsOf[$c->id] ?? 1,
                    'host_kind'      => $c->host_kind,
                    'expires_at'     => $c->expires_at?->toIso8601String(),
                    'slots_total'     => $c->slots_count,
                    'slots_available' => $c->slots_available,
                    'slots_paid'      => $c->slots_paid,
                    'needs'           => max(0, $c->slots_count - $c->slots_paid),
                    'headings'        => array_values(array_unique(array_column($placed, 'heading'))),
                    'catalogues'      => array_values(array_unique(array_column($placed, 'catalogue'))),
                ];
            })->values(),
        ];
    }

    /** The three numbers a stranger glances at: how much is on, how many are in, what closes today. */
    private static function stats(\Closure $open): array
    {
        $ids = $open()->pluck('id');

        return [
            'open'          => $ids->count(),
            'people'        => (int) PackSlot::whereIn('pack_campaign_id', $ids)->where('status', 'paid')->whereNotNull('customer_id')->distinct()->count('customer_id'),
            'closing_today' => (int) $open()->whereNotNull('expires_at')->where('expires_at', '<=', now()->endOfDay())->count(),
        ];
    }

    /**
     * The last things that happened across every open series — someone taking
     * a size, a series filling — as a ticker. Initials only; a size being taken
     * is news, the buyer's name is not.
     */
    private static function activity(\Closure $open, int $limit = 14): array
    {
        $ids = $open()->pluck('id');

        $joins = PackSlot::whereIn('pack_campaign_id', $ids)->where('status', 'paid')->whereNull('deleted_at')
            ->with(['customer:id,first_name,last_name', 'campaign:id,public_code,title,pack_definition_id', 'campaign.definition:id,title'])
            ->orderByDesc('updated_at')->limit($limit)->get()
            ->map(fn ($s) => [
                'kind'     => 'joined',
                'initials' => self::slotInitials($s),
                'size'     => $s->size_label,
                'series'   => $s->campaign?->title ?: $s->campaign?->definition?->title,
                'code'     => $s->campaign?->public_code,
                'at'       => $s->updated_at?->toIso8601String(),
            ]);

        // Series that just filled are the best news on the board; they left the
        // "open" list, so look at them directly.
        $filled = PackCampaign::where('status', 'filled')->whereNull('deleted_at')->where('updated_at', '>=', now()->subDays(7))
            ->with('definition:id,title')->orderByDesc('updated_at')->limit(3)->get()
            ->map(fn ($c) => ['kind' => 'filled', 'series' => $c->title ?: $c->definition?->title, 'code' => $c->public_code, 'at' => $c->updated_at?->toIso8601String()]);

        return $joins->concat($filled)->sortByDesc('at')->take($limit)->values()->all();
    }

    /**
     * Which headings and catalogues each series falls under, read from the
     * catalogues of the products in its slots. One query for the whole page.
     * The Sale heading is not a place in the shop, so it never counts.
     *
     * @return array<string,array<int,array{heading:string,heading_name:string,catalogue:string,catalogue_name:string}>>
     */
    private static function categoriesOf(array $campaignIds): array
    {
        if (! $campaignIds) return [];

        $rows = DB::table('pack_slots as s')
            ->join('product_variants as v', 'v.id', '=', 's.variant_id')
            ->join('product_catalogue_map as m', 'm.product_id', '=', 'v.product_id')
            ->join('catalogues as c', 'c.id', '=', 'm.catalogue_id')
            ->join('headings as h', 'h.id', '=', 'c.heading_id')
            ->whereIn('s.pack_campaign_id', $campaignIds)
            ->whereNull('s.deleted_at')
            ->where('c.is_active', true)
            ->where('h.is_active', true)
            ->where('h.is_sale', false)
            ->distinct()
            ->get([
                's.pack_campaign_id', 'h.handle as heading', 'h.name as heading_name', 'h.rank as heading_rank',
                'c.handle as catalogue', 'c.name as catalogue_name', 'c.rank as catalogue_rank',
            ]);

        $out = [];
        foreach ($rows as $r) $out[$r->pack_campaign_id][] = (array) $r;

        return $out;
    }

    /**
     * The filter tree: headings in the shop's own order, each with the
     * catalogues that have a series in them and how many.
     */
    private static function facets(array $placed): array
    {
        $headings = [];
        foreach ($placed as $campaignId => $rows) {
            $seenH = []; $seenC = [];
            foreach ($rows as $r) {
                $h = $r['heading'];
                $headings[$h] ??= ['handle' => $h, 'name' => $r['heading_name'], 'rank' => (int) $r['heading_rank'], 'count' => 0, 'catalogues' => []];
                if (! isset($seenH[$h])) { $headings[$h]['count']++; $seenH[$h] = true; }

                $c = $r['catalogue'];
                $headings[$h]['catalogues'][$c] ??= ['handle' => $c, 'name' => $r['catalogue_name'], 'rank' => (int) $r['catalogue_rank'], 'count' => 0];
                if (! isset($seenC[$c])) { $headings[$h]['catalogues'][$c]['count']++; $seenC[$c] = true; }
            }
        }

        $byRank = fn ($a, $b) => [$a['rank'], $a['name']] <=> [$b['rank'], $b['name']];
        foreach ($headings as &$h) {
            $cats = array_values($h['catalogues']);
            usort($cats, $byRank);
            $h['catalogues'] = array_map(fn ($c) => array_diff_key($c, ['rank' => 1]), $cats);
        }
        unset($h);
        $list = array_values($headings);
        usort($list, $byRank);

        return array_map(fn ($h) => array_diff_key($h, ['rank' => 1]), $list);
    }

    public function show(string $code)
    {
        $campaign = PackCampaign::query()
            ->where('public_code', strtoupper($code))
            ->whereNull('deleted_at')
            ->with(['definition'])
            ->first();
        if (! $campaign) {
            return response()->json(['error' => 'Pack not found.'], 404);
        }

        $this->reapExpired($campaign->id);
        // A deadline that has passed is dealt with by whoever looks first: the series
        // closes and every buyer is paid back, without waiting for the hourly sweep.
        \App\Services\SeriesRefunds::heal($campaign);

        $customerId = optional(Auth::guard('customer')->user())->id;
        // Read only — a visitor who has never held a size gets no token here.
        $token = request()->hasSession() ? request()->session()->get('series_holder') : null;

        $slots = PackSlot::query()
            ->where('pack_campaign_id', $campaign->id)
            ->with([
                'variant.product:id,title,handle,thumbnail,description,sourcing,rating_count,rating_sum,likes_count,purchases_count',
                'variant.product.images' => fn ($q) => $q->orderBy('rank'),
                'variant.prices' => fn ($q) => $q->where('currency_code', 'usd'),
                // Only to draw two initials beside a PAID size. Never a name, never
                // for a hold — a hold is a promise, a payment is a fact.
                'customer:id,first_name,last_name',
            ])
            ->orderBy('size_label')
            ->get()
            ->map(function (PackSlot $s) use ($customerId, $token) {
                $price = optional($s->variant?->prices->first())->amount;
                return [
                    'id'            => $s->id,
                    'status'        => $s->status,
                    'is_mine'       => self::holds($s, $customerId, $token),
                    'size_label'    => $s->size_label,
                    // In a pick-your-colour series: what whoever holds or bought this size chose.
                    'colour'        => $s->status !== 'available' ? (($s->variant?->metadata ?? [])['colour'] ?? null) : null,
                    'reserved_until'=> $s->reserved_until?->toIso8601String(),
                    'buyer'         => $s->status === 'paid' ? self::slotInitials($s) : null,
                    'product' => [
                        'id'        => $s->variant?->product?->id,
                        'title'     => $s->variant?->product?->title,
                        'handle'    => $s->variant?->product?->handle,
                        'thumbnail' => $s->variant?->product?->thumbnail,
                    ],
                    'variant' => [
                        'id'    => $s->variant?->id,
                        'title' => $s->variant?->title,
                        'price' => $price,
                        'price_label' => $price !== null ? '$' . number_format($price / 100, 2) : null,
                    ],
                ];
            });

        $totals = [
            'total'      => $slots->count(),
            'available'  => $slots->where('status', 'available')->count(),
            'reserved'   => $slots->where('status', 'reserved')->count(),
            'paid'       => $slots->where('status', 'paid')->count(),
        ];
        $totals['needs'] = max(0, $totals['total'] - $totals['paid']);           // what stands between this and shipping
        $totals['fill_percent'] = $totals['total'] ? (int) round($totals['paid'] / $totals['total'] * 100) : 0;

        // The piece the series is for, in full: the gallery, the words, the price.
        // Every slot is normally the same product; the first says it for all.
        $hero = PackSlot::where('pack_campaign_id', $campaign->id)->with(['variant.product.images' => fn ($q) => $q->orderBy('rank'), 'variant.product.media', 'variant.prices' => fn ($q) => $q->where('currency_code', 'usd')])->first();
        $product = $hero?->variant?->product;
        $heroPrice = optional($hero?->variant?->prices->first())->amount;

        return [
            'campaign' => [
                'id'          => $campaign->id,
                'public_code' => $campaign->public_code,
                'product'     => $product ? [
                    'id'          => $product->id,
                    'title'       => $product->title,
                    'handle'      => $product->handle,
                    'description' => $product->description,
                    // This series' own colour first, then the rest of the gallery.
                    'images'      => array_values(array_unique(array_filter(array_merge(
                        [$campaign->cover_url, $product->thumbnail],
                        $product->images->pluck('url')->all(),
                    )))),
                    'price_label' => $heroPrice !== null ? '$' . number_format($heroPrice / 100, 2) : null,
                    // The same clip the product page shows, in the gallery here.
                    'video'       => \App\Http\Controllers\Api\ProductController::videoShape($product),
                ] : null,
                // The same piece sold one at a time, when the supplier offers it: for
                // the shopper who would sooner pay more than wait for the series to fill.
                'single'      => $product ? \App\Services\QuickSeries::otherWay($product) : null,
                // How much of the price is the run's transport, shared equally between its buyers. null = not in the price: paid on collection.
                'shipping'    => ($share = \App\Services\QuickSeries::shippingShare($product)) ? ['share' => $share, 'share_label' => '$' . number_format($share / 100, 2)] : null,
                // One colour for the whole run, or a list the buyer picks from as they take a size.
                'colour'      => $campaign->colour,
                'colours'     => array_values((array) $campaign->colours),
                // The same piece's other size runs that are still open — the listing shows
                // one card per piece, so this is how the rest are reached.
                'other_runs'  => self::otherRuns($campaign),
                // Who is already in: two initials each, paid sizes only, no names.
                // It's the thing a stranger looks for before joining — "is anyone
                // actually in this?" — and it gives nothing away.
                'people'      => PackSlot::where('pack_campaign_id', $campaign->id)->where('status', 'paid')
                    ->with('customer:id,first_name,last_name')->get()->unique(fn ($s) => self::buyerKey($s))
                    ->map(fn ($s) => self::slotInitials($s))->filter()->values()->all(),
                // Inherited from the piece, so the series page says what the
                // product page says rather than starting a second scoreboard.
                'reputation'  => self::reputation($slots->isNotEmpty() ? PackSlot::where('pack_campaign_id', $campaign->id)->with('variant.product')->first()?->variant?->product : null),
                'title'       => $campaign->title,
                'status'      => $campaign->status,
                'host_kind'   => $campaign->host_kind,
                'expires_at'  => $campaign->expires_at?->toIso8601String(),
                'definition'  => $campaign->definition ? [
                    'title'       => $campaign->definition->title,
                    'description' => $campaign->definition->description,
                    'pack_kind'   => $campaign->definition->pack_kind,
                ] : null,
                'reservation_minutes' => self::RESERVATION_MINUTES,
            ],
            'totals' => $totals,
            'slots'  => $slots,
        ];
    }

    /**
     * Claim a slot for the next 10 minutes — with or without an account. A
     * guest holds it by a token kept in their session; a signed-in customer by
     * both, so signing in mid-way doesn't lose the size.
     * Atomic: takes a row lock on the slot so two simultaneous reserves
     * for the same slot don't both succeed. Adds the variant to the cart
     * with `metadata.pack_slot_id` so checkout knows to flip it to paid.
     */
    public function reserve(Request $request, string $code, string $slotId)
    {
        [$customerId, $token] = self::holder($request);
        $seller = \App\Services\AffiliatePricing::viewing($request);

        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        if (! $campaign) return response()->json(['error' => 'Pack not found.'], 404);
        if ($campaign->status !== 'open') {
            return response()->json(['error' => 'Pack is no longer accepting reservations.'], 422);
        }

        $this->reapExpired($campaign->id);

        // abort(response()->json(...)) inside the transaction throws
        // HttpResponseException — DB::transaction rolls back, Laravel's
        // exception handler renders the JSON response. No try/catch needed.
        $result = DB::transaction(function () use ($slotId, $campaign, $customerId, $token, $request, $seller) {
            $slot = PackSlot::query()
                ->where('id', $slotId)
                ->where('pack_campaign_id', $campaign->id)
                ->lockForUpdate()
                ->first();
            if (! $slot) {
                abort(response()->json(['error' => 'Slot not found.'], 404));
            }
            $isMine = $slot->status === 'reserved' && self::holds($slot, $customerId, $token);
            if ($slot->status !== 'available' && ! $isMine) {
                abort(response()->json(['error' => 'Sorry — someone else just claimed that slot.'], 409));
            }

            // A series whose sizes come in any colour: the buyer says which, and the size
            // becomes that colour's variant — so the colour is on the order, not in a note.
            $variantId = $slot->variant_id;
            $choices = array_column((array) $campaign->colours, 'name');
            if ($choices) {
                $colour = (string) $request->input('colour', '');
                if (! in_array($colour, $choices, true)) {
                    abort(response()->json(['error' => 'Choose a colour first.', 'needs' => 'colour'], 422));
                }
                $productId = ProductVariant::where('id', $slot->variant_id)->value('product_id');
                $variantId = ProductVariant::where('product_id', $productId)->where('title', \App\Services\QuickSeries::variantKey((string) $slot->size_label, $colour))->value('id') ?: $variantId;
            }

            $slot->update([
                'status'         => 'reserved',
                'variant_id'     => $variantId,
                'customer_id'    => $customerId,
                'holder_token'   => $token,
                'reserved_until' => now()->addMinutes(self::RESERVATION_MINUTES),
            ]);

            // Add (or upsert) a cart line for this slot so checkout sees it.
            $cartId = $request->session()->get('cart_id');
            if (! $cartId) {
                $cartId = 'cart_' . Str::random(20);
                DB::table('carts')->insert(['id' => $cartId, 'created_at' => now(), 'updated_at' => now()]);
                $request->session()->put('cart_id', $cartId);
            }

            $variant = ProductVariant::with(['prices' => fn ($q) => $q->where('currency_code', 'usd')])
                ->find($slot->variant_id);
            $unitPrice = (int) (optional($variant?->prices->first())->amount ?? 0);

            // One cart line per slot — keyed by slot_id, not just variant_id.
            $existing = DB::table('cart_line_items')
                ->where('cart_id', $cartId)
                ->where('metadata->pack_slot_id', $slot->id)
                ->first();
            // Held already and the colour changed: the bag line follows.
            if ($existing && $existing->variant_id !== $slot->variant_id) {
                DB::table('cart_line_items')->where('id', $existing->id)->update(['variant_id' => $slot->variant_id, 'unit_price' => $unitPrice, 'updated_at' => now()]);
            }
            if (! $existing) {
                CartLineItem::create([
                    'id'         => 'cli_' . Str::random(20),
                    'cart_id'    => $cartId,
                    'variant_id' => $slot->variant_id,
                    'quantity'   => 1,
                    'unit_price' => $unitPrice,
                    'metadata'   => [
                        'pack_slot_id'     => $slot->id,
                        'pack_campaign_id' => $campaign->id,
                        'pack_public_code' => $campaign->public_code,
                    // Taken inside an affiliate's shop: the size is theirs to earn on (a share of its
                    // profit, like a single piece). A series has no markup — its price is the group's.
                    ] + ($seller ? ['affiliate_code' => $seller->code, 'base_price' => $unitPrice] : []),
                ]);
            }
            return ['slot' => $slot->fresh()];
        });

        return ['slot' => $result['slot'], 'reservation_minutes' => self::RESERVATION_MINUTES];
    }

    /** Release a slot the customer is currently holding. */
    /**
     * POST /api/store/series/{code}/slots/{slotId}/leave — give back a size that
     * is already PAID, while the series is still filling. The whole order for it
     * is returned as store credit or a voucher (App\Services\SeriesRefunds) and
     * the size is open again. Only its own buyer: the account that paid, or the
     * browser that held it as a guest.
     */
    public function leave(Request $request, string $code, string $slotId)
    {
        [$customerId, $token] = self::holder($request);
        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        $slot = $campaign ? PackSlot::where('id', $slotId)->where('pack_campaign_id', $campaign->id)->where('status', 'paid')->first() : null;
        if (! $slot || ! self::holds($slot, $customerId, $token)) {
            return response()->json(['error' => 'That size isn\'t one you have paid for from this device. Message us and we\'ll help.'], 403);
        }

        $r = \App\Services\SeriesRefunds::leave($slot);

        return $r['ok'] ? ['left' => true, 'refund' => $r['refund']] : response()->json(['error' => $r['error']], 422);
    }

    public function release(Request $request, string $code, string $slotId)
    {
        [$customerId, $token] = self::holder($request);

        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        if (! $campaign) return response()->json(['error' => 'Pack not found.'], 404);

        DB::transaction(function () use ($slotId, $campaign, $customerId, $token, $request) {
            $slot = PackSlot::query()
                ->where('id', $slotId)
                ->where('pack_campaign_id', $campaign->id)
                ->where('status', 'reserved')
                ->lockForUpdate()
                ->first();
            if (! $slot || ! self::holds($slot, $customerId, $token)) return;
            $slot->update([
                'status'         => 'available',
                'customer_id'    => null,
                'holder_token'   => null,
                'reserved_until' => null,
            ]);
            // Drop the matching cart line.
            $cartId = $request->session()->get('cart_id');
            if ($cartId) {
                DB::table('cart_line_items')
                    ->where('cart_id', $cartId)
                    ->where('metadata->pack_slot_id', $slot->id)
                    ->delete();
            }
        });

        return ['ok' => true];
    }

    /**
     * GET /api/store/couriers
     *
     * Public: the options and prices a buyer chooses between for imported stock.
     * Priced per piece; a basket with no imports gets an empty list, which is the
     * signal to show no shipping section at all.
     */
    public function couriers(Request $request)
    {
        $items = max(1, (int) $request->query('items', 1));

        return ['couriers' => \App\Services\Couriers::optionsFor($items)];
    }

    /**
     * Mark slot(s) paid + link them to an order line item.
     *
     * @param  array<string,string>  $slotLineIds  slot id => order line item id
     */
    public static function markPaidForOrder(string $orderId, array $items, array $slotLineIds = []): void
    {
        // A buyer without an account has no name to read initials from later, so
        // they are taken now from the name on the order. Initials only — never
        // the name itself — and they're what the board shows beside a paid size.
        $order = DB::table('orders')->where('id', $orderId)->first(['customer_id', 'metadata']);
        $contact = json_decode((string) ($order->metadata ?? ''), true)['contact'] ?? [];
        $initials = $order && ! $order->customer_id ? self::initialsOf($contact['name'] ?? null) : null;

        // $items is the cart_snapshot items array — each may carry
        // metadata.pack_slot_id which we already passed through Paynow's
        // session. Flip each one to 'paid' and stamp the order link.
        foreach ($items as $it) {
            $slotId = $it['metadata']['pack_slot_id'] ?? null;
            if (! $slotId) continue;
            DB::table('pack_slots')
                ->where('id', $slotId)
                ->whereIn('status', ['reserved', 'available'])
                ->update([
                    'status'         => 'paid',
                    'buyer_initials' => $initials,
                    // Held as a guest, paid signed in: the size becomes that account's.
                    'customer_id'    => $order?->customer_id ? DB::raw('COALESCE(customer_id, ' . DB::getPdo()->quote($order->customer_id) . ')') : DB::raw('customer_id'),
                    'order_id'       => $orderId,
                    'line_item_id'   => $slotLineIds[$slotId] ?? null,
                    'reserved_until' => null,
                    'updated_at'    => now(),
                ]);
        }
        // Promote the campaign to "filled" once every slot is paid.
        $touchedCampaigns = DB::table('pack_slots')
            ->whereIn('id', array_filter(array_map(fn ($it) => $it['metadata']['pack_slot_id'] ?? null, $items)))
            ->pluck('pack_campaign_id')
            ->unique();
        foreach ($touchedCampaigns as $campaignId) {
            // whereNull('deleted_at') matters: pack_slots is soft-deleting, and a
            // single removed slot would otherwise keep the campaign from ever filling.
            $unpaid = DB::table('pack_slots')
                ->where('pack_campaign_id', $campaignId)
                ->whereNull('deleted_at')
                ->where('status', '!=', 'paid')
                ->count();
            if ($unpaid === 0) {
                $flipped = DB::table('pack_campaigns')
                    ->where('id', $campaignId)
                    ->where('status', '!=', 'filled')            // once, however many pay in the same second
                    ->update(['status' => 'filled', 'updated_at' => now()]);
                if ($flipped) { self::tellEveryoneItFilled($campaignId); \App\Services\AffiliateOwn::seriesFilled($campaignId); }
            }
        }

        // A slot going paid — and a campaign filling — both change what the buyer's
        // order is waiting on, so refresh the derived summary.
        \App\Services\Shipping::syncOrderFulfillment($orderId);
    }

    /**
     * Every buyer in a series gets one line the moment the last size is paid.
     * In a WhatsApp group this is the message that never comes; here it is
     * the one thing everyone was waiting to hear.
     */
    private static function tellEveryoneItFilled(string $campaignId): void
    {
        $campaign = PackCampaign::with('definition')->find($campaignId);
        if (! $campaign) return;
        $title = $campaign->title ?: ($campaign->definition?->title ?? 'Your series');

        $buyers = DB::table('pack_slots')->where('pack_campaign_id', $campaignId)
            ->where('status', 'paid')->whereNotNull('customer_id')->whereNull('deleted_at')
            ->distinct()->pluck('customer_id');

        foreach ($buyers as $customerId) {
            try {
                \App\Services\Notifications::forCustomer(
                    $customerId,
                    'series_filled',
                    "{$title} is full",
                    'Every size is claimed and paid. The series is being ordered now — your order page shows where it stands.',
                    '/shop/series/' . $campaign->public_code,
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[series] could not notify a buyer it filled', ['campaign' => $campaignId, 'customer' => $customerId, 'error' => $e->getMessage()]);
            }
        }

        // And on WhatsApp, account or not, for every buyer who asked for updates
        // there — it is where a group buy is already being talked about.
        $paidOrders = DB::table('pack_slots as ps')->join('orders as o', 'o.id', '=', 'ps.order_id')
            ->where('ps.pack_campaign_id', $campaignId)->where('ps.status', 'paid')->whereNull('ps.deleted_at')
            ->distinct()->get(['o.id', 'o.order_number', 'o.metadata']);
        foreach ($paidOrders as $o) {
            \App\Services\WhatsApp::seriesFilled($title, (string) $campaign->public_code, $o);
        }

        // Buyers without an account have no bell to ring — they get the same
        // news by email, at the address their receipt went to. One per order.
        $guestOrders = DB::table('pack_slots as ps')->join('orders as o', 'o.id', '=', 'ps.order_id')
            ->where('ps.pack_campaign_id', $campaignId)->where('ps.status', 'paid')
            ->whereNull('ps.customer_id')->whereNull('ps.deleted_at')
            ->distinct()->get(['o.id', 'o.email', 'o.order_number']);
        foreach ($guestOrders as $o) {
            if (! $o->email) continue;
            try {
                \Illuminate\Support\Facades\Mail::to($o->email)->send(new \App\Mail\SeriesFilledMail($title, $campaign->public_code, (string) $o->order_number));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[series] could not email a guest it filled', ['campaign' => $campaignId, 'order' => $o->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
