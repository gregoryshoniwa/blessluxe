<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContentItem;
use App\Services\Agents\TikTok;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The shop's TikTok account: connect it, and post an approved draft with the choices TikTok requires a person to make. */
class AdminTikTokController extends Controller
{
    /** GET /api/admin/agents/tiktok?creator=1 — the connection; with `creator`, what TikTok says about the account right now. */
    public function show(Request $request)
    {
        $out = ['connection' => TikTok::connection(), 'privacy_labels' => TikTok::PRIVACY];
        if ($request->boolean('creator') && $out['connection']['connected']) {
            try {
                $out['creator'] = TikTok::creator(true);
            } catch (\Throwable $e) {
                report($e);
                $out['creator_error'] = 'TikTok could not be asked about the account just now. Try again in a moment, or connect the account again.';
            }
        }

        return $out;
    }

    /** GET /api/admin/agents/tiktok/connect — off to TikTok to sign in. A page navigation, not an API call. */
    public function connect(Request $request)
    {
        if (! TikTok::configured()) return redirect('/admin/agents?tiktok=' . urlencode('TikTok is not set up on this server yet.'));
        $state = Str::random(40);
        $request->session()->put('tiktok_oauth_state', $state);

        return redirect()->away(TikTok::authorizeUrl($state));
    }

    /** GET /api/admin/agents/tiktok/callback — TikTok sends the signed-in admin back here. */
    public function callback(Request $request)
    {
        $back = fn (string $say) => redirect('/admin/agents?tiktok=' . urlencode($say));
        $state = (string) $request->session()->pull('tiktok_oauth_state', '');
        // The state is ours and single-use: an answer we didn't ask for connects nothing.
        if ($state === '' || ! hash_equals($state, (string) $request->query('state', ''))) return $back('That sign-in could not be matched to this browser. Press Connect TikTok again.');
        if ($request->query('error')) return $back('TikTok did not connect the account: ' . Str::limit((string) ($request->query('error_description') ?: $request->query('error')), 200));
        if (! $request->query('code')) return $back('TikTok sent nothing back. Press Connect TikTok again.');

        try {
            $c = TikTok::connect((string) $request->query('code'), Auth::guard('web')->user()?->email);
        } catch (\Throwable $e) {
            report($e);

            return $back($e->getMessage());
        }

        return $back('connected:' . $c['name']);
    }

    /** DELETE /api/admin/agents/tiktok */
    public function disconnect()
    {
        TikTok::disconnect();

        return ['connection' => TikTok::connection()];
    }

    /** POST /api/admin/agents/items/{id}/tiktok — post it, with the choices just made on the posting screen. */
    public function post(Request $request, string $id)
    {
        $item = ContentItem::findOrFail($id);
        $data = $request->validate([
            'caption'    => ['required', 'string', 'max:2200'],
            'privacy'    => ['required', Rule::in(array_keys(TikTok::PRIVACY))],
            'comment'    => ['boolean'], 'duet' => ['boolean'], 'stitch' => ['boolean'],
            'commercial' => ['boolean'], 'your_brand' => ['boolean'], 'branded' => ['boolean'],
            'consent'    => ['accepted'],
        ], ['privacy.required' => 'Choose who can see the post.', 'consent.accepted' => 'Agree to TikTok\'s terms under the caption before posting.']);

        // TikTok: with commercial content switched on, at least one of the two must be chosen.
        if (! empty($data['commercial']) && empty($data['your_brand']) && empty($data['branded'])) {
            return response()->json(['error' => 'You need to indicate if your content promotes yourself, a third party, or both.'], 422);
        }
        if (empty($data['commercial'])) $data['your_brand'] = $data['branded'] = false;

        $r = TikTok::post($item, $data, (string) Auth::guard('web')->id());

        return response()->json(['result' => $r, 'post' => self::row($item)], $r['status'] === 'failed' ? 422 : 200);
    }

    /** GET /api/admin/agents/items/{id}/tiktok — how a post TikTok is still processing went. */
    public function status(string $id)
    {
        $item = ContentItem::findOrFail($id);

        return ['result' => TikTok::check($item), 'post' => self::row($item), 'item_status' => $item->fresh()->status];
    }

    private static function row(ContentItem $item): ?array
    {
        return \App\Services\Agents\Publisher::posts((string) $item->id)[TikTok::PLATFORM] ?? null;
    }

    /**
     * GET /api/store/agents/tiktok-picture/{id}/{key}.jpg — the picture TikTok fetches for a photo post.
     * Public (TikTok has no session) but only for a key we made, and only for a draft a person approved.
     */
    public function picture(string $id, string $key)
    {
        $item = ContentItem::find($id);
        if (! $item || ! hash_equals(TikTok::pictureKey($id), $key) || ! in_array($item->status, ['approved', 'posted'], true)) abort(404);
        $bytes = TikTok::pictureBytes($item);
        if (! $bytes) abort(404);

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) strlen($bytes), 'Cache-Control' => 'public, max-age=3600']);
    }
}
