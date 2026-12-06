<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\AI\GeminiService;
use App\Services\QuickSeries;
use App\Services\QuickShipping;
use Illuminate\Http\Request;

/** Shipping for pieces listed before it went into the price: list them, estimate their weights, apply. */
class QuickShippingController extends Controller
{
    /** GET /api/admin/quick/shipping — imported pieces with no shipping in their price. */
    public function index()
    {
        return ['rows' => QuickShipping::missing(), 'included' => QuickShipping::included(), 'ship_rate' => QuickSeries::settings()['ship_rate'], 'reader' => (new GeminiService())->isConfigured()];
    }

    /** POST /api/admin/quick/shipping/estimate { ids[] } — AI's rough weight for up to 15 pieces. Saves nothing. */
    public function estimate(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:15'], 'ids.*' => ['string', 'max:64']]);
        if (! (new GeminiService())->isConfigured()) return response()->json(['error' => 'The AI reader isn\'t set up on this server.'], 422);
        GeminiService::$usageContext = ['surface' => 'quick_series'];
        set_time_limit(120);

        return QuickShipping::estimate($data['ids']);
    }

    /**
     * POST /api/admin/quick/shipping/apply { items: [{id, weight}], ship_rate } — adds each piece's
     * shipping to its price, for the next buyer. Only what a person ticked and sent.
     */
    public function apply(Request $request)
    {
        $data = $request->validate([
            'items'          => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id'     => ['required', 'string', 'max:64'],
            'items.*.weight' => ['required', 'numeric', 'min:0.05', 'max:50'],
            'ship_rate'      => ['required', 'numeric', 'min:0.5', 'max:500'],
        ]);
        $done = [];
        foreach ($data['items'] as $item) {
            if ($r = QuickShipping::apply($item['id'], (float) $item['weight'], (float) $data['ship_rate'])) $done[] = $r;
        }

        return ['updated' => $done, 'rows' => QuickShipping::missing(), 'included' => QuickShipping::included()];
    }

    /**
     * POST /api/admin/quick/shipping/remove { ids[] } — take shipping back out of these pieces' prices.
     * They go back to "shipping will be paid on collection". For the next buyer; a paid size keeps what it paid.
     */
    public function remove(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['string', 'max:64']]);
        $done = [];
        foreach (array_unique($data['ids']) as $id) {
            if ($r = QuickShipping::remove($id)) $done[] = $r;
        }

        return ['updated' => $done, 'rows' => QuickShipping::missing(), 'included' => QuickShipping::included()];
    }
}
