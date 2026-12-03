<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Heading;

class HeadingController extends Controller
{
    /**
     * GET /api/store/headings
     *
     * Storefront navigation source. Returns active headings ordered by rank,
     * each with its catalogues attached. The shape matches what the Vue
     * <Header> component expects: a flat array the menu maps over.
     */
    public function index(\Illuminate\Http\Request $request)
    {
        // Browsing an affiliate's hand-picked shop: a category with none of
        // their pieces in it is a tile (and a menu entry) that leads to an empty
        // page. null = not curated = show everything.
        $curated = \App\Services\AffiliatePricing::curatedProductIds(
            \App\Services\AffiliatePricing::viewing($request)
        );
        $hasTheirs = fn ($q) => $q->whereHas('products', fn ($p) => $p->whereIn('products.id', $curated));

        $headings = Heading::query()
            ->where('is_active', true)
            ->when($curated !== null, fn ($q) => $q->whereHas('catalogues', $hasTheirs))
            ->with([
                'catalogues' => fn ($q) => $q
                    ->when($curated !== null, $hasTheirs)
                    ->where('is_active', true)
                    ->orderBy('rank')
                    ->select('id', 'heading_id', 'name', 'handle', 'rank'),
            ])
            ->orderBy('rank')
            ->get(['id', 'name', 'handle', 'rank', 'is_sale', 'image_url']);

        // ── Only what leads somewhere ──────────────────────────────────────
        // A sub-category with nothing on sale in it is a menu entry that opens an
        // empty page ("Men › Shirts" while every piece is a suit). Like the Series
        // filters, the menu is built from what is really there: published pieces
        // sold singly (a series-only piece lives on /shop/series, not here), and
        // only this shop's own line inside a curated one. Two grouped queries for
        // the whole menu, never one per entry.
        $sellable = \App\Models\Product::query()->soldSingly()->where('status', 'published')
            ->when($curated !== null, fn ($q) => $q->whereIn('products.id', $curated))->select('products.id');
        $perCatalogue = \Illuminate\Support\Facades\DB::table('product_catalogue_map as m')->whereIn('m.product_id', $sellable)
            ->groupBy('m.catalogue_id')->selectRaw('m.catalogue_id, count(*) as n')->pluck('n', 'catalogue_id');
        $perHeading = \Illuminate\Support\Facades\DB::table('product_catalogue_map as m')->join('catalogues as c', 'c.id', '=', 'm.catalogue_id')
            ->whereIn('m.product_id', $sellable)->groupBy('c.heading_id')->selectRaw('c.heading_id, count(distinct m.product_id) as n')->pluck('n', 'heading_id');

        // ── A department's picture ─────────────────────────────────────────
        // A department staff gave no picture would be a blank tile on the home
        // page, so it wears its newest published piece's photo instead (a piece
        // sold only as a series counts: it is still what the department looks
        // like). One small query per department WITHOUT a picture, never per piece.
        $cover = fn ($h) => \Illuminate\Support\Facades\DB::table('products as p')
            ->join('product_catalogue_map as m', 'm.product_id', '=', 'p.id')
            ->join('catalogues as c', 'c.id', '=', 'm.catalogue_id')
            ->where('c.heading_id', $h->id)->where('p.status', 'published')
            ->whereNotNull('p.thumbnail')->where('p.thumbnail', '!=', '')
            ->when($curated !== null, fn ($q) => $q->whereIn('p.id', $curated))
            ->orderByDesc('p.created_at')->orderByDesc('p.id')->value('p.thumbnail');

        return [
            'headings' => $headings->map(fn ($h) => [
                'id'      => $h->id,
                'name'    => $h->name,
                'handle'  => $h->handle,
                'rank'    => $h->rank,
                'is_sale' => (bool) $h->is_sale,
                'image_url' => $h->image_url ?: $cover($h),
                // Pieces on sale under this department. The department itself always stays
                // in the menu — it is the shop's own structure — but says when it is empty.
                'count'   => (int) ($perHeading[$h->id] ?? 0),
                'catalogues' => $h->catalogues->filter(fn ($c) => ($perCatalogue[$c->id] ?? 0) > 0)->map(fn ($c) => [
                    'id'     => $c->id,
                    'name'   => $c->name,
                    'handle' => $c->handle,
                    'rank'   => $c->rank,
                    'count'  => (int) $perCatalogue[$c->id],
                ])->values(),
            ]),
        ];
    }
}
