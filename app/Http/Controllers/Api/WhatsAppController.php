<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

/**
 * Meta's side of WhatsApp: the one-time handshake that proves the webhook
 * address is ours, and the webhook itself. See App\Services\WhatsApp.
 */
class WhatsAppController extends Controller
{
    /** GET /api/store/whatsapp — may the checkout offer updates on WhatsApp? */
    public function info()
    {
        return response()->json(['updates' => WhatsApp::configured()]);
    }

    /** GET /api/store/whatsapp/webhook — Meta echoes back the verify token we typed into its form. */
    public function verify(Request $request)
    {
        $ours = (string) config('services.whatsapp.verify_token');
        // PHP turns the dots of hub.mode / hub.verify_token / hub.challenge into underscores.
        if ($ours !== '' && $request->query('hub_mode') === 'subscribe' && hash_equals($ours, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * POST /api/store/whatsapp/webhook — messages in, ticks on messages out.
     * Meta wants its 200 quickly and redelivers if it doesn't get one, so the
     * messages are stored now and LUXE's answer is worked out after the response.
     */
    public function receive(Request $request)
    {
        if (! WhatsApp::verify($request->getContent(), $request->header('X-Hub-Signature-256'))) {
            return response('Forbidden', 403);
        }

        foreach (WhatsApp::receive((array) $request->json()->all()) as $message) {
            defer(fn () => WhatsApp::handle($message));
        }

        return response('ok', 200);
    }
}
