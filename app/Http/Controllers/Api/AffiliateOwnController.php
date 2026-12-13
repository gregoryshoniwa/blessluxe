<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Admin\QuickProductController;
use App\Http\Controllers\Api\Admin\QuickSeriesController;
use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Models\Supplier;
use App\Services\AffiliateOwn;
use App\Services\Couriers;
use App\Services\NotEnoughCredit;
use App\Services\QuickSeries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * An affiliate's OWN pieces and series: the quick form (the same one staff use, with the
 * piece created theirs), their sales, the buyer's collection reference, and issues.
 * The staff half is at the bottom. The money rules are AffiliateOwn's.
 */
class AffiliateOwnController extends Controller
{
    private function me(): Affiliate
    {
        $c = Auth::guard('customer')->user();
        $a = $c ? Affiliate::where('customer_id', $c->id)->first() : null;
        if (! $a) abort(response()->json(['error' => 'You are not an affiliate.'], 404));
        if ($a->status !== 'active') abort(response()->json(['error' => 'Your affiliate account is not active yet.'], 403));

        return $a;
    }

    /** …and the feature has to be switched on before anything can be listed. */
    private function seller(): Affiliate
    {
        $a = $this->me();
        if (! AffiliateOwn::settings()['enabled']) abort(response()->json(['error' => 'Adding your own pieces isn\'t open yet.'], 403));

        return $a;
    }

    /** GET /api/account/affiliate/own */
    public function show()
    {
        return AffiliateOwn::dashboard($this->me());
    }

    // ─── The quick form ─────────────────────────────────────────────────

    /** GET …/own/quick/series/options — the form's lists: the shop's departments, THEIR suppliers. */
    public function options()
    {
        $a = $this->seller();

        return [
            'catalogues' => QuickSeries::catalogues(),
            'suppliers'  => Supplier::where('affiliate_id', $a->id)->orderBy('name')->get(['id', 'name', 'phone', 'link', 'country']),
            'origins'    => collect(QuickSeries::ORIGINS)->map(fn ($label, $code) => ['code' => $code, 'label' => $label])->values(),
            'open_days'  => QuickSeries::OPEN_DAYS,
            // Their own sums, not the shop's last-used markup.
            'defaults'   => ['margin' => 30, 'fixed' => 0, 'open_days' => QuickSeries::settings()['open_days'], 'ship_rate' => QuickSeries::settings()['ship_rate']],
            // Without this the form says the AI isn't set up at all (it did, the first day).
            'reader'     => (new \App\Services\AI\GeminiService())->isConfigured(),
            'video_max_bytes' => 0,
            'couriers'   => Couriers::active()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
        ];
    }

    /** Run one of the form's saves as this affiliate: the piece is created theirs. */
    private function asSeller(Request $request, \Closure $save)
    {
        $a = $this->seller();
        $courier = $request->input('courier_id');
        if ($courier && ! Couriers::active()->contains('id', $courier)) return response()->json(['errors' => ['courier_id' => ['Choose a courier from the list.']]], 422);
        $supplier = is_string($request->input('supplier')) ? json_decode($request->input('supplier'), true) : $request->input('supplier');
        if (trim((string) ($supplier['name'] ?? '')) === '') return response()->json(['errors' => ['supplier' => ['Tell us who supplies this piece — the name is enough.']]], 422);
        // Never the shop's twin sums, defaults or AI bill.
        $request->merge(['ai_cost' => null]);

        QuickSeries::$seller = ['affiliate_id' => $a->id, 'courier_id' => $courier ?: null];
        try {
            return $save();
        } finally {
            QuickSeries::$seller = null;
        }
    }

    /** POST …/own/quick/series */
    public function storeSeries(Request $request)
    {
        return $this->asSeller($request, fn () => app(QuickSeriesController::class)->store($request));
    }

    /** POST …/own/quick/products */
    public function storeProduct(Request $request)
    {
        return $this->asSeller($request, fn () => app(QuickProductController::class)->store($request));
    }

    /** One paid AI helper: the affiliate's free AI credit pays first, then store credit; given back if nothing comes of it. */
    private function paidAi(string $what, \Closure $run)
    {
        $a = $this->seller();
        try {
            $key = AffiliateOwn::chargeAi($a, $what);
        } catch (NotEnoughCredit $e) {
            return response()->json(['error' => $e->getMessage(), 'needs' => 'funds'], 402);
        }
        $failed = true;
        QuickSeries::$seller = ['affiliate_id' => $a->id, 'courier_id' => null];   // books the AI's cost as an affiliate's use
        try {
            $r = $run();
            $failed = $r instanceof \Symfony\Component\HttpFoundation\Response && $r->getStatusCode() >= 400;
            // What the AI cost US is not the affiliate's to see — they pay the listed price for a use.
            $data = $r instanceof \Illuminate\Http\JsonResponse ? $r->getData(true) : (is_array($r) ? $r : null);
            if (is_array($data) && ! $failed) {
                unset($data['ai_cost'], $data['draft']['ai_cost']);

                return response()->json($data);
            }

            return $r;
        } finally {
            QuickSeries::$seller = null;
            if ($failed) AffiliateOwn::refundAi($a, $key);
        }
    }

