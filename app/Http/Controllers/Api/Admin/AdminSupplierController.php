<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\OrderLineItem;
use App\Models\Supplier;
use App\Services\QuickSeries;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Suppliers, and what has to be ordered from each.
 *
 * A product is linked to the supplier it comes from (`products.supplier_id`).
 * Once customers have PAID, staff need one list per supplier to check and
 * confirm — that is `orders()`. Staff-only: a supplier's name, number and our
 * cost never leave the admin.
 */
class AdminSupplierController extends Controller
{
    /** GET /api/admin/suppliers — everyone on file, with how much hangs on each. */
    public function index()
    {
        $products = DB::table('products')->whereNotNull('supplier_id')->groupBy('supplier_id')
            ->selectRaw('supplier_id, count(*) as n')->pluck('n', 'supplier_id');

        return ['suppliers' => Supplier::orderBy('name')->get()->map(fn ($s) => self::shape($s) + ['products' => (int) ($products[$s->id] ?? 0)])];
    }

    /** POST /api/admin/suppliers */
    public function store(Request $request)
    {
        $d = $this->validated($request);
        if (Supplier::whereRaw('LOWER(name) = ?', [mb_strtolower($d['name'])])->exists()) {
            return response()->json(['errors' => ['name' => ['That supplier is already on file.']]], 422);
        }

        return ['supplier' => self::shape(Supplier::create(['id' => 'sup_' . Str::random(16)] + $d))];
    }

    /** PUT /api/admin/suppliers/{id} */
    public function update(Request $request, string $id)
    {
        $supplier = Supplier::findOrFail($id);
        $d = $this->validated($request);
        if (Supplier::where('id', '!=', $id)->whereRaw('LOWER(name) = ?', [mb_strtolower($d['name'])])->exists()) {
            return response()->json(['errors' => ['name' => ['Another supplier already has that name.']]], 422);
        }
        $supplier->update($d);

        return ['supplier' => self::shape($supplier)];
    }

    private function validated(Request $request): array
    {
        $d = $request->validate([
            'name'    => ['required', 'string', 'max:120'],
            'phone'   => ['nullable', 'string', 'max:40'],
            'link'    => ['nullable', 'string', 'max:300'],
            'country' => ['nullable', Rule::in(array_keys(QuickSeries::ORIGINS))],
            'notes'   => ['nullable', 'string', 'max:1000'],
        ]);
        $d['name'] = trim($d['name']);

        return $d;
    }

