<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Agents\YouTube;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** The shop's YouTube channel: a person signs it in (Google), and can forget it. */
class AdminYouTubeController extends Controller
{
    /** GET /api/admin/agents/youtube */
    public function show()
    {
        return ['connection' => YouTube::connection()];
    }

    /** GET /api/admin/agents/youtube/connect — off to Google to sign in. A page navigation, not an API call. */
    public function connect(Request $request)
    {
        // The button is on two pages; the person comes back to the one they pressed it on.
        $page = $request->query('from') === 'agents' ? '/admin/agents' : '/admin/tutorials';
        if (! YouTube::configured()) return redirect($page . '?youtube=' . urlencode('YouTube is not set up on this server yet.'));
        $state = Str::random(40);
        $request->session()->put('youtube_oauth_state', $state);
        $request->session()->put('youtube_oauth_back', $page);

        return redirect()->away(YouTube::authorizeUrl($state));
    }

    /** GET /api/admin/agents/youtube/callback — Google sends the signed-in admin back here. */
    public function callback(Request $request)
    {
        // Only ever one of our own two pages — the address is never taken from the request.
        $page = $request->session()->pull('youtube_oauth_back') === '/admin/agents' ? '/admin/agents' : '/admin/tutorials';
        $back = fn (string $say) => redirect($page . '?youtube=' . urlencode($say));
        $state = (string) $request->session()->pull('youtube_oauth_state', '');
        // The state is ours and single-use: an answer we didn't ask for connects nothing.
        if ($state === '' || ! hash_equals($state, (string) $request->query('state', ''))) return $back('That sign-in could not be matched to this browser. Press Connect YouTube again.');
        if ($request->query('error')) return $back('Google did not connect the account: ' . Str::limit((string) $request->query('error'), 200));
        if (! $request->query('code')) return $back('Google sent nothing back. Press Connect YouTube again.');

        try {
            $c = YouTube::connect((string) $request->query('code'), Auth::guard('web')->user()?->email);
        } catch (\Throwable $e) {
            report($e);

            return $back($e->getMessage());
        }

        return $back('connected:' . $c['name']);
    }

    /** POST /api/admin/agents/items/{id}/youtube { title, privacy } — an approved draft's reel, as a Short. */
    public function postReel(Request $request, string $id)
    {
        $item = \App\Models\ContentItem::findOrFail($id);
        $d = $request->validate(['title' => ['nullable', 'string', 'max:100'], 'privacy' => ['required', \Illuminate\Validation\Rule::in(array_keys(YouTube::PRIVACY))]],
            ['privacy.required' => 'Choose who can see the video on YouTube.']);
        $r = YouTube::postReel($item, trim((string) ($d['title'] ?? '')), $d['privacy'], (string) Auth::guard('web')->id());

        return response()->json(['result' => $r, 'post' => \App\Services\Agents\Publisher::posts((string) $item->id)[YouTube::PLATFORM] ?? null], $r['status'] === 'failed' ? 422 : 200);
    }

    /** DELETE /api/admin/agents/youtube */
    public function disconnect()
    {
        YouTube::disconnect();

        return ['connection' => YouTube::connection()];
    }
}
