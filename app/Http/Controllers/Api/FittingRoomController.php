<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\FittingRoom;
use App\Services\NotEnoughCredit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The Fitting Room. Reading the offer is public; everything else is a signed-in customer's own. */
class FittingRoomController extends Controller
{
    private function me(): Customer
    {
        $c = Auth::guard('customer')->user();
        if (! $c) abort(response()->json(['error' => 'Sign in to use the Fitting Room.'], 401));

        return $c;
    }

    /** GET /api/store/fitting-room — is it open, and what a fitting costs. */
    public function offer()
    {
        return FittingRoom::offer();
    }

    /** GET /api/account/fitting-room */
    public function show()
    {
        return FittingRoom::state($this->me());
    }

    /** POST /api/account/fitting-room/photos */
    public function addPhoto(Request $request)
    {
        $me = $this->me();
        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to say this is a photo of you and that you are 18 or over.']);
        try {
            $photo = FittingRoom::addPhoto($me, $request->file('photo'));
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['photo' => $photo] + FittingRoom::state($me);
    }

    public function removePhoto(string $id)
    {
        FittingRoom::removePhoto($me = $this->me(), $id);

        return FittingRoom::state($me);
    }

    /** GET /api/account/fitting-room/pieces?q=&page= */
    public function pieces(Request $request)
    {
        $this->me();

        return FittingRoom::pieces($request->query('q'), (int) $request->query('page', 1));
    }

    /** POST /api/account/fitting-room/fit {photo_id, product_ids[]} — paid from store credit. */
    public function fit(Request $request)
    {
        $me = $this->me();
        $d = $request->validate(['photo_id' => ['required', 'string', 'max:40'], 'look' => ['nullable', 'string', 'max:20'], 'words' => ['nullable', 'string', 'max:' . FittingRoom::WORDS_MAX], 'product_ids' => ['required', 'array', 'min:1', 'max:' . FittingRoom::MAX_PIECES], 'product_ids.*' => ['string', 'max:60']]);
        try {
            $result = FittingRoom::fit($me, $d['photo_id'], $d['product_ids'], $d['look'] ?? 'mine', $d['words'] ?? null);
        } catch (NotEnoughCredit $e) {
            return response()->json(['error' => $e->getMessage(), 'needs' => 'funds'], 402);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['result' => $result] + FittingRoom::state($me);
    }

    /** GET …/results/{id} — how a picture still being made is doing (a queued engine can take a minute). */
    public function result(string $id)
    {
        $me = $this->me();
        $r = FittingRoom::checkFit($me, $id);
        if (! $r) abort(404);

        return ['result' => $r] + ($r['status'] === 'making' ? [] : FittingRoom::state($me));
    }

    public function keep(Request $request, string $id)
    {
        $d = $request->validate(['saved' => ['required', 'boolean']]);

        return ['result' => FittingRoom::keep($this->me(), $id, (bool) $d['saved'])];
    }

    public function removeResult(string $id)
    {
        FittingRoom::removeResult($me = $this->me(), $id);

        return FittingRoom::state($me);
    }

    /** POST …/videos {fitting_id, engine, move} — a short video of a fitting, paid from store credit. */
    public function startVideo(Request $request)
    {
        $me = $this->me();
        $d = $request->validate(['fitting_id' => ['required', 'string', 'max:40'], 'engine' => ['required', 'string', 'max:20'], 'move' => ['required', 'string', 'max:20']]);
        try {
            $clip = FittingRoom::startVideo($me, $d['fitting_id'], $d['engine'], $d['move']);
        } catch (NotEnoughCredit $e) {
            return response()->json(['error' => $e->getMessage(), 'needs' => 'funds'], 402);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return ['clip' => $clip] + FittingRoom::state($me);
    }

    /** GET …/videos/{id} — how it is going; collects the clip when it is there. */
    public function video(string $id)
    {
        $me = $this->me();
        $clip = FittingRoom::checkVideo($me, $id);
        if (! $clip) abort(404);

        return ['clip' => $clip, 'credit' => FittingRoom::state($me)['credit']];
    }

    public function removeVideo(string $id)
    {
        FittingRoom::removeVideo($me = $this->me(), $id);

        return FittingRoom::state($me);
    }

    /** GET …/videos/{id}/download */
    public function downloadVideo(string $id)
    {
        $v = \Illuminate\Support\Facades\DB::table('fitting_videos')->where('id', $id)->where('customer_id', $this->me()->id)->where('status', 'ready')->first();
        $bytes = $v ? \App\Services\Media::get($v->url) : null;
        if ($bytes === null) abort(404);

        return response($bytes, 200, ['Content-Type' => 'video/mp4', 'Content-Disposition' => 'attachment; filename="blessluxe-fitting-' . strtolower(substr($id, -6)) . '.mp4"', 'Cache-Control' => 'private, no-store']);
    }

    /** GET …/results/{id}/download — the picture as a file (the bucket is another origin, so a plain link can't "download"). */
    public function download(string $id)
    {
        $f = \Illuminate\Support\Facades\DB::table('fittings')->where('id', $id)->where('customer_id', $this->me()->id)->where('status', 'ready')->first();
        $bytes = $f ? \App\Services\Media::get($f->result_url) : null;
        if ($bytes === null) abort(404);
        $ext = str_contains((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), 'png') ? 'png' : 'jpg';

        return response($bytes, 200, ['Content-Type' => $ext === 'png' ? 'image/png' : 'image/jpeg', 'Content-Disposition' => 'attachment; filename="blessluxe-fitting-' . strtolower(substr($id, -6)) . '.' . $ext . '"', 'Cache-Control' => 'private, no-store']);
    }

    // ─── Staff ──────────────────────────────────────────────────────────

    public function admin()
    {
        return ['settings' => FittingRoom::settings(), 'limits' => FittingRoom::LIMITS, 'engines' => FittingRoom::videoEngines(), 'picture_engines' => FittingRoom::pictureEngines(), 'picture_now' => FittingRoom::pictureEngine(), 'totals' => FittingRoom::totals(), 'credit_on' => (bool) \App\Services\StoreCredit::settings()['enabled'],
            'free' => \App\Services\AiCredit::settings() + ['limits' => \App\Services\AiCredit::LIMITS['welcome_cents'], 'totals' => \App\Services\AiCredit::totals()]];
    }

    /** GET /api/admin/ai-profit?period=month|last|all — what the paid AI features took in against what the AI cost. */
    public function profit(Request $request)
    {
        return \App\Services\AiProfit::report((string) $request->query('period', 'month'));
    }

    public function adminUpdate(Request $request)
    {
        $d = $request->validate(['enabled' => ['sometimes', 'boolean'], 'price_cents' => ['sometimes', 'integer', 'between:' . implode(',', FittingRoom::LIMITS['price_cents'])],
            'videos' => ['sometimes', 'boolean'], 'picture_engine' => ['sometimes', 'in:' . implode(',', FittingRoom::PICTURE_CHOICES)], 'video_prices' => ['sometimes', 'array'], 'video_prices.*' => ['integer', 'between:' . implode(',', FittingRoom::LIMITS['video_price'])],
            'free_enabled' => ['sometimes', 'boolean'], 'free_cents' => ['sometimes', 'integer', 'between:' . implode(',', \App\Services\AiCredit::LIMITS['welcome_cents'])]]);
        FittingRoom::setConfig($d);
        $free = array_filter(['enabled' => $d['free_enabled'] ?? null, 'welcome_cents' => $d['free_cents'] ?? null], fn ($v) => $v !== null);
        if ($free) \App\Services\AiCredit::setConfig($free);

        return $this->admin();
    }
}
