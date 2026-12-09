<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Messenger;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

/** Meta's side of Facebook Messenger: the webhook handshake and the webhook. See App\Services\Messenger. */
class MessengerController extends Controller
{
    /** GET /api/store/messenger/webhook — Meta echoes back the verify token we typed into its form. */
    public function verify(Request $request)
    {
        $ours = (string) config('services.messenger.verify_token');
        if ($ours !== '' && $request->query('hub_mode') === 'subscribe' && hash_equals($ours, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /** POST /api/store/messenger/webhook — stored now, answered after the 200 (Meta redelivers a slow one). */
    public function receive(Request $request)
    {
        if (! Messenger::verify($request->getContent(), $request->header('X-Hub-Signature-256'))) {
            return response('Forbidden', 403);
        }
        foreach (Messenger::receive((array) $request->json()->all()) as $message) {
            defer(fn () => Messenger::handle($message));
        }

        return response('EVENT_RECEIVED', 200);
    }
}
