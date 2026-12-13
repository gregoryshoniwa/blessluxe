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
 *   POST  /store/packs/{code}/slots/{id}/reserve  — HOLD a size: no money
 *   POST  /store/packs/{code}/slots/{id}/pay      — approved: into the bag, to pay
 *   POST  /store/packs/{code}/slots/{id}/release  — drop the hold
 *   POST  /store/packs/{code}/claim               — open a hold from its emailed link
 *
 * A size is held first and paid for only once the series is complete and the
 * shop has confirmed it with the supplier — the rules are App\Services\SeriesHolds.
 * Paying puts a cart_line_item tagged with the slot_id in the bag, so the
 * checkout can flip the slot to `paid` once the order materialises.
 */
class PackController extends Controller
{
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
        // Other SIZE runs only — a repeat of this same run ("run 2") is listed as a sibling, not as other sizes.
        $rootId = $campaign->run_of ?: $campaign->id;
        $others = PackCampaign::where('pack_definition_id', $campaign->pack_definition_id)->where('id', '!=', $campaign->id)
            ->where('id', '!=', $rootId)->whereNull('run_of')
            ->where('status', 'open')->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($campaign->colour, fn ($q) => $q->where('colour', $campaign->colour), fn ($q) => $q->whereNull('colour'))
            ->get(['id', 'public_code']);
        if ($others->isEmpty()) return [];
        $slots = PackSlot::whereIn('pack_campaign_id', $others->pluck('id'))->whereNull('deleted_at')->get(['pack_campaign_id', 'size_label', 'status'])->groupBy('pack_campaign_id');

