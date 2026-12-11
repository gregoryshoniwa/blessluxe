<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Agents\OutOfBudget;
use App\Services\Sourcing;
use App\Services\WarRoom\WarRoom;
use App\Services\WhatsApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The War Room's Suppliers tab: suppliers the scout found, the conversations a
 * person started, and what the buyer has to order and has asked about. See
 * App\Services\Sourcing for the rules — a person chooses who is written to first.
 */
class AdminSourcingController extends Controller
{
    /** GET /api/admin/sourcing */
    public function show()
    {
        return self::state();
    }

    /** PUT /api/admin/sourcing — auto-ask, the brief, the template names. */
    public function update(Request $request)
    {
        Sourcing::setConfig($request->validate([
            'auto_ask'       => ['sometimes', 'boolean'],
            'brief'          => ['sometimes', 'nullable', 'string', 'max:600'],
            'intro_template' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'check_template' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'lang'           => ['sometimes', 'string', 'max:5'],
        ]));

        return self::state();
    }

    /** POST /api/admin/sourcing/find {country, what} — the scout searches; nothing is messaged. */
    public function find(Request $request)
    {
        $data = $request->validate(['country' => ['required', Rule::in(array_keys(Sourcing::COUNTRIES))], 'what' => ['nullable', 'string', 'max:200']]);
        set_time_limit(240);

        return self::guarded(fn () => ['result' => Sourcing::find($data['country'], (string) ($data['what'] ?? ''))] + self::state());
    }

    /** POST /api/admin/sourcing/leads — a supplier the owner already knows of. */
    public function addLead(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'phone' => ['required', 'string', 'max:30'], 'country' => ['nullable', Rule::in(array_keys(Sourcing::COUNTRIES))], 'sells' => ['nullable', 'string', 'max:390']]);
        $phone = WhatsApp::phone($data['phone']);
        if (! $phone) return response()->json(['message' => 'That does not look like a WhatsApp number. Include the country code, e.g. +86…'], 422);
        if (DB::table('supplier_leads')->where('phone', $phone)->exists()) return response()->json(['message' => 'That number is already on the list.'], 422);
        DB::table('supplier_leads')->insert(['id' => (string) Str::ulid(), 'name' => trim(strip_tags($data['name'])), 'country' => $data['country'] ?? null, 'sells' => trim(strip_tags((string) ($data['sells'] ?? ''))) ?: null,
            'phone' => $phone, 'contact' => $data['phone'], 'status' => 'found', 'created_at' => now(), 'updated_at' => now()]);

        return self::state();
    }

    /** PUT /api/admin/sourcing/leads/{id} — fix a number, or dismiss / bring back a lead. */
    public function lead(Request $request, string $id)
    {
        $data = $request->validate(['phone' => ['sometimes', 'nullable', 'string', 'max:30'], 'status' => ['sometimes', Rule::in(['found', 'dismissed'])]]);
        $lead = DB::table('supplier_leads')->where('id', $id)->first();
        if (! $lead) abort(404);
        $patch = [];
        if (array_key_exists('phone', $data)) {
            $phone = WhatsApp::phone($data['phone']);
            if ($data['phone'] && ! $phone) return response()->json(['message' => 'That does not look like a WhatsApp number. Include the country code.'], 422);
            if ($phone && DB::table('supplier_leads')->where('phone', $phone)->where('id', '!=', $id)->exists()) return response()->json(['message' => 'Another supplier on the list has that number.'], 422);
            if ($lead->status !== 'found') return response()->json(['message' => 'The conversation has started — the number can no longer be changed.'], 422);
            $patch += ['phone' => $phone, 'contact' => $data['phone']];
        }
        if (isset($data['status'])) $patch['status'] = $data['status'];
        if ($patch) DB::table('supplier_leads')->where('id', $id)->update($patch + ['updated_at' => now()]);

        return self::state();
    }

    /** POST /api/admin/sourcing/leads/{id}/start — a person says: write to this one. */
    public function start(string $id)
    {
        return self::guarded(function () use ($id) {
            Sourcing::start($id, (string) Auth::guard('web')->id());

            return self::state();
        });
    }

    /** POST /api/admin/sourcing/leads/{id}/keep — make them a supplier on record. */
    public function keep(string $id)
    {
        return self::guarded(function () use ($id) {
            Sourcing::keep($id);

            return self::state();
        });
    }

    /** POST /api/admin/sourcing/suppliers/{id}/ask — check availability of what is waiting to be ordered. */
    public function ask(string $id)
    {
        return self::guarded(function () use ($id) {
            Sourcing::ask($id, (string) Auth::guard('web')->id());

            return self::state();
        });
    }

    /** POST /api/admin/sourcing/checks/{id}/paid — the owner paid the supplier; its lines are ticked as confirmed. */
    public function paid(string $id)
    {
        return self::guarded(function () use ($id) {
            Sourcing::paid($id, Auth::guard('web')->user()?->name);

            return self::state();
        });
    }

    /** POST /api/admin/sourcing/templates/{which} — submit the suggested wording to Meta for review. */
    public function template(string $which)
    {
        if (! isset(Sourcing::TEMPLATES[$which])) abort(404);
        [$words, $examples] = Sourcing::TEMPLATES[$which];
        $s = Sourcing::settings();
        $r = WhatsApp::createTemplate($s[$which], 'MARKETING', $s['lang'], $words, '', $examples);
        if (! $r['ok']) return response()->json(['message' => 'Meta did not take the template: ' . $r['error']], 422);

        return self::state();
    }

    private static function guarded(\Closure $do)
    {
        try {
            return $do();
        } catch (OutOfBudget $e) {
            return response()->json(['message' => $e->getMessage(), 'needs' => 'budget'], 402);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private static function state(): array
    {
        $staff = DB::table('war_room_staff')->whereIn('key', ['scout', 'buyer'])->get(['key', 'name', 'status'])->keyBy('key');

        return [
            'settings' => Sourcing::settings(),
            'on' => WarRoom::settings()['enabled'],
            'whatsapp' => WhatsApp::configured(),
            'scout' => $staff['scout'] ?? null,
            'buyer' => $staff['buyer'] ?? null,
            'countries' => array_keys(Sourcing::COUNTRIES),
            'templates' => ['intro_template' => Sourcing::template('intro_template'), 'check_template' => Sourcing::template('check_template')],
            'to_order' => Sourcing::toOrder(),
            'leads' => DB::table('supplier_leads')->orderByRaw("CASE status WHEN 'talking' THEN 0 WHEN 'contacted' THEN 1 WHEN 'found' THEN 2 WHEN 'supplier' THEN 3 ELSE 4 END")->orderByDesc('id')->limit(200)->get()->all(),
        ];
    }
}
