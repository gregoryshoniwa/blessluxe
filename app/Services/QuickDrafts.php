<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\AdminPackController;
use App\Models\PackCampaign;
use App\Models\PackDefinition;
use App\Models\PackSlot;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantPrice;
use App\Support\Sizes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Draft series waiting for a person: saved by the Quick form's "Save as draft", by a supplier's post
 * forwarded to the Telegram bot, or by the War Room's approved channel draft. The owner asked for
 * one place to check and approve them (Dec 2026): Quick process → Series → Drafts.
 *
 * A draft is a product (`status = draft`, `metadata.created_by = quick_series`) with its series
 * definition and NO series yet. Publishing opens one series per size run exactly as the Quick form's
 * Publish does; until then nothing about it is on the shop. Each shop sees its own: `$owner` null is
 * the shop's, an affiliate id is that affiliate's (My pieces → Drafts).
 */
class QuickDrafts
{
    /** The draft series, newest first, each with what it still needs before it can go on sale. */
    public static function list(int $page = 1, int $per = 25, ?string $owner = null): array
    {
        $q = self::query($owner);
        $total = (clone $q)->count();
        $rows = $q->with(['variants.prices' => fn ($p) => $p->where('currency_code', 'usd'), 'catalogues:id,name', 'images' => fn ($i) => $i->orderBy('rank')])
            ->orderByDesc('created_at')->forPage($page, $per)->get();
        $suppliers = \App\Models\Supplier::whereIn('id', $rows->pluck('supplier_id')->filter())->pluck('name', 'id');

        return [
            'total' => $total, 'page' => $page, 'last_page' => max(1, (int) ceil($total / $per)),
            'drafts' => $rows->map(function (Product $p) use ($suppliers) {
                $meta = (array) $p->metadata;
                $price = (int) ($p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min() ?? 0);
                $cost = (int) ($p->variants->pluck('cost_price')->filter()->min() ?? 0);

                return [
                    'id' => $p->id, 'title' => $p->title, 'description' => Str::limit(strip_tags((string) $p->description), 220),
                    'thumbnail' => $p->thumbnail, 'photos' => $p->images->pluck('url')->take(6)->values(),
                    'supplier' => $suppliers[$p->supplier_id] ?? null, 'origin' => $p->origin_country,
                    'cost' => $cost, 'price' => $price, 'shipping' => QuickSeries::shippingShare($p),
                    'runs' => self::runs($p), 'colours' => self::colours($p),
                    'catalogues' => $p->catalogues->pluck('name')->values(),
                    'reference' => $meta['supplier_reference'] ?? null,
                    'source' => self::source($meta),
                    'missing' => self::missing($p),
                    'created_at' => $p->created_at?->toIso8601String(),
                ];
            })->values(),
        ];
    }

    public static function count(?string $owner = null): int
    {
        return self::query($owner)->count();
    }

    private static function query(?string $owner = null)
    {
        return Product::withoutGlobalScopes()->where('status', 'draft')
            ->when($owner, fn ($q) => $q->where('owner_affiliate_id', $owner), fn ($q) => $q->whereNull('owner_affiliate_id'))
            ->where('metadata->created_by', 'quick_series')
            ->whereExists(fn ($d) => $d->from('pack_definitions')->whereColumn('pack_definitions.product_id', 'products.id')->whereNull('pack_definitions.deleted_at'))
            ->whereNotExists(fn ($c) => $c->from('pack_campaigns')->join('pack_definitions', 'pack_definitions.id', '=', 'pack_campaigns.pack_definition_id')
                ->whereColumn('pack_definitions.product_id', 'products.id')->whereNull('pack_campaigns.deleted_at'));
    }

    public static function find(string $id, ?string $owner = null): ?Product
    {
        return self::query($owner)->find($id);
    }

    /** Where it came from, in words. */
    private static function source(array $meta): ?string
    {
        if (! empty($meta['telegram_forward'])) return 'Forwarded on Telegram' . (! empty($meta['telegram_forward']['from']) ? ' from ' . $meta['telegram_forward']['from'] : '');
        if (! empty($meta['telegram_post'])) return 'Telegram channel @' . Str::before((string) $meta['telegram_post'], ':');

        return null;
    }

    /** The size runs it will open with: as saved with the draft, else one run of its sizes. */
    public static function runs(Product $p): array
    {
        $saved = QuickSeries::cleanRuns((array) ($p->metadata['quick']['runs'] ?? []), 1);
        if ($saved) return $saved;
        $sizes = Sizes::sort($p->variants->map(fn ($v) => ['title' => (string) ($v->metadata['size'] ?? Str::before($v->title, ' / '))])->unique('title')->values())->pluck('title')->all();

        return $sizes ? [$sizes] : [];
    }

    private static function colours(Product $p): array
    {
        return $p->variants->map(fn ($v) => $v->metadata['colour'] ?? null)->filter()->unique()->values()->all();
    }

    /** What stops it going on sale, in words; empty = it can be published. */
    public static function missing(Product $p): array
    {
        $runs = self::runs($p);
        $price = $p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min();

        return array_values(array_filter([
            $p->images()->count() ? null : 'a photo',
            $price ? null : 'a price',
            $runs && collect($runs)->every(fn ($r) => count($r) >= 2) ? null : 'at least two sizes in each run',
            trim((string) $p->title) !== '' ? null : 'a name',
        ]));
    }

