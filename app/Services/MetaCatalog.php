<?php

namespace App\Services;

use App\Models\PackCampaign;
use App\Models\Product;
use App\Support\Sizes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The shop's catalogue, as Meta reads it.
 *
 * ONE list of what is on sale — every published piece sold singly and every open series —
 * served as a product feed at /feeds/meta-catalog.xml. A catalogue in Meta Commerce Manager
 * fetches it on a schedule, and that one catalogue is what the WhatsApp Business app's
 * catalogue, Facebook / Instagram shops and catalogue adverts all show. Nothing is typed in
 * twice, so a price changed here is the price there after Meta's next fetch.
 *
 * The same ids are what a WhatsApp PRODUCT CARD names (WhatsApp::cards): an item's id here is
 * its `product_retailer_id` there. Keep them stable — changing how an id is made orphans every
 * item Meta already holds.
 *
 *   a piece  → `p-{product id}`   (one item per piece; its sizes are said in the description)
 *   a series → `s-{campaign id}`  (one item per open series)
 *
 * What is said about a piece is read from the same records and rules as the site: the price is
 * the piece's own, and its shipping is said the way Couriers::promise says it — never "free".
 * An affiliate's own pieces are left out (they are advertised in their shop only), and so is
 * anything without a photo or a price.
 */
class MetaCatalog
{
    public const BRAND = 'BLESSLUXE';
    private const CACHE = 'meta-catalog.xml';
    private const CACHE_SECONDS = 600;

    public static function productId(string $id): string { return 'p-' . $id; }
    public static function seriesId(string $id): string { return 's-' . $id; }

    /** Every item, as plain arrays. */
    public static function items(): array
    {
        return array_merge(self::pieces(), self::series());
    }

    private static function pieces(?array $onlyIds = null): array
    {
        $q = Product::query()->soldSingly()->where('status', 'published')
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('products.id', $onlyIds))
            ->with([
                'variants.prices' => fn ($p) => $p->where('currency_code', 'usd'),
                'images'          => fn ($i) => $i->orderBy('rank'),
                'catalogues.heading',
            ])
            ->orderByDesc('products.created_at');

        $out = [];
        foreach ($q->get() as $p) {
            $price = $p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min();
            $image = self::absolute($p->thumbnail ?: $p->images->first()?->url);
            if (! $price || ! $image) continue;

            $sizes = Sizes::sort($p->variants)->pluck('title')->filter()->unique()->values()->all();
            $inStock = $p->variants->contains(fn ($v) => ! $v->manage_inventory || $v->inventory_quantity > 0);
            $promise = Couriers::promise($p->sourcing, QuickSeries::shippingShare($p));

            $out[] = self::filed($p) + [
                'id'           => self::productId($p->id),
                'kind'         => 'single',
                'title'        => self::line($p->title, 150),
                'description'  => self::words([
                    self::plain($p->description) ?: self::plain($p->subtitle),
                    $sizes && $sizes !== ['One Size'] ? 'Sizes: ' . implode(', ', $sizes) . '.' : null,
                    $promise['label'] . ' · ' . $promise['eta'] . '. ' . $promise['note'],
                ]) ?: $p->title,
                'price_cents'  => (int) $price,
                'availability' => $inStock ? 'in stock' : 'out of stock',
                'path'         => '/shop/' . $p->handle,
                'image'        => $image,
                'more_images'  => $p->images->pluck('url')->map(fn ($u) => self::absolute($u))->filter()->reject(fn ($u) => $u === $image)->unique()->take(8)->values()->all(),
            ];
        }

