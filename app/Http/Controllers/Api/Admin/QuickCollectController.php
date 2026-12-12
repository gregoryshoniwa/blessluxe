<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Collections;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Quick process → Collect: a customer reads out a collection code, staff see the piece and hand it over. */
class QuickCollectController extends Controller
{
    /** GET /api/admin/quick/collect — what is waiting for its buyer. Never a code. */
    public function index()
    {
        return Collections::staffDesk();
    }

    /** POST /api/admin/quick/collect/find { code } — which piece is it? Changes nothing. */
    public function find(Request $request)
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $r = Collections::forStaff($d['code']);

        return $r['ok'] ? $r : response()->json(['error' => $r['error']], 422);
    }

    /** POST /api/admin/quick/collect/hand-over { kind, id, code } */
    public function handOver(Request $request)
    {
        $d = $request->validate(['kind' => ['required', Rule::in(['order', 'parcel', 'own'])], 'id' => ['required', 'string', 'max:64'], 'code' => ['required', 'string', 'max:20']]);
        $r = Collections::staffHandOver($d['kind'], $d['id'], $d['code'], (string) Auth::guard('web')->id());

        return $r['ok'] ? $r + ['desk' => Collections::staffDesk()] : response()->json(['error' => $r['error']], 422);
    }

    /** POST /api/admin/quick/collect/ready { id } — the order is packed: tell the buyer, with their code. */
    public function ready(Request $request)
    {
        $d = $request->validate(['id' => ['required', 'string', 'max:64']]);
        $r = Collections::markReady($d['id']);

        return $r['ok'] ? ['ok' => true, 'desk' => Collections::staffDesk()] : response()->json(['error' => $r['error']], 422);
    }
}