    public function read(Request $request)    { return $this->paidAi('read', fn () => app(QuickSeriesController::class)->read($request)); }
    public function weight(Request $request)  { return $this->paidAi('weight', fn () => app(QuickSeriesController::class)->weight($request)); }
    public function colours(Request $request) { return $this->paidAi('colours', fn () => app(QuickSeriesController::class)->colours($request)); }

    /** PUT …/own/pieces/{id} { status } — take one of their pieces off sale, or put it back. */
    public function setPiece(Request $request, string $id)
    {
        $a = $this->me();
        $d = $request->validate(['status' => ['required', Rule::in(['published', 'draft'])]]);
        if (\App\Services\QuickDrafts::find($id, $a->id)) return response()->json(['error' => 'That is a draft — publish it from Drafts so its series opens.'], 422);
        $n = DB::table('products')->where('id', $id)->where('owner_affiliate_id', $a->id)->update(['status' => $d['status'], 'updated_at' => now()]);
        if (! $n && ! DB::table('products')->where('id', $id)->where('owner_affiliate_id', $a->id)->exists()) return response()->json(['error' => 'That is not one of your pieces.'], 404);

        return AffiliateOwn::dashboard($a);
    }

    // ─── Drafts: forwarded to the Telegram bot, or saved as a draft in the form ─────

    /** GET …/own/drafts */
    public function drafts(Request $request)
    {
        $a = $this->seller();

        return \App\Services\QuickDrafts::list(max(1, (int) $request->query('page', 1)), min(50, max(5, (int) $request->query('per', 25))), $a->id);
    }