        return $others->map(fn ($c) => [
            'code'  => $c->public_code,
            'sizes' => self::sizeRange($slots->get($c->id, collect())),
            'needs' => $slots->get($c->id, collect())->where('status', 'available')->count(),
        ])->sortBy('sizes')->values()->all();
    }

    /** "RM" for Rudo Moyo. The most a public page ever says about a buyer. */
    /**
     * Two initials for a size someone HOLDS or has PAID for: the account's name,
     * or — for someone without one — the initials kept from the name they gave.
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

    /**
     * GET /api/store/series/mine — every size this person holds or has paid for, in series still running:
     * the list on the Wishlist page. Theirs = their account's, or (a guest) this browser's holds and the ones
     * it opened from an emailed link. `?count=1` answers with the number alone, for the header.
     */
    public function mine(Request $request)
    {
        $customerId = Auth::guard('customer')->id();
        $tokens = self::tokens($request);
        if (! $customerId && ! $tokens) return ['count' => 0, 'sizes' => []];

        $slots = PackSlot::whereIn('status', ['reserved', 'paid'])
            ->where(fn ($w) => $w->when($customerId, fn ($q) => $q->orWhere('customer_id', $customerId))->when($tokens, fn ($q) => $q->orWhereIn('holder_token', $tokens)))
            ->whereHas('campaign', fn ($c) => $c->whereIn('status', ['open', 'filled'])->whereNull('deleted_at'))
            ->with(['campaign.definition', 'variant.prices', 'variant.product'])->latest('updated_at')->limit(60)->get();
        if ($request->boolean('count')) return ['count' => $slots->count()];

        $counts = DB::table('pack_slots')->whereIn('pack_campaign_id', $slots->pluck('pack_campaign_id')->unique()->all())->whereNull('deleted_at')
            ->selectRaw("pack_campaign_id, COUNT(*) as total, SUM(status != 'available') as taken")->groupBy('pack_campaign_id')->get()->keyBy('pack_campaign_id');

        $sizes = $slots->map(function (PackSlot $s) use ($counts) {
            $c = $s->campaign;
            $n = $counts[$c->id] ?? null;
            $total = (int) ($n->total ?? 0);
            $taken = (int) ($n->taken ?? 0);
            $phase = \App\Services\SeriesHolds::phase($c, $total - $taken);
            $paid = $s->status === 'paid';
            // One word for where it stands, and one sentence for what happens next.
            [$state, $next] = match (true) {
                $c->status === 'filled' => ['ordered', 'Every size is paid. The series is being ordered.'],
                $paid => ['paid', 'Paid. It is ordered once every size in the series is paid.'],
                $phase === 'paying' => ['pay', 'The series is confirmed. Pay for your size to keep it.'],
                $phase === 'checking' => ['checking', 'Every size is taken. We are confirming the run with the supplier — nothing to pay yet.'],
                default => ['holding', ($total - $taken) . ' of ' . $total . ' sizes still open. Nothing to pay until every size is taken.'],
            };
            $price = optional($s->variant?->prices->first())->amount;
            $colour = (($s->variant?->metadata ?? [])['colour'] ?? null) ?: $c->colour;
            $picture = $colour ? (collect((array) $c->colours)->firstWhere('name', $colour)['cover'] ?? null) : null;

            return [
                'slot_id' => $s->id,
                'code' => $c->public_code,
                'title' => \App\Services\SeriesHolds::title($c),
                'run' => (int) ($c->run_no ?: 1),
                'size' => $s->size_label,
                'colour' => $colour,
                'thumbnail' => $picture ?: ($c->cover_url ?: $s->variant?->product?->thumbnail),
                'price_label' => $price ? '$' . number_format($price / 100, 2) : null,
                'state' => $state,
                'next' => $next,
                'pay_by' => $state === 'pay' ? $s->reserved_until?->toIso8601String() : null,
                'taken' => $taken, 'total' => $total,
                'closes_at' => $c->status === 'open' && ! $c->approved_at ? $c->expires_at?->toIso8601String() : null,
            ];
        })
            // What needs them first: sizes to pay for (soonest deadline), then the rest as they were last touched.
            ->sortBy(fn ($x) => $x['state'] === 'pay' ? '0' . ($x['pay_by'] ?? '') : '1')->values();

        return ['count' => $sizes->count(), 'sizes' => $sizes->all()];
    }

    /**
     * Every holder token this browser answers to: its own, and those of holds it
     * opened from an emailed link (a size held on a laptop, paid for on a phone).
     *
     * @return list<string>
     */
    private static function tokens(?Request $request = null): array
    {
        $request ??= request();
        if (! $request->hasSession()) return [];

        return array_values(array_filter(array_merge([(string) $request->session()->get('series_holder')], (array) $request->session()->get('series_claims', []))));
    }

    /** @param  string|list<string>|null  $tokens */
    private static function holds(PackSlot|\stdClass $slot, ?string $customerId, string|array|null $tokens): bool
    {
        if ($customerId && $slot->customer_id === $customerId) return true;
        if (! $slot->holder_token) return false;
        foreach ((array) $tokens as $t) {
            if ($t && hash_equals((string) $slot->holder_token, (string) $t)) return true;
        }

        return false;
    }

    /** One person, however many sizes: their account, else the browser that took them. */
    private static function buyerKey(PackSlot $slot): string
    {
        return $slot->customer_id ?: ($slot->holder_token ?: ('o:' . ($slot->order_id ?: $slot->id)));
    }

    public static function initials($customer): ?string
    {
        if (! $customer) return null;
        $a = mb_substr(trim((string) $customer->first_name), 0, 1);
        $b = mb_substr(trim((string) $customer->last_name), 0, 1);
        $out = mb_strtoupper($a . $b);

        return $out !== '' ? $out : null;
    }

    /** Sizes whose time to pay ran out are open again. Runs on every read — the page heals the series. */
    private function reapExpired(string $campaignId): void
    {
        \App\Services\SeriesHolds::reap($campaignId);
    }

    /**
     * The open series a shop lists: BLESSLUXE's own, plus — inside an affiliate's shop — their
     * own series, narrowed to the pieces they picked when the shop is curated. The listing and the
     * header's Series link (the affiliate payload's `series_count`) ask the same question.
     */
    public static function openInShop(?\App\Models\Affiliate $viewing, ?array $picked = null)
    {
        return PackCampaign::query()
            ->where('status', 'open')
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            // An affiliate's own series is listed in their shop only.
            ->where(fn ($w) => $w->whereNull('owner_affiliate_id')->when($viewing, fn ($q) => $q->orWhere('owner_affiliate_id', $viewing->id)))
            ->when($picked !== null, fn ($q) => $q->whereHas('slots', fn ($s) => $s->whereNull('deleted_at')->whereHas('variant', fn ($v) => $v->whereIn('product_id', $picked))));
    }

    /**
     * GET /api/store/packs
     *
     * Public catalogue of open campaigns. Closed/filled/cancelled campaigns
     * are hidden — they're stale conversion targets.
     */
    public function index(Request $request)
    {
        // A curated affiliate shop sells only what that affiliate chose: the open series of the
        // pieces they picked in "My shop" (and their own), nothing else. (A direct link to any
        // series still opens: that is someone following a link they were sent.)
        $viewing = \App\Services\AffiliatePricing::viewing($request);
        $picked = \App\Services\AffiliatePricing::curatedProductIds($viewing);

        $open = fn () => self::openInShop($viewing, $picked);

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
                // Held or paid: a size nobody else can take.
                'slots as slots_taken'     => fn ($s) => $s->whereIn('status', ['reserved', 'paid']),
            ]);

        $viaProduct = fn ($cb) => $query->whereHas('slots', fn ($s) => $s->whereNull('deleted_at')->whereHas('variant.product', $cb));
        if ($heading !== '')   $viaProduct(fn ($p) => $p->whereHas('catalogues.heading', fn ($h) => $h->where('handle', $heading)));
        if ($catalogue !== '') $viaProduct(fn ($p) => $p->whereHas('catalogues', fn ($c) => $c->where('handle', $catalogue)));
        if ($where === 'import') $viaProduct(fn ($p) => $p->where('sourcing', \App\Services\Couriers::IMPORT));
        if ($where === 'local')  $viaProduct(fn ($p) => $p->where(fn ($w) => $w->whereNull('sourcing')->orWhere('sourcing', '!=', \App\Services\Couriers::IMPORT)));
        // Price range, in cents: a series whose size price is inside it (every size of a run costs the same).
        $minPrice = max(0, (int) $request->query('min_price', 0));
        $maxPrice = max(0, (int) $request->query('max_price', 0));
        if ($minPrice > 0 || $maxPrice > 0) {
            $query->whereHas('slots', fn ($s) => $s->whereNull('deleted_at')->whereHas('variant.prices', fn ($p) => $p
                ->where('currency_code', 'usd')
                ->when($minPrice > 0, fn ($pp) => $pp->where('amount', '>=', $minPrice))
                ->when($maxPrice > 0, fn ($pp) => $pp->where('amount', '<=', $maxPrice))));
        }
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
                // The fullest one that still has a size to take; a run with every size held only when there is no other.
                $best = $group->sortBy(fn ($c) => [(int) $c->slots_available === 0 ? 1 : 0, -(int) $c->slots_taken, crc32($c->id . $seed)])->first();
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
            'closest' => $shuffle($query->orderByRaw('slots_available asc')),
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
        $people = PackSlot::whereIn('pack_campaign_id', $ids)->whereIn('status', ['reserved', 'paid'])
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
                    'slots_taken'     => $c->slots_taken,
                    // Sizes nobody has taken yet — what stands between this and being confirmed.
                    'needs'           => (int) $c->slots_available,
                    // collecting · checking (with the supplier) · paying
                    'phase'           => \App\Services\SeriesHolds::phase($c, (int) $c->slots_available),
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
            'people'        => (int) PackSlot::whereIn('pack_campaign_id', $ids)->whereIn('status', ['reserved', 'paid'])
                ->selectRaw('COUNT(DISTINCT COALESCE(customer_id, holder_token, id)) as n')->value('n'),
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

        $joins = PackSlot::whereIn('pack_campaign_id', $ids)->whereIn('status', ['reserved', 'paid'])->whereNull('deleted_at')
            ->with(['customer:id,first_name,last_name', 'campaign:id,public_code,title,pack_definition_id', 'campaign.definition:id,title'])
            ->orderByDesc('updated_at')->limit($limit)->get()
            ->map(fn ($s) => [
                'kind'     => 'joined',
                // Held (no money yet) or paid — the ticker says which.
                'paid'     => $s->status === 'paid',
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
        $token = self::tokens();

        // Where each size's line stands across every run of this series (counts only).
        $line = \App\Services\SeriesHolds::line($campaign);

        $slots = PackSlot::query()
            ->where('pack_campaign_id', $campaign->id)
            ->with([
                'variant.product:id,title,handle,thumbnail,description,sourcing,rating_count,rating_sum,likes_count,purchases_count',
                'variant.product.images' => fn ($q) => $q->orderBy('rank'),
                'variant.prices' => fn ($q) => $q->where('currency_code', 'usd'),
                // Only to draw two initials beside a size that is held or paid. Never a name.
                'customer:id,first_name,last_name',
            ])
            ->orderBy('size_label')
            ->get()
            ->map(function (PackSlot $s) use ($customerId, $token, $line) {
                $price = optional($s->variant?->prices->first())->amount;
                return [
                    'id'            => $s->id,
                    'status'        => $s->status,
                    'is_mine'       => self::holds($s, $customerId, $token),
                    'size_label'    => $s->size_label,
                    // In a pick-your-colour series: what whoever holds or bought this size chose.
                    'colour'        => $s->status !== 'available' ? (($s->variant?->metadata ?? [])['colour'] ?? null) : null,
                    // When the holder must have paid by — told to the holder alone.
                    'pay_by'        => $s->status === 'reserved' && self::holds($s, $customerId, $token) ? $s->reserved_until?->toIso8601String() : null,
                    'buyer'         => $s->status !== 'available' ? self::slotInitials($s) : null,
                    // The line for this size across the series' runs: this holder's place, how many tapped in behind, and the number a newcomer would be.
                    'line'          => $s->status !== 'available' ? ($line[(string) $s->size_label] ?? null) : null,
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
        $totals['taken'] = $totals['reserved'] + $totals['paid'];
        $totals['needs'] = $totals['available'];                                  // sizes nobody has taken yet
        $totals['to_pay'] = $totals['reserved'];                                  // once approved: held but not yet paid
        $totals['fill_percent'] = $totals['total'] ? (int) round($totals['taken'] / $totals['total'] * 100) : 0;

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
                // Who is already in: two initials each — holding a size or paid — no names.
                // It's the thing a stranger looks for before joining — "is anyone
                // actually in this?" — and it gives nothing away.
                'people'      => PackSlot::where('pack_campaign_id', $campaign->id)->whereIn('status', ['reserved', 'paid'])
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
                // Hold first, pay last: where this series is on that road.
                'phase'       => \App\Services\SeriesHolds::phase($campaign, $totals['available']),
                'approved_at' => $campaign->approved_at?->toIso8601String(),
                'pay_hours'   => \App\Services\SeriesHolds::PAY_HOURS,
                // WhatsApp updates for the caller's own sizes: true | false, or null when they can't be offered.
                'my_whatsapp' => \App\Services\SeriesHolds::updates(PackSlot::where('pack_campaign_id', $campaign->id)->whereIn('status', ['reserved', 'paid'])->get()->filter(fn ($s) => self::holds($s, $customerId, $token))),
                // …and the same news on Telegram: true once they pressed Start on our bot, false when they could, null when it isn't offered.
                'my_telegram' => \App\Services\TelegramTell::has(PackSlot::where('pack_campaign_id', $campaign->id)->whereIn('status', ['reserved', 'paid'])->get()->filter(fn ($s) => self::holds($s, $customerId, $token))),
                // A series repeats itself: a taken size can be held in the next run, opened on request.
                'run_no'      => (int) ($campaign->run_no ?: 1),
                'sibling_runs' => in_array($campaign->status, ['open', 'filled'], true) ? \App\Services\SeriesHolds::siblings($campaign) : [],
                'next_run'    => in_array($campaign->status, ['open', 'filled'], true),
            ],
            // What the hold form can fill in for someone signed in.
            'me' => ($me = Auth::guard('customer')->user()) ? ['name' => trim($me->first_name . ' ' . $me->last_name), 'phone' => (string) ($me->phone ?? ''), 'email' => (string) $me->email] : null,
            'totals' => $totals,
            'slots'  => $slots,
        ];
    }

    /**
     * HOLD a size — with or without an account, and without paying. It asks for
     * a name, a phone and an email (an account's own are used), because that is
     * the only way to tell a guest "the series is confirmed, pay now".
     * Atomic: a row lock on the slot, so two people can't both take one size.
     */
    public function reserve(Request $request, string $code, string $slotId)
    {
        [$customerId, $token] = self::holder($request);
        $tokens = self::tokens($request);

        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        if (! $campaign) return response()->json(['error' => 'Pack not found.'], 404);
        $this->reapExpired($campaign->id);

        $r = \App\Services\SeriesHolds::hold($request, $campaign, $slotId, [$customerId, $token], Auth::guard('customer')->user(),
            fn ($slot) => self::holds($slot, $customerId, $tokens));
        if (isset($r['error'])) return response()->json(array_diff_key($r, ['status' => 1]), $r['status']);

        return ['slot' => ['id' => $r['slot']->id, 'status' => $r['slot']->status, 'size_label' => $r['slot']->size_label],
            'phase' => $r['phase'], 'pay_hours' => \App\Services\SeriesHolds::PAY_HOURS];
    }

    /**
     * POST …/slots/{slotId}/next — the size is TAKEN here: hold the same size in the
     * series' next run instead. The earliest run with that size free is used; when
     * there is none, the series opens its next run on the spot (SeriesHolds::nextRun).
     * Nothing is opened until the request is one that can really hold (colour and
     * contact are checked first), so an empty run is never left behind.
     */
    public function next(Request $request, string $code, string $slotId)
    {
        [$customerId, $token] = self::holder($request);
        $tokens = self::tokens($request);
        $customer = Auth::guard('customer')->user();

        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        $slot = $campaign ? PackSlot::where('id', $slotId)->where('pack_campaign_id', $campaign->id)->first() : null;
        if (! $slot) return response()->json(['error' => 'That size is not in this series.'], 404);
        $this->reapExpired($campaign->id);
        if ($slot->fresh()->status === 'available' && $campaign->status === 'open') {
            return response()->json(['error' => 'That size is open in this run — take it here.', 'needs' => 'here'], 409);
        }

        $choices = array_column((array) $campaign->colours, 'name');
        if ($choices && ! in_array((string) $request->input('colour', ''), $choices, true)) return response()->json(['error' => 'Choose a colour first.', 'needs' => 'colour'], 422);
        $contact = \App\Services\SeriesHolds::contact($request, $customer);
        if (isset($contact['error'])) return response()->json(['error' => $contact['error'], 'needs' => 'contact'], 422);

        $run = \App\Services\SeriesHolds::nextRun($campaign, $slot);
        if (isset($run['error'])) return response()->json(['error' => $run['error']], $run['status']);

        $r = \App\Services\SeriesHolds::hold($request, $run['campaign'], $run['slot']->id, [$customerId, $token], $customer, fn ($s) => self::holds($s, $customerId, $tokens));
        if (isset($r['error'])) return response()->json(array_diff_key($r, ['status' => 1]), $r['status']);

        return ['code' => $run['campaign']->public_code, 'run_no' => (int) $run['campaign']->run_no, 'phase' => $r['phase'],
            // Their number in the line for this size.
            'place' => \App\Services\SeriesHolds::line($run['campaign'])[(string) $r['slot']->size_label]['place'] ?? null,
            'slot' => ['id' => $r['slot']->id, 'size_label' => $r['slot']->size_label]];
    }

    /**
     * POST …/slots/{slotId}/pay — the series is approved: this holder's size goes
     * into the bag and the page sends them to the checkout.
     */
    public function pay(Request $request, string $code, string $slotId)
    {
        [$customerId] = self::holder($request);
        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        if (! $campaign) return response()->json(['error' => 'Pack not found.'], 404);
        $this->reapExpired($campaign->id);

        $slot = PackSlot::where('id', $slotId)->where('pack_campaign_id', $campaign->id)->first();
        if (! $slot || ($slot->status !== 'available' && ! self::holds($slot, $customerId, self::tokens($request)))) {
            return response()->json(['error' => 'That size isn\'t one you are holding from this device. Open the link we sent you, or sign in.'], 403);
        }
        $r = \App\Services\SeriesHolds::toBag($request, $campaign, $slot);

        return isset($r['error']) ? response()->json(['error' => $r['error']], $r['status']) : ['ok' => true, 'checkout' => '/checkout'];
    }

    /**
     * POST …/claim {hold} — the key from a "pay for your size" link. The browser
     * that opens it answers for that hold from then on (a guest who held on one
     * device and pays on another). A wrong key says nothing.
     */
    /**
     * POST …/{code}/whatsapp {on} — "tell me on WhatsApp", for whoever holds a size here. The number is the
     * one already on their own sizes; the browser never names one.
     */
    public function whatsapp(Request $request, string $code)
    {
        [$customerId] = self::holder($request);
        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        if (! $campaign) return response()->json(['error' => 'Series not found.'], 404);
        $tokens = self::tokens($request);
        $mine = PackSlot::where('pack_campaign_id', $campaign->id)->whereIn('status', ['reserved', 'paid'])->get()->filter(fn ($s) => self::holds($s, $customerId, $tokens));
        if ($mine->isEmpty()) return response()->json(['error' => 'Hold a size first.'], 403);
        $now = \App\Services\SeriesHolds::setUpdates($mine, $request->boolean('on'));
        if ($now === null) return response()->json(['error' => 'WhatsApp updates can\'t be switched on for that number. If you sent STOP before, send START to our WhatsApp number.'], 422);

        return ['my_whatsapp' => $now];
    }

    /**
     * POST …/{code}/telegram {on} — "tell me on Telegram", for whoever holds a size here. On: answers the bot's
     * address to open (pressing Start there is what links their chat). Off: stops it.
     */
    public function telegram(Request $request, string $code)
    {
        [$customerId, $holderToken] = self::holder($request);
        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        if (! $campaign) return response()->json(['error' => 'Series not found.'], 404);
        $tokens = self::tokens($request);
        $mine = PackSlot::where('pack_campaign_id', $campaign->id)->whereIn('status', ['reserved', 'paid'])->get()->filter(fn ($s) => self::holds($s, $customerId, $tokens));
        if ($mine->isEmpty()) return response()->json(['error' => 'Hold a size first.'], 403);
        if (! $request->boolean('on')) {
            \App\Services\TelegramTell::stop($mine);

            return ['my_telegram' => false];
        }
        $first = $mine->first();
        $url = \App\Services\TelegramTell::linkFor($first->customer_id ?: $customerId, $first->holder_token ?: $holderToken, $campaign->id);
        if (! $url) return response()->json(['error' => 'Telegram news isn\'t available at the moment. Please try again later.'], 422);

        return ['url' => $url];
    }

    /** GET …/{code}/card.jpg — the series' photo as a JPEG, for WhatsApp to fetch (it shows no WebP). Public, like the photo itself. */
    public function cardPhoto(string $code)
    {
        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        $bytes = $campaign ? \Illuminate\Support\Facades\Cache::remember('series-card-jpg:' . $campaign->id . ':' . md5((string) $campaign->cover_url . $campaign->updated_at), 3600, fn () => base64_encode((string) \App\Services\TelegramPosts::photoJpeg($campaign))) : '';
        if ($bytes === '') abort(404);

        return response(base64_decode($bytes), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=3600']);
    }

    public function claim(Request $request, string $code)
    {
        $key = (string) $request->input('hold', '');
        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        $slot = ($campaign && strlen($key) >= 20)
            ? PackSlot::where('pack_campaign_id', $campaign->id)->where('pay_token', $key)->where('status', 'reserved')->first() : null;
        if ($slot && $slot->holder_token) {
            $claims = (array) $request->session()->get('series_claims', []);
            if (! in_array($slot->holder_token, $claims, true)) $claims[] = $slot->holder_token;
            $request->session()->put('series_claims', array_slice($claims, -10));
        }

        return ['ok' => (bool) $slot];
    }

    /**
     * POST /api/store/series/{code}/slots/{slotId}/leave — give back a size that
     * is already PAID, while the series is still filling. The whole order for it
     * is returned as store credit or a voucher (App\Services\SeriesRefunds) and
     * the size is open again. Only its own buyer: the account that paid, or the
     * browser that held it as a guest.
     */
    public function leave(Request $request, string $code, string $slotId)
    {
        [$customerId] = self::holder($request);
        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        $slot = $campaign ? PackSlot::where('id', $slotId)->where('pack_campaign_id', $campaign->id)->where('status', 'paid')->first() : null;
        if (! $slot || ! self::holds($slot, $customerId, self::tokens($request))) {
            return response()->json(['error' => 'That size isn\'t one you have paid for from this device. Message us and we\'ll help.'], 403);
        }

        $r = \App\Services\SeriesRefunds::leave($slot);

        return $r['ok'] ? ['left' => true, 'refund' => $r['refund']] : response()->json(['error' => $r['error']], 422);
    }

    /** Let go of a size you are holding. Nothing was paid, so nothing comes back. */
    public function release(Request $request, string $code, string $slotId)
    {
        [$customerId] = self::holder($request);

        $campaign = PackCampaign::where('public_code', strtoupper($code))->whereNull('deleted_at')->first();
        if (! $campaign) return response()->json(['error' => 'Pack not found.'], 404);

        $slot = PackSlot::where('id', $slotId)->where('pack_campaign_id', $campaign->id)->where('status', 'reserved')->first();
        if ($slot && self::holds($slot, $customerId, self::tokens($request))) \App\Services\SeriesHolds::free($slot->id);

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
            \App\Services\TelegramPosts::later($campaignId);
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
