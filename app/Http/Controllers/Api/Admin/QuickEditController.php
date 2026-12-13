<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Scopes\ExclusivityScope;
use App\Services\QuickDrafts;
use App\Services\QuickEdit;
use App\Services\QuickSeries;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Going back to something the Quick form made: its fields filled in again
 * (`form`, used by both Edit and Duplicate) and an edit saved (`update`).
 * What an edit may touch is QuickEdit's to say.
 */
class QuickEditController extends Controller
{
    /** GET /api/admin/quick/form/{productId} */
    public function form(string $productId)
    {
        return ['form' => QuickEdit::formFor(Product::withoutGlobalScope(ExclusivityScope::class)->findOrFail($productId))];
    }

    /** POST /api/admin/quick/edit/{productId}  (multipart: the form's fields + any new images[]) */
    public function update(Request $request, string $productId)
    {
        $product = Product::withoutGlobalScope(ExclusivityScope::class)->findOrFail($productId);
        foreach (['supplier', 'catalogue_ids', 'colours', 'photo_order', 'sizes', 'stock', 'size_runs'] as $k) {
            if (is_string($request->input($k))) $request->merge([$k => json_decode($request->input($k), true)]);
        }

        $d = $request->validate([
            'title'          => ['required', 'string', 'max:120'],
            'description'    => ['nullable', 'string', 'max:3000'],
            'cost'           => ['required', 'numeric', 'min:0.5', 'max:10000'],
            'margin'         => ['required', 'integer', 'min:0', 'max:500'],
            'weight'         => ['nullable', 'numeric', 'min:0', 'max:50'],       // kg, one piece — its share of the run's transport
            'ship_rate'      => ['nullable', 'numeric', 'min:0', 'max:500'],      // dollars a kilo, clearance included
            'fixed'          => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'single_price'   => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'single_too'     => ['nullable', 'boolean'],
            'single_margin'  => ['nullable', 'integer', 'min:0', 'max:500'],
            'single_fixed'   => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'reference'      => ['nullable', 'string', 'max:60'],
            'supplier'       => ['nullable', 'array'],
            'supplier.id'    => ['nullable', 'string', 'exists:suppliers,id'],
            'supplier.name'  => ['nullable', 'string', 'max:120'],
            'supplier.phone' => ['nullable', 'string', 'max:40'],
            'supplier.link'  => ['nullable', 'string', 'max:300'],
            'origin'         => ['nullable', Rule::in(array_keys(QuickSeries::ORIGINS))],
            'catalogue_ids'  => ['nullable', 'array'],
            'catalogue_ids.*' => ['string', 'exists:catalogues,id'],
            'colours'         => ['nullable', 'array', 'max:12'],
            'colours.*.name'  => ['required', 'string', 'max:30'],
            'colours.*.photo' => ['nullable', 'integer', 'min:0', 'max:9'],
            'colour_mode'     => ['nullable', Rule::in(['series', 'pick'])],
            'sizes'          => ['nullable', 'array', 'max:30'],
            'sizes.*'        => ['string', 'max:20'],
            'stock'          => ['nullable', 'array'],
            'stock.*'        => ['integer', 'min:0', 'max:100000'],
            'photo_order'    => ['nullable', 'array', 'max:10'],
            'images'         => ['nullable', 'array', 'max:10'],
            'images.*'       => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            // A DRAFT series only: its sizes may still change, and it can be published from here.
            'size_runs'      => ['nullable', 'array', 'max:6'],
            'size_runs.*'    => ['array', 'max:20'],
            'size_runs.*.*'  => ['string', 'max:20'],
            'publish'        => ['nullable', 'boolean'],
            'open_days'      => ['nullable', 'integer', 'min:0', 'max:90'],
        ]);

        try {
            $draft = QuickDrafts::find($product->id, $product->owner_affiliate_id);
            $out = QuickEdit::update($product, $d, $request->file('images') ?? []);
            if ($draft) {
                if (! empty($d['size_runs'])) QuickDrafts::setRuns($product->fresh(), $d['size_runs']);
                if (! empty($d['publish'])) $out = QuickDrafts::publish($product->fresh(), isset($d['open_days']) ? (int) $d['open_days'] : null) + $out + ['published' => true];
            }

            return $out;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}
