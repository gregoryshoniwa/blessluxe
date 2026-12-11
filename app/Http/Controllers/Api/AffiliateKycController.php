<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Services\AffiliateKyc;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Affiliate KYC: the affiliate's own side (how to be paid, contact address, ID copy)
 * and staff's side (read it, open an ID copy, verify or reject). See App\Services\AffiliateKyc.
 */
class AffiliateKycController extends Controller
{
    /** The signed-in customer's affiliate — whatever its status: details can be sent while an application waits. */
    private function me(): Affiliate
    {
        $c = Auth::guard('customer')->user();
        if (! $c) abort(response()->json(['error' => 'Sign in first.'], 401));
        $a = Affiliate::where('customer_id', $c->id)->first();
        if (! $a) abort(response()->json(['error' => 'You are not an affiliate.'], 404));

        return $a;
    }

    /** GET /api/account/affiliate/kyc */
    public function show()
    {
        return ['kyc' => AffiliateKyc::forOwner($this->me())];
    }

    /** PUT /api/account/affiliate/kyc { method, payout: {...}, address: {...} } */
    public function update(Request $request)
    {
        $a = $this->me();
        $errors = AffiliateKyc::save($a, $request->only(['method', 'payout', 'address']));
        if ($errors) return response()->json(['errors' => array_map(fn ($e) => [$e], $errors)], 422);

        return ['kyc' => AffiliateKyc::forOwner($a)];
    }

    /** POST /api/account/affiliate/kyc/documents (file, label?) */
    public function addDocument(Request $request)
    {
        $a = $this->me();
        $file = $request->file('file');
        if (! $file) return response()->json(['error' => 'Choose a file to upload.'], 422);
        if ($error = AffiliateKyc::addDocument($a, $file, $request->input('label'))) return response()->json(['error' => $error], 422);

        return ['kyc' => AffiliateKyc::forOwner($a)];
    }

    /** DELETE /api/account/affiliate/kyc/documents/{doc} */
    public function removeDocument(string $doc)
    {
        $a = $this->me();
        if (! AffiliateKyc::removeDocument($a, $doc)) return response()->json(['error' => 'That file is not there any more.'], 404);

        return ['kyc' => AffiliateKyc::forOwner($a)];
    }

    // ─── Staff ─────────────────────────────────────────────────────────────

    /** GET /api/admin/affiliates/{id}/kyc/documents/{doc} — the ID copy itself, decrypted for this request only. */
    public function file(string $id, string $doc)
    {
        $a = Affiliate::findOrFail($id);
        $file = AffiliateKyc::file($a, $doc);
        if (! $file) return response()->json(['error' => 'That file could not be opened.'], 404);
        // Who looked at whose ID, and when.
        Log::info('[affiliate kyc] ID copy opened', ['affiliate' => $a->id, 'doc' => $doc, 'by' => Auth::guard('web')->user()?->email]);
        [$bytes, $mime, $name] = $file;

        return response($bytes, 200, [
            'Content-Type'              => $mime,
            'Content-Disposition'       => 'inline; filename="' . $name . '"',
            'Cache-Control'             => 'private, no-store',
            'X-Content-Type-Options'    => 'nosniff',
        ]);
    }

    /** PUT /api/admin/affiliates/{id}/kyc { status: verified|rejected, note? } */
    public function review(Request $request, string $id)
    {
        $a = Affiliate::findOrFail($id);
        $error = AffiliateKyc::review($a, (string) $request->input('status'), $request->input('note'), Auth::guard('web')->user()?->email);
        if ($error) return response()->json(['error' => $error], 422);

        return ['kyc' => AffiliateKyc::forStaff($a)];
    }
}
