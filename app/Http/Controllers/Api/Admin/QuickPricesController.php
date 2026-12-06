<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\QuickPrices;
use App\Services\QuickSeries;
use Illuminate\Http\Request;

/** Change the markup on many pieces at once: list them, then apply a % and/or a fixed profit to the ticked ones. */
class QuickPricesController extends Controller
{
    /** GET /api/admin/quick/prices */
    public function index()
    {
        $d = QuickSeries::settings();

        return ['rows' => QuickPrices::rows(), 'defaults' => ['margin' => $d['margin'], 'fixed' => $d['fixed']]];
    }

    /** POST /api/admin/quick/prices { ids[], margin, fixed } — only what a person ticked and sent. */
    public function apply(Request $request)
    {
        $data = $request->validate([
            'ids'    => ['required', 'array', 'min:1', 'max:200'],
            'ids.*'  => ['string', 'max:64'],
            'margin' => ['required', 'integer', 'min:0', 'max:500'],
            'fixed'  => ['nullable', 'numeric', 'min:0', 'max:10000'],
        ]);
        $done = [];
        $skipped = 0;
        foreach (array_unique($data['ids']) as $id) {
            ($r = QuickPrices::apply($id, (int) $data['margin'], (float) ($data['fixed'] ?? 0))) ? $done[] = $r : $skipped++;
        }

        return ['updated' => $done, 'skipped' => $skipped, 'rows' => QuickPrices::rows()];
    }
}
