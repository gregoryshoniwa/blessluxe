<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Ga4;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** Letting the War Room's IT team READ the shop's Google Analytics: a person signs in with Google, and can forget it. */
class AdminAnalyticsController extends Controller
{
    private const BACK = '/admin/war-room?tab=settings&analytics=';

    /** GET /api/admin/war-room/analytics */
    public function show()
    {
        return ['connection' => Ga4::connection()];
    }

    /** GET /api/admin/war-room/analytics/connect — off to Google. A page navigation, not an API call. */
    public function connect(Request $request)
    {
        if (! Ga4::canConnect()) return redirect(self::BACK . urlencode('Google sign-in is not set up on this server (GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET).'));
        $state = Str::random(40);
        $request->session()->put('ga4_oauth_state', $state);

        return redirect()->away(Ga4::authorizeUrl($state));
    }

    /** GET /api/admin/war-room/analytics/callback */
    public function callback(Request $request)
    {
        $back = fn (string $say) => redirect(self::BACK . urlencode($say));
        $state = (string) $request->session()->pull('ga4_oauth_state', '');
        // The state is ours and single-use: an answer we didn't ask for connects nothing.
        if ($state === '' || ! hash_equals($state, (string) $request->query('state', ''))) return $back('That sign-in could not be matched to this browser. Press Connect Google Analytics again.');
        if ($request->query('error')) return $back('Google did not connect the account: ' . Str::limit((string) $request->query('error'), 200));
        if (! $request->query('code')) return $back('Google sent nothing back. Press Connect Google Analytics again.');

        try {
            $c = Ga4::connect((string) $request->query('code'), Auth::guard('web')->user()?->email);
        } catch (\Throwable $e) {
            report($e);

            return $back($e->getMessage());
        }

        return $back('Connected' . ($c['property_name'] ? ' to ' . $c['property_name'] : '') . '.');
    }

    /** DELETE /api/admin/war-room/analytics */
    public function disconnect()
    {
        Ga4::disconnect();

        return ['connection' => Ga4::connection()];
    }
}