    /** POST …/own/drafts/{id}/publish */
    public function publishDraft(string $id)
    {
        $a = $this->seller();
        $p = \App\Services\QuickDrafts::find($id, $a->id);
        if (! $p) return response()->json(['error' => 'That draft is no longer waiting.'], 404);
        try {
            return \App\Services\QuickDrafts::publish($p);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /** DELETE …/own/drafts/{id} */
    public function deleteDraft(string $id)
    {
        $a = $this->seller();
        $p = \App\Services\QuickDrafts::find($id, $a->id);
        if (! $p) return response()->json(['error' => 'That draft is no longer waiting.'], 404);
        \App\Services\QuickDrafts::delete($p);

        return ['ok' => true];
    }

    /** GET …/own/quick/form/{id} — one of THEIR drafts, to check in the form. */
    public function draftForm(string $id)
    {
        $a = $this->seller();
        $p = \App\Services\QuickDrafts::find($id, $a->id);
        if (! $p) return response()->json(['error' => 'Only your drafts can be opened here.'], 404);

        return ['form' => \App\Services\QuickEdit::formFor($p)];
    }

    /** POST …/own/quick/edit/{id} — save (and maybe publish) one of THEIR drafts. Published pieces are not edited here. */
    public function draftSave(Request $request, string $id)
    {
        $a = $this->seller();
        if (! \App\Services\QuickDrafts::find($id, $a->id)) return response()->json(['error' => 'Only your drafts can be changed here.'], 404);

        return $this->asSeller($request, fn () => app(\App\Http\Controllers\Api\Admin\QuickEditController::class)->update($request, $id));
    }

    /** POST …/own/telegram/link — a one-time link that ties their Telegram to the bot, for drafts from forwards. */
    public function telegramLink()
    {
        $a = $this->seller();
        $url = \App\Services\TelegramDrafts::linkForAffiliate($a->id);
        if (! $url) return response()->json(['error' => 'Telegram is not set up just now.'], 422);

        return ['url' => $url];
    }

    /** DELETE …/own/telegram */
    public function telegramUnlink()
    {
        $a = $this->me();
        DB::table('telegram_staff_chats')->where('affiliate_id', $a->id)->delete();

        return AffiliateOwn::dashboard($a);
    }

    /** POST …/own/whatsapp/link — one-time words to send FROM their own WhatsApp to the shop's number; sending them is the proof. */
    public function whatsappLink()
    {
        $a = $this->seller();
        if (! \App\Services\WhatsApp::configured()) return response()->json(['error' => 'WhatsApp is not set up just now.'], 422);

        return \App\Services\WhatsAppDrafts::linkForAffiliate($a->id);
    }

    /** DELETE …/own/whatsapp */
    public function whatsappUnlink()
    {
        $a = $this->me();
        DB::table('whatsapp_staff_numbers')->where('affiliate_id', $a->id)->delete();

        return AffiliateOwn::dashboard($a);
    }

    // ─── Sales ──────────────────────────────────────────────────────────

    /** POST …/own/claim { code } — the buyer's collection reference. */
    public function claim(Request $request)
    {
        $a = $this->me();
        $d = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $r = AffiliateOwn::claim($a, $d['code']);
        if (! $r['ok']) return response()->json(['error' => $r['error']], 422);

        return $r + AffiliateOwn::dashboard($a->fresh());
    }

    // ─── The hand-over desk: show the piece first, hand over on a second press ───

    /** GET …/own/collect */
    public function collectDesk()
    {
        return \App\Services\Collections::affiliateDesk($this->me());
    }

    /** POST …/own/collect/find { code } — which piece is it? Changes nothing; a wrong guess is counted. */
    public function collectFind(Request $request)
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $r = \App\Services\Collections::forAffiliate($this->me(), $d['code']);

        return $r['ok'] ? ['ok' => true, 'item' => $r['item']] : response()->json(['error' => $r['error']], 422);
    }

    /** POST …/own/collect/hand-over { code } — the sale becomes theirs. */
    public function collectHandOver(Request $request)
    {
        $a = $this->me();
        $d = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $r = \App\Services\Collections::affiliateHandOver($a, $d['code']);

        return $r['ok'] ? $r + ['desk' => \App\Services\Collections::affiliateDesk($a)] : response()->json(['error' => $r['error']], 422);
    }

    /** POST …/own/issues { sale_id?, kind, note } */
    public function openIssue(Request $request)
    {
        $a = $this->me();
        $d = $request->validate(['sale_id' => ['nullable', 'string', 'max:40'], 'kind' => ['required', Rule::in(AffiliateOwn::KINDS)], 'note' => ['required', 'string', 'min:5', 'max:2000']]);
        try {
            AffiliateOwn::openIssue($a->id, $d['sale_id'] ?? null, $d['kind'], $d['note'], 'affiliate');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return AffiliateOwn::dashboard($a);
    }

    // ─── Staff ──────────────────────────────────────────────────────────

    /** GET /api/admin/affiliate-own — the switch, the AI price, every issue, and what is waiting on a hand-over. */
    public function admin()
    {
        $codes = Affiliate::pluck('code', 'id');
        $issues = DB::table('affiliate_issues')->orderByRaw("status = 'open' desc")->orderByDesc('id')->limit(100)->get();
        $sales = DB::table('affiliate_own_sales')->whereIn('id', $issues->pluck('own_sale_id')->filter()->all())->get()->keyBy('id');

        return [
            'settings' => AffiliateOwn::settings(), 'limits' => AffiliateOwn::LIMITS,
            'open' => $issues->where('status', 'open')->count(),
            'issues' => $issues->map(fn ($i) => AffiliateOwn::issueShape($i) + ['affiliate' => $codes[$i->affiliate_id] ?? '—',
                'sale' => ($s = $sales[$i->own_sale_id] ?? null) ? AffiliateOwn::saleShape($s) + ['collection_code' => $s->collection_code] : null])->values(),
            'pieces' => DB::table('products')->whereNotNull('owner_affiliate_id')->count(),
            'awaiting' => AffiliateOwn::money((int) DB::table('affiliate_own_sales')->whereIn('status', ['awaiting_collection', 'awaiting_fill'])->sum('amount')),
        ];
    }

    public function adminUpdate(Request $request)
    {
        AffiliateOwn::setConfig($request->validate(['enabled' => ['sometimes', 'boolean'], 'ai_cents' => ['sometimes', 'integer', 'between:' . implode(',', AffiliateOwn::LIMITS['ai_cents'])]]));

        return $this->admin();
    }

    /** POST /api/admin/affiliate-issues { affiliate_id, sale_id?, kind, note } — staff open one (a buyer complained to us). */
    public function adminOpen(Request $request)
    {
        $d = $request->validate(['affiliate_id' => ['required', 'string', 'exists:affiliates,id'], 'sale_id' => ['nullable', 'string'], 'kind' => ['required', Rule::in(AffiliateOwn::KINDS)], 'note' => ['required', 'string', 'min:5', 'max:2000']]);
        try {
            AffiliateOwn::openIssue($d['affiliate_id'], $d['sale_id'] ?? null, $d['kind'], $d['note'], 'staff');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return $this->admin();
    }

    /** PUT /api/admin/affiliate-issues/{id} { outcome, note? } */
    public function adminResolve(Request $request, string $id)
    {
        $d = $request->validate(['outcome' => ['required', Rule::in(['released', 'refunded', 'closed'])], 'note' => ['nullable', 'string', 'max:2000']]);
        try {
            AffiliateOwn::resolveIssue($id, $d['outcome'], $d['note'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }

        return $this->admin();
    }
}