        return $out;
    }

    private static function series(?array $onlyIds = null): array
    {
        $q = PackCampaign::query()->where('status', 'open')->whereNull('deleted_at')->whereNull('owner_affiliate_id')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('id', $onlyIds))
            ->with([
                'definition:id,title,description',
                'slots' => fn ($s) => $s->whereNull('deleted_at'),
                'slots.variant.prices' => fn ($p) => $p->where('currency_code', 'usd'),
                'slots.variant.product.catalogues.heading',
                'slots.variant.product.images' => fn ($i) => $i->orderBy('rank'),
            ])
            ->orderByDesc('created_at');

        $out = [];
        foreach ($q->get() as $c) {
            $slots = $c->slots;
            $product = $slots->first()?->variant?->product;
            $price = $slots->map(fn ($s) => optional($s->variant?->prices->first())->amount)->filter()->min();
            $image = self::absolute($c->cover_url ?: $product?->thumbnail ?: $product?->images->first()?->url);
            if (! $product || ! $price || ! $image) continue;

            $labels = $slots->pluck('size_label')->filter()->unique()->values();
            $open = $slots->where('status', 'available')->pluck('size_label')->filter()->unique()->values()->all();
            $colours = collect((array) (is_string($c->colours) ? json_decode($c->colours, true) : $c->colours))->pluck('name')->filter()->all();
            $promise = Couriers::promise($product->sourcing, QuickSeries::shippingShare($product));
            $title = $c->title ?: $c->definition?->title ?: $product->title;
            $run = $labels->count() > 1 ? ' · sizes ' . $labels->first() . '–' . $labels->last() : '';

            $out[] = self::filed($product) + [
                'id'           => self::seriesId($c->id),
                'kind'         => 'series',
                'title'        => self::line($title . $run . ' (series)', 150),
                // The rule, as the series page states it. No count of sizes taken: Meta fetches on a schedule and a count would be stale.
                'description'  => self::words([
                    'A series is a group buy: each buyer holds one size and pays nothing until every size is taken and we have confirmed the run with the supplier. It is then paid for and ordered together.',
                    self::plain($c->definition?->description) ?: self::plain($product->description),
                    $colours ? 'Colours: ' . implode(', ', $colours) . '.' : ($c->colour ? 'Colour: ' . $c->colour . '.' : null),
                    $open ? 'Sizes open: ' . implode(', ', $open) . '.' : null,
                    $promise['label'] . ' · ' . $promise['eta'] . '. ' . $promise['note'],
                ]),
                'price_cents'  => (int) $price,
                'availability' => $open ? 'in stock' : 'out of stock',
                'path'         => '/shop/series/' . $c->public_code,
                'image'        => $image,
                'more_images'  => $product->images->pluck('url')->map(fn ($u) => self::absolute($u))->filter()->reject(fn ($u) => $u === $image)->unique()->take(8)->values()->all(),
                'colour'       => $c->colour ?: null,
            ];
        }

        return $out;
    }

    /** Where a piece is filed: department › catalogue, and who it is for (Sale is not a place). */
    private static function filed(Product $p): array
    {
        $catalogue = $p->catalogues->first(fn ($c) => $c->heading && ! $c->heading->is_sale) ?? $p->catalogues->first();
        $department = Str::lower((string) $catalogue?->heading?->name);
        [$gender, $age] = match (true) {
            str_contains($department, 'women') => ['female', 'adult'],
            str_contains($department, 'men')   => ['male', 'adult'],
            str_contains($department, 'child') || str_contains($department, 'kid') => ['unisex', 'kids'],
            default => ['unisex', 'adult'],
        };

        return [
            'type'   => $catalogue ? trim(($catalogue->heading?->name ? $catalogue->heading->name . ' > ' : '') . $catalogue->name) : null,
            'gender' => $gender,
            'age'    => $age,
        ];
    }

    // ─── One item, looked up (a product card, or "they asked about this one") ──

    /**
     * The live record behind a catalogue id: title, price, where to buy it — or null when it
     * is not on sale any more (or was never ours). Never trusts anything but the id.
     */
    public static function find(?string $retailerId): ?array
    {
        if (! is_string($retailerId) || ! preg_match('/^([ps])-([\w-]{1,64})$/', $retailerId, $m)) return null;
        $found = $m[1] === 'p' ? self::pieces([$m[2]]) : self::series([$m[2]]);

        return $found[0] ?? null;
    }

    /** Catalogue ids for a piece's handle or a series' code, as they appear in a link — only what is on sale now. */
    public static function idForPath(string $path): ?string
    {
        if (preg_match('~^/shop/series/([\w-]+)~', $path, $m)) {
            $id = PackCampaign::query()->where('public_code', strtoupper($m[1]))->orWhere('public_code', $m[1])->value('id');

            return $id && self::series([$id]) ? self::seriesId($id) : null;
        }
        if (preg_match('~^/shop/([\w-]+)~', $path, $m)) {
            $id = Product::query()->soldSingly()->where('status', 'published')->where('handle', $m[1])->value('id');

            return $id && self::pieces([$id]) ? self::productId($id) : null;
        }

        return null;
    }

    // ─── The feed ──────────────────────────────────────────────────────────

    /** RSS 2.0 with Google's `g:` fields — the format Commerce Manager's "data feed" reads. Cached a few minutes. */
    public static function xml(): string
    {
        return Cache::remember(self::CACHE, self::CACHE_SECONDS, function () {
            $base = rtrim((string) config('app.url'), '/');
            $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $rows = '';
            foreach (self::items() as $i) {
                $rows .= "<item>\n"
                    . '<g:id>' . $e($i['id']) . "</g:id>\n"
                    . '<g:title>' . $e($i['title']) . "</g:title>\n"
                    . '<g:description>' . $e($i['description']) . "</g:description>\n"
                    . '<g:availability>' . $i['availability'] . "</g:availability>\n"
                    . "<g:condition>new</g:condition>\n"
                    . '<g:price>' . number_format($i['price_cents'] / 100, 2, '.', '') . " USD</g:price>\n"
                    . '<g:link>' . $e($base . $i['path']) . "</g:link>\n"
                    . '<g:image_link>' . $e($i['image']) . "</g:image_link>\n"
                    . implode('', array_map(fn ($u) => '<g:additional_image_link>' . $e($u) . "</g:additional_image_link>\n", $i['more_images']))
                    . '<g:brand>' . self::BRAND . "</g:brand>\n"
                    . "<g:google_product_category>Apparel &amp; Accessories &gt; Clothing</g:google_product_category>\n"
                    . ($i['type'] ? '<g:product_type>' . $e($i['type']) . "</g:product_type>\n" : '')
                    . '<g:gender>' . $i['gender'] . "</g:gender>\n"
                    . '<g:age_group>' . $i['age'] . "</g:age_group>\n"
                    . (! empty($i['colour']) ? '<g:color>' . $e($i['colour']) . "</g:color>\n" : '')
                    . '<g:custom_label_0>' . $i['kind'] . "</g:custom_label_0>\n"
                    . "</item>\n";
            }

            return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>' . "\n"
                . '<title>' . self::BRAND . "</title>\n<link>" . $e($base) . "</link>\n<description>Everything on sale at " . self::BRAND . " right now.</description>\n"
                . $rows . '</channel></rss>' . "\n";
        });
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE);
    }

    // ─── Small helpers ─────────────────────────────────────────────────────

    /** Meta fetches pictures itself: a host-less local address gets the site's. */
    private static function absolute(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') return null;

        return preg_match('~^https?://~i', $url) ? $url : rtrim((string) config('app.url'), '/') . '/' . ltrim($url, '/');
    }

    private static function plain(?string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES, 'UTF-8')));
    }

    private static function line(?string $text, int $max): string
    {
        return Str::limit(self::plain($text), $max, '…');
    }

    private static function words(array $parts): string
    {
        return Str::limit(implode(' ', array_filter(array_map(fn ($p) => trim((string) $p), $parts))), 4900, '…');
    }
}
