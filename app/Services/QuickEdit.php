<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\AdminPackController;
use App\Models\PackCampaign;
use App\Models\PackDefinition;
use App\Models\PackSlot;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\VariantPrice;
use App\Support\Sizes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Going BACK to something the Quick form made: the same form, filled in, to
 * change it (`update`) or to start a new one from it (the form posts a
 * duplicate through the ordinary create, with `photo_order` naming the
 * pictures to copy).
 *
 * WHAT AN EDIT MAY AND MAY NOT TOUCH — people may already be in the series:
 *
 *  - Free to change: the words, where it's filed, the supplier, the photos,
 *    the cost and markup (the new price is what the NEXT buyer pays; anyone who
 *    has paid paid what they paid), the single-sale twin's price.
 *  - Colours can be ADDED at any time — the reason this exists ("I forgot the
 *    navy one"). A series with none becomes pick-your-colour; one that already
 *    has a colour per series gets a new series for the new colour. A colour can
 *    be taken off a pick-your-colour series only while nobody is holding or has
 *    paid for a size in it.
 *  - NOT here: the sizes of a series, and its deadline. A size someone holds
 *    can't quietly disappear, and a new run is a new series — duplicate it.
 *  - A product (sold singly) can gain sizes; a size is never deleted here
 *    (orders point at it) — set its stock to 0 instead.
 */
class QuickEdit
{
    /** The Quick form's fields, filled from a product it made (or any product). */
    public static function formFor(Product $product): array
    {
        $product->load(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd'), 'images' => fn ($q) => $q->orderBy('rank'), 'catalogues:id']);
        $meta = $product->metadata ?? [];
        $isSeries = $product->isSeriesOnly();
        $cost = (int) ($product->variants->pluck('cost_price')->filter()->min() ?? 0);
        $price = (int) ($product->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min() ?? 0);
        // What was typed, when we kept it; otherwise the same price said as "cost + a fixed amount".
        $typed = $meta['quick'] ?? null;
        $supplier = $product->supplier_id ? DB::table('suppliers')->where('id', $product->supplier_id)->first() : null;
        $photos = $product->images->pluck('url')->all() ?: array_filter([$product->thumbnail]);

        $form = [
            'mode'          => $isSeries ? 'series' : 'product',
            'product_id'    => (string) $product->id,
            'status'        => $product->status,
            'title'         => (string) $product->title,
            'description'   => (string) ($product->description ?? ''),
            'reference'     => (string) ($meta['supplier_reference'] ?? ''),
            'catalogue_ids' => $product->catalogues->pluck('id')->all(),
            'cost'          => $cost ? $cost / 100 : '',
            'single_price'  => $meta['supplier_single_price'] ?? '',
            'margin'        => $typed ? (int) $typed['margin'] : 0,
            'fixed'         => $typed ? (float) $typed['fixed'] : ($cost && $price > $cost ? ($price - $cost) / 100 : ''),
            // Transport: the weight of one piece and the rate it was priced at (the current rate for an older piece).
            'weight'        => $typed['weight'] ?? '',
            'ship_rate'     => $typed['ship_rate'] ?? QuickSeries::settings()['ship_rate'],
            'supplier'      => ['id' => $supplier?->id, 'name' => (string) ($supplier->name ?? ''), 'phone' => (string) ($supplier->phone ?? ''), 'link' => (string) ($supplier->link ?? '')],
            'origin'        => $product->origin_country ?: 'TR',
            'photos'        => array_values($photos),
            'video'         => \App\Http\Controllers\Api\ProductController::videoShape($product),
            'price'         => $price,
        ];

        if (! $isSeries) {
            $sizes = Sizes::sort($product->variants)->values();
            $local = $product->sourcing !== Couriers::IMPORT;

            return $form + [
                'sourcing' => $local ? 'local' : 'import',
                // A piece with colours keeps its "44 / Black" variants as they are; the form shows them as sizes.
                'sizes'    => $sizes->pluck('title')->all(),
                'stock'    => $local ? $sizes->mapWithKeys(fn ($v) => [$v->title => (int) $v->inventory_quantity])->all() : (object) [],
            ];
        }

        // ── A series: its runs, its colours, its single-sale twin ──
        $def = PackDefinition::where('product_id', $product->id)->first();
        $campaigns = $def ? PackCampaign::where('pack_definition_id', $def->id)->whereNull('deleted_at')->orderBy('created_at')->get() : collect();
        $slots = PackSlot::whereIn('pack_campaign_id', $campaigns->pluck('id'))->whereNull('deleted_at')->get()->groupBy('pack_campaign_id');
        $runs = $campaigns->map(fn ($c) => Sizes::sort(collect($slots->get($c->id, collect()))->pluck('size_label')->filter()->unique()->map(fn ($s) => ['title' => (string) $s])->values())->pluck('title')->all())
            ->filter()->unique(fn ($r) => implode('|', $r))->values()->all();
        if (! $runs) {
            // A draft has no series yet: one run of whatever sizes the piece has.
            $runs = [Sizes::sort($product->variants->map(fn ($v) => ['title' => ($v->metadata['size'] ?? $v->title)])->unique('title')->values())->pluck('title')->all()];
        }

        $pick = $campaigns->first(fn ($c) => ! empty($c->colours));
        $colours = $pick
            ? array_map(fn ($c) => ['name' => $c['name'], 'photo' => $c['cover'] ?? null], (array) $pick->colours)
            : $campaigns->filter(fn ($c) => $c->colour)->unique('colour')->map(fn ($c) => ['name' => $c->colour, 'photo' => $c->cover_url])->values()->all();
        // Colours a draft was given live only in its variants.
        if (! $colours) {
            $colours = $product->variants->map(fn ($v) => $v->metadata['colour'] ?? null)->filter()->unique()->map(fn ($n) => ['name' => $n, 'photo' => null])->values()->all();
        }

        $twin = ! empty($meta['single_product_id']) ? Product::with(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd')])->find($meta['single_product_id']) : null;
        $twinPrice = (int) ($twin?->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min() ?? 0);
        $single = (float) ($meta['supplier_single_price'] ?? 0);

        return $form + [
            'size_runs'     => $runs,
            'colours'       => $colours,
            'colour_mode'   => $pick ? 'pick' : ($colours && $campaigns->contains(fn ($c) => $c->colour) ? 'series' : ($typed['colour_mode'] ?? 'pick')),
            'has_colours'   => (bool) $colours,
            'single_too'    => (bool) $twin,
            'has_twin'      => (bool) $twin,
            'single_margin' => 0,
            'single_fixed'  => $twin && $single > 0 && $twinPrice > $single * 100 ? round($twinPrice / 100 - $single, 2) : '',
            'open_days'     => QuickSeries::settings()['open_days'],
            'series'        => $campaigns->map(fn ($c) => ['code' => $c->public_code, 'title' => $c->title, 'status' => $c->status,
                'paid' => collect($slots->get($c->id, collect()))->where('status', 'paid')->count(), 'slots' => collect($slots->get($c->id, collect()))->count()])->values()->all(),
        ];
    }

    /**
     * Save an edit made in the Quick form. See the class note for what it may touch.
     *
     * @param  UploadedFile[]  $files  new photos; `$d['photo_order']` says where they and the kept ones go
     */
    public static function update(Product $product, array $d, array $files): array
    {
        $isSeries = $product->isSeriesOnly();
        $made = [];          // files stored in this call: removed again if the save fails
        $dropped = [];       // files to delete once the save has succeeded

        try {
            $result = DB::transaction(function () use ($product, $d, $files, $isSeries, &$made, &$dropped) {
                // ── Photos: kept, removed, added, re-ordered ──
                $urls = self::arrangePhotos($product, $d['photo_order'] ?? null, $files, $made, $dropped);
                if (! $urls && $product->status === 'published') throw new \InvalidArgumentException('Keep at least one photo — a piece on sale needs a picture.');

                // ── The piece itself ──
                $supplier = QuickSeries::supplier($d);
                $meta = $product->metadata ?? [];
                $meta['supplier_reference'] = ($d['reference'] ?? null) ?: null;
                $meta['supplier_single_price'] = isset($d['single_price']) && $d['single_price'] !== '' && $d['single_price'] !== null ? (float) $d['single_price'] : null;
                $meta['quick'] = ['margin' => (int) $d['margin'], 'fixed' => (float) ($d['fixed'] ?? 0), 'colour_mode' => $d['colour_mode'] ?? ($meta['quick']['colour_mode'] ?? null)] + QuickSeries::shippingMeta($d);
                $product->update([
                    'title' => $d['title'], 'description' => $d['description'] ?? null, 'thumbnail' => $urls[0] ?? null,
                    'supplier_id' => $supplier?->id, 'origin_country' => $d['origin'] ?? $product->origin_country,
                    'metadata' => array_filter($meta, fn ($v) => $v !== null),
                ]);
                $product->catalogues()->sync($d['catalogue_ids'] ?? []);

                // ── What it costs and sells for, from now on ──
                $price = QuickSeries::priceCents((float) $d['cost'], (int) $d['margin'], (float) ($d['fixed'] ?? 0)) + QuickSeries::shippingCents($d);
                self::reprice($product, (int) round((float) $d['cost'] * 100), $price);

                $out = ['product_id' => $product->id, 'handle' => $product->handle, 'price' => $price, 'codes' => [], 'single' => null];
                if (! $isSeries) {
                    self::productSizes($product, $d, (int) round((float) $d['cost'] * 100), $price);

                    return $out + ['link' => url("/shop/{$product->handle}")];
                }

                // ── The series around it ──
                $def = PackDefinition::where('product_id', $product->id)->first();
                $def?->update(['title' => $d['title'], 'description' => $d['description'] ?? null]);
                $campaigns = $def ? PackCampaign::where('pack_definition_id', $def->id)->whereNull('deleted_at')->get() : collect();
                $out['codes'] = self::colours($product, $def, $campaigns, QuickSeries::cleanColours($d['colours'] ?? []), $d['colour_mode'] ?? 'pick', $urls, (int) round((float) $d['cost'] * 100), $price);
                self::retitle($def, $d['title']);

                // ── Its single-sale twin: kept in step, or made now ──
                $twin = ! empty($product->fresh()->metadata['single_product_id']) ? Product::find($product->fresh()->metadata['single_product_id']) : null;
                $single = (float) ($d['single_price'] ?? 0);
                if ($twin) {
                    $twin->update(['title' => $d['title'], 'description' => $d['description'] ?? null, 'supplier_id' => $supplier?->id, 'origin_country' => $d['origin'] ?? $twin->origin_country]);
                    $twin->catalogues()->sync($d['catalogue_ids'] ?? []);
                    if ($single > 0) {
                        $twinPrice = QuickSeries::priceCents($single, (int) ($d['single_margin'] ?? 0), (float) ($d['single_fixed'] ?? 0)) + QuickSeries::shippingCents($d);   // one piece weighs the same bought alone
                        self::reprice($twin, (int) round($single * 100), $twinPrice);
                        self::addColourVariants($twin, array_column(QuickSeries::cleanColours($d['colours'] ?? []), 'name'), (int) round($single * 100), $twinPrice);
                        $out['single'] = ['product_id' => $twin->id, 'handle' => $twin->handle, 'price' => $twinPrice, 'link' => url("/shop/{$twin->handle}")];
                    }
                } elseif (! empty($d['single_too']) && $single > 0) {
                    $sizes = $product->variants()->get()->map(fn ($v) => $v->metadata['size'] ?? $v->title)->unique()->values()->all();
                    $out['single'] = QuickSeries::makeTwin($product, ['_colours' => array_column(QuickSeries::cleanColours($d['colours'] ?? []), 'name')] + $d, $urls, $sizes, $product->status === 'published', $made);
                }

                return $out;
            });
        } catch (\Throwable $e) {
            foreach ($made as $u) Media::delete($u);
            throw $e;
        }
        foreach ($dropped as $u) Media::delete($u);

        return $result;
    }

    /**
     * The product's photos, as the form now has them. Kept ones must already be
     * this product's; new ones are uploaded; anything left out is removed.
     *
     * @return list<string> the urls in their final order
     */
    private static function arrangePhotos(Product $product, ?array $order, array $files, array &$made, array &$dropped): array
    {
        $existing = ProductImage::where('product_id', $product->id)->orderBy('rank')->get()->keyBy('url');
        $order ??= array_merge($existing->keys()->map(fn ($u) => ['url' => $u])->all(), array_map(fn ($n) => ['file' => $n], array_keys($files)));

        $final = [];
        foreach (array_slice($order, 0, 10) as $entry) {
            if (! empty($entry['url']) && $existing->has($entry['url'])) {
                $final[] = $entry['url'];
            } elseif (isset($entry['file']) && ($files[(int) $entry['file']] ?? null) instanceof UploadedFile) {
                $final[] = $made[] = Media::upload($files[(int) $entry['file']], 'products');
            }
        }
        $final = array_values(array_unique($final));

        foreach ($existing as $url => $image) {
            if (! in_array($url, $final, true)) { $image->delete(); $dropped[] = $url; }
        }
        foreach ($final as $i => $url) {
            $existing->has($url)
                ? ProductImage::where('id', $existing[$url]->id)->update(['rank' => $i + 1])
                : ProductImage::create(['id' => 'img_' . Str::random(16), 'product_id' => $product->id, 'url' => $url, 'rank' => $i + 1]);
        }
        // A series or colour whose picture was taken away falls back to the cover.
        if ($dropped) {
            PackCampaign::whereIn('cover_url', $dropped)->update(['cover_url' => null]);
        }

        return $final;
    }

    private static function reprice(Product $product, int $costCents, int $priceCents): void
    {
        $ids = ProductVariant::where('product_id', $product->id)->pluck('id');
        ProductVariant::whereIn('id', $ids)->update(['cost_price' => $costCents]);
        VariantPrice::whereIn('variant_id', $ids)->where('currency_code', 'usd')->update(['amount' => $priceCents]);
    }

    /** Every size the piece has, in each of these colours — adding only what is missing. */
    private static function addColourVariants(Product $product, array $colours, int $costCents, int $priceCents): void
    {
        if (! $colours) return;
        $variants = ProductVariant::where('product_id', $product->id)->get();
        $have = $variants->pluck('title')->flip();
        $sizes = $variants->map(fn ($v) => $v->metadata['size'] ?? (str_contains($v->title, ' / ') ? null : $v->title))->filter()->unique()->values();

        foreach ($sizes as $size) {
            foreach ($colours as $colour) {
                $title = QuickSeries::variantKey($size, $colour);
                if (isset($have[$title])) continue;
                $v = ProductVariant::create([
                    'id' => 'var_' . Str::random(16), 'product_id' => $product->id, 'title' => $title,
                    'sku' => $product->handle . '-' . (Str::slug($title) ?: Str::random(4)) . '-' . strtolower(Str::random(3)),
                    'manage_inventory' => false, 'inventory_quantity' => 0, 'cost_price' => $costCents, 'metadata' => ['size' => $size, 'colour' => $colour],
                ]);
                VariantPrice::create(['id' => 'vpr_' . Str::random(12), 'variant_id' => $v->id, 'currency_code' => 'usd', 'amount' => $priceCents]);
            }
        }
    }

    /**
     * Bring a series' colours to what the form now says. Returns the codes of
     * any series made for a new colour.
     *
     * @param  list<array{name: string, photo: ?int}>  $wanted  `photo` is a position in `$urls`
     */
    private static function colours(Product $product, ?PackDefinition $def, $campaigns, array $wanted, string $mode, array $urls, int $costCents, int $priceCents): array
    {
        $cover = fn (array $c) => $c['photo'] !== null ? ($urls[$c['photo']] ?? null) : null;
        $names = array_column($wanted, 'name');
        $perColour = $campaigns->filter(fn ($c) => $c->colour);

        // A draft: nothing is live, so the colours are just the variants it will launch with.
        if ($campaigns->isEmpty()) {
            self::addColourVariants($product, $names, $costCents, $priceCents);

            return [];
        }

        // ── Each colour its own series: a new colour is a new series, per size run ──
        if ($perColour->isNotEmpty()) {
            $new = array_values(array_filter($wanted, fn ($c) => ! $perColour->contains(fn ($x) => mb_strtolower($x->colour) === mb_strtolower($c['name']))));
            self::addColourVariants($product, array_column($new, 'name'), $costCents, $priceCents);
            // The picture of a colour that already has series may have been changed.
            foreach ($wanted as $c) {
                PackCampaign::whereIn('id', $perColour->filter(fn ($x) => mb_strtolower($x->colour) === mb_strtolower($c['name']))->pluck('id'))->update(['cover_url' => $cover($c)]);
            }
            if (! $new) return [];

            // The runs are those of any one existing colour.
            $first = $perColour->first();
            $runs = PackSlot::whereIn('pack_campaign_id', $perColour->where('colour', $first->colour)->pluck('id'))->whereNull('deleted_at')->get()->groupBy('pack_campaign_id')
                ->map(fn ($s) => $s->pluck('size_label')->filter()->unique()->values()->all())->values();
            $variants = ProductVariant::where('product_id', $product->id)->pluck('id', 'title');
            $days = QuickSeries::settings()['open_days'];
            $codes = [];
            foreach ($new as $c) {
                foreach ($runs as $run) {
                    $camp = PackCampaign::create([
                        'id' => 'pcam_' . Str::random(16), 'pack_definition_id' => $def->id, 'host_kind' => 'admin', 'public_code' => $code = AdminPackController::makePublicCode(),
                        'status' => 'open', 'title' => $product->title, 'expires_at' => $days > 0 ? now()->addDays($days) : null, 'colour' => $c['name'], 'cover_url' => $cover($c),
                    ]);
                    foreach ($run as $size) {
                        PackSlot::create(['id' => 'pslot_' . Str::random(16), 'pack_campaign_id' => $camp->id, 'variant_id' => $variants[QuickSeries::variantKey($size, $c['name'])], 'size_label' => $size, 'status' => 'available']);
                    }
                    $codes[] = $code;
                }
            }

            return $codes;
        }

        // ── One series, the buyer picks: the list grows (or, if nobody is on it, shrinks) ──
        $current = array_column((array) ($campaigns->first(fn ($c) => ! empty($c->colours))?->colours ?? []), 'name');
        foreach (array_diff($current, $names) as $gone) {
            $inUse = DB::table('pack_slots as s')->join('product_variants as v', 'v.id', '=', 's.variant_id')
                ->whereIn('s.pack_campaign_id', $campaigns->pluck('id'))->whereIn('s.status', ['reserved', 'paid'])->whereNull('s.deleted_at')
                ->where('v.title', 'like', '% / ' . $gone)->exists();
            if ($inUse) throw new \InvalidArgumentException("Someone is holding or has paid for a size in {$gone}, so it can't be taken off the series.");
        }
        self::addColourVariants($product, $names, $costCents, $priceCents);
        $list = $wanted ? array_map(fn ($c) => ['name' => $c['name'], 'cover' => $cover($c)], $wanted) : null;
        foreach ($campaigns as $c) {
            $c->update(['colours' => $list]);
            // A size nobody has taken sits on the first colour until a buyer chooses.
            if ($list) {
                $variants ??= ProductVariant::where('product_id', $product->id)->pluck('id', 'title');
                foreach (PackSlot::where('pack_campaign_id', $c->id)->where('status', 'available')->whereNull('deleted_at')->get() as $slot) {
                    $id = $variants[QuickSeries::variantKey((string) $slot->size_label, $list[0]['name'])] ?? null;
                    if ($id) $slot->update(['variant_id' => $id]);
                }
            }
        }

        return [];
    }

    /** "Title · Navy · sizes 38–44": rebuilt, so a renamed piece renames its series. */
    private static function retitle(?PackDefinition $def, string $title): void
    {
        if (! $def) return;
        $campaigns = PackCampaign::where('pack_definition_id', $def->id)->whereNull('deleted_at')->get();
        $slots = PackSlot::whereIn('pack_campaign_id', $campaigns->pluck('id'))->whereNull('deleted_at')->get()->groupBy('pack_campaign_id');
        foreach ($campaigns as $c) {
            $sizes = Sizes::sort(collect($slots->get($c->id, collect()))->pluck('size_label')->filter()->unique()->map(fn ($s) => ['title' => (string) $s])->values())->pluck('title');
            $runs = $campaigns->where('colour', $c->colour)->count();
            $c->update(['title' => $title . ($c->colour ? " · {$c->colour}" : '') . ($runs > 1 && $sizes->count() > 1 ? " · sizes {$sizes->first()}–{$sizes->last()}" : '')]);
        }
    }

    /** A piece sold singly: new sizes are added, and the shelf count of each is set. Nothing is deleted. */
    private static function productSizes(Product $product, array $d, int $costCents, int $priceCents): void
    {
        $local = $product->sourcing !== Couriers::IMPORT;
        $have = ProductVariant::where('product_id', $product->id)->get()->keyBy('title');
        foreach (QuickSeries::cleanRuns([$d['sizes'] ?? []], 1)[0] ?? [] as $size) {
            if ($have->has($size)) continue;
            $v = ProductVariant::create([
                'id' => 'var_' . Str::random(16), 'product_id' => $product->id, 'title' => $size,
                'sku' => $product->handle . '-' . (Str::slug($size) ?: Str::random(4)) . '-' . strtolower(Str::random(3)),
                'manage_inventory' => $local, 'inventory_quantity' => 0, 'cost_price' => $costCents,
            ]);
            VariantPrice::create(['id' => 'vpr_' . Str::random(12), 'variant_id' => $v->id, 'currency_code' => 'usd', 'amount' => $priceCents]);
            $have[$size] = $v;
        }
        if ($local) {
            foreach ((array) ($d['stock'] ?? []) as $size => $count) {
                if ($have->has($size)) ProductVariant::where('id', $have[$size]->id)->update(['inventory_quantity' => max(0, (int) $count)]);
            }
        }
    }
}