    private static function shape(Supplier $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'phone' => $s->phone, 'link' => $s->link, 'country' => $s->country, 'notes' => $s->notes];
    }

    /**
     * GET /api/admin/suppliers/orders?supplier=&state=open|confirmed|all&q=
     *
     * Every PAID piece, grouped by the supplier it has to come from — the list
     * staff read out to the supplier. `supplier=none` is the pieces whose
     * product isn't linked to anyone yet (so nothing is silently left off).
     * Refunded and cancelled orders are not on it.
     */
    public function orders(Request $request)
    {
        $supplier = (string) $request->query('supplier', '');
        $state = in_array($request->query('state'), ['open', 'confirmed', 'all'], true) ? $request->query('state') : 'open';
        $q = trim((string) $request->query('q', ''));

        $rows = DB::table('order_line_items as l')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->leftJoin('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->where('o.payment_status', 'paid')
            ->whereNotIn('o.status', ['refunded', 'cancelled'])
            ->when($supplier === 'none', fn ($w) => $w->whereNull('p.supplier_id'))
            ->when($supplier !== '' && $supplier !== 'none', fn ($w) => $w->where('p.supplier_id', $supplier))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('l.title', 'like', "%{$q}%")->orWhere('o.order_number', 'like', "%{$q}%")->orWhere('o.email', 'like', "%{$q}%")))
            ->orderBy('s.name')->orderByDesc('o.created_at')->orderBy('l.title')->orderBy('l.id')
            ->limit(1000)
            ->get([
                'l.id', 'l.title', 'l.variant_title', 'l.sku', 'l.thumbnail', 'l.quantity', 'l.unit_cost', 'l.unit_price', 'l.metadata', 'l.product_id',
                'o.id as order_id', 'o.order_number', 'o.email', 'o.created_at', 'o.metadata as order_metadata',
                'c.first_name', 'c.last_name',
                's.id as supplier_id', 's.name as supplier_name', 's.phone as supplier_phone', 's.link as supplier_link',
                'p.metadata as product_metadata', 'p.origin_country',
            ]);

        // A series piece is only ordered once the whole run is paid, so each
        // line says where its series stands.
        $codes = [];
        foreach ($rows as $r) {
            $r->meta = json_decode((string) $r->metadata, true) ?: [];
            if (! empty($r->meta['pack_campaign_id'])) $codes[$r->meta['pack_campaign_id']] = true;
        }
        $campaigns = $codes ? DB::table('pack_campaigns')->whereIn('id', array_keys($codes))->get(['id', 'public_code', 'title', 'status'])->keyBy('id') : collect();

        $groups = [];
        foreach ($rows as $r) {
            $confirmedAt = $r->meta['supplier_confirmed_at'] ?? null;
            if ($state === 'open' && $confirmedAt) continue;
            if ($state === 'confirmed' && ! $confirmedAt) continue;

            $key = $r->supplier_id ?: 'none';
            $groups[$key] ??= [
                'supplier' => $r->supplier_id ? ['id' => $r->supplier_id, 'name' => $r->supplier_name, 'phone' => $r->supplier_phone, 'link' => $r->supplier_link] : null,
                'lines' => [], 'pieces' => 0, 'cost' => 0, 'to_confirm' => 0,
            ];
            $order = json_decode((string) $r->order_metadata, true) ?: [];
            $product = json_decode((string) $r->product_metadata, true) ?: [];
            $campaign = ! empty($r->meta['pack_campaign_id']) ? $campaigns->get($r->meta['pack_campaign_id']) : null;
            $qty = (int) $r->quantity;

            $groups[$key]['lines'][] = [
                'id'           => $r->id,
                'title'        => $r->title,
                'size'         => $r->variant_title,
                'sku'          => $r->sku,
                'reference'    => $product['supplier_reference'] ?? null,
                'thumbnail'    => $r->thumbnail,
                'quantity'     => $qty,
                'unit_cost'    => $r->unit_cost !== null ? (int) $r->unit_cost : null,
                'product_id'   => $r->product_id,
                'origin'       => $r->origin_country,
                'order_id'     => $r->order_id,
                'order_number' => $r->order_number,
                'ordered_at'   => Carbon::parse($r->created_at)->toIso8601String(),
                'customer'     => trim("{$r->first_name} {$r->last_name}") ?: ($order['contact']['name'] ?? null) ?: $r->email,
                'series'       => $campaign ? ['code' => $campaign->public_code, 'title' => $campaign->title, 'status' => $campaign->status] : null,
                'confirmed_at' => $confirmedAt,
                'confirmed_by' => $r->meta['supplier_confirmed_by'] ?? null,
            ];
            $groups[$key]['pieces'] += $qty;
            $groups[$key]['cost'] += $qty * (int) ($r->unit_cost ?? 0);
            if (! $confirmedAt) $groups[$key]['to_confirm'] += $qty;
        }

        return ['groups' => array_values($groups), 'state' => $state, 'capped' => $rows->count() >= 1000];
    }

    /**
     * PUT /api/admin/suppliers/order-lines/{id}  { confirmed }
     *
     * "The supplier has this one." Kept on the line itself, with who ticked it
     * and when; unticking is allowed — a wrong tick must be undoable.
     */
    public function confirmLine(Request $request, string $id)
    {
        $d = $request->validate(['confirmed' => ['required', 'boolean']]);
        $line = OrderLineItem::findOrFail($id);
        $meta = is_array($line->metadata) ? $line->metadata : [];

        if ($d['confirmed']) {
            $meta['supplier_confirmed_at'] = now()->toIso8601String();
            $meta['supplier_confirmed_by'] = Auth::guard('web')->user()?->name;
        } else {
            unset($meta['supplier_confirmed_at'], $meta['supplier_confirmed_by']);
        }
        $line->update(['metadata' => $meta ?: null]);

        return ['confirmed_at' => $meta['supplier_confirmed_at'] ?? null, 'confirmed_by' => $meta['supplier_confirmed_by'] ?? null];
    }
}