    /**
     * A draft's sizes as edited in the Quick form: a variant for every size (× colour) in the runs,
     * and none for a size no run has. Only while it is a draft — nobody can hold a size yet.
     */
    public static function setRuns(Product $p, array $runs): void
    {
        $runs = QuickSeries::cleanRuns($runs, 1);
        if (! $runs || $p->status !== 'draft') return;
        $p->load('variants.prices');
        $sizes = collect($runs)->flatten()->unique()->values()->all();
        $colours = self::colours($p) ?: [null];
        $model = $p->variants->first();
        $price = (int) (optional($model?->prices->first())->amount ?? 0);
        $cost = (int) ($model->cost_price ?? 0);
        $have = $p->variants->keyBy('title');
        foreach ($sizes as $size) {
            foreach ($colours as $colour) {
                $key = QuickSeries::variantKey($size, $colour);
                if ($have->has($key)) continue;
                $v = ProductVariant::create([
                    'id' => 'var_' . Str::random(16), 'product_id' => $p->id, 'title' => $key,
                    'sku' => $p->handle . '-' . (Str::slug($key) ?: Str::random(4)) . '-' . strtolower(Str::random(3)),
                    'manage_inventory' => false, 'inventory_quantity' => 0, 'cost_price' => $cost,
                    'metadata' => $colour ? ['size' => $size, 'colour' => $colour] : null,
                ]);
                if ($price) VariantPrice::create(['id' => 'vpr_' . Str::random(12), 'variant_id' => $v->id, 'currency_code' => 'usd', 'amount' => $price]);
            }
        }
        foreach ($p->variants as $v) {
            $size = (string) ($v->metadata['size'] ?? Str::before($v->title, ' / '));
            if (! in_array($size, $sizes, true)) { DB::table('cart_line_items')->where('variant_id', $v->id)->delete(); $v->delete(); }
        }
        $meta = (array) $p->fresh()->metadata;
        $meta['quick'] = array_merge((array) ($meta['quick'] ?? []), ['runs' => $runs]);
        $p->update(['metadata' => $meta]);
    }

    /**
     * Put a draft on sale: one series per size run (per colour too, where each colour is its own
     * series), the product, its definition and its single-sale twin published. The Quick form's
     * Publish, for a piece that was saved first.
     *
     * @return array{codes: list<string>, price: int}
     */
    public static function publish(Product $p, ?int $openDays = null): array
    {
        $p->load('variants.prices');
        if ($missing = self::missing($p)) throw new \InvalidArgumentException('Still needed before it can go on sale: ' . implode(', ', $missing) . '.');
        $def = PackDefinition::where('product_id', $p->id)->first();
        if (! $def) throw new \InvalidArgumentException('This draft has no series to open.');
        $runs = self::runs($p);
        $days = $openDays ?? (int) QuickSeries::settings()['open_days'];
        $colours = self::colours($p);
        $pick = $colours && (($p->metadata['quick']['colour_mode'] ?? 'pick') !== 'series');
        $variants = $p->variants->mapWithKeys(fn ($v) => [$v->title => $v->id]);

        return DB::transaction(function () use ($p, $def, $runs, $days, $colours, $pick, $variants) {
            $codes = [];
            foreach ($colours && ! $pick ? $colours : [null] as $colour) {
                foreach ($runs as $run) {
                    $code = AdminPackController::makePublicCode();
                    $camp = PackCampaign::create([
                        'id' => 'pcam_' . Str::random(16), 'pack_definition_id' => $def->id, 'host_kind' => 'admin', 'owner_affiliate_id' => $p->owner_affiliate_id, 'public_code' => $code, 'status' => 'open',
                        'title' => $p->title . ($colour ? " · {$colour}" : '') . (count($runs) > 1 ? " · sizes {$run[0]}–" . end($run) : ''),
                        'expires_at' => $days > 0 ? now()->addDays($days) : null,
                        'colour' => $colour, 'colours' => $pick ? array_map(fn ($c) => ['name' => $c, 'cover' => null], $colours) : null,
                    ]);
                    $held = $colour ?? ($pick ? $colours[0] : null);
                    foreach ($run as $size) {
                        $variant = $variants[QuickSeries::variantKey($size, $held)] ?? null;
                        if (! $variant) throw new \InvalidArgumentException("Size {$size} has no price yet — open the draft and save it once.");
                        PackSlot::create(['id' => 'pslot_' . Str::random(16), 'pack_campaign_id' => $camp->id, 'variant_id' => $variant, 'size_label' => $size, 'status' => 'available']);
                    }
                    $codes[] = $code;
                }
            }
            $p->update(['status' => 'published']);
            $def->update(['status' => 'published']);
            if ($twinId = $p->metadata['single_product_id'] ?? null) Product::withoutGlobalScopes()->where('id', $twinId)->where('status', 'draft')->update(['status' => 'published']);

            return ['codes' => $codes, 'price' => (int) ($p->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min() ?? 0)];
        });
    }

    /** Throw a draft away: its rows and its own photo files (and a draft twin's). Nothing on sale is touched. */
    public static function delete(Product $p): void
    {
        $products = collect([$p]);
        if ($twinId = $p->metadata['single_product_id'] ?? null) {
            $twin = Product::withoutGlobalScopes()->where('id', $twinId)->where('status', 'draft')->first();
            if ($twin) $products->push($twin);
        }
        $files = DB::table('product_images')->whereIn('product_id', $products->pluck('id'))->pluck('url')->all();
        DB::transaction(function () use ($products, $p) {
            PackDefinition::where('product_id', $p->id)->forceDelete();
            foreach ($products as $x) {
                DB::table('cart_line_items')->whereIn('variant_id', ProductVariant::where('product_id', $x->id)->select('id'))->delete();
                $x->delete();
            }
        });
        foreach ($files as $url) Media::delete($url);
    }
}
