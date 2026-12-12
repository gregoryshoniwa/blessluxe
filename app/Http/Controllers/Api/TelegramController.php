<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TelegramTell;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** What people write to the shop's Telegram bot. Telegram calls this; it is trusted only by the secret header. */
class TelegramController extends Controller
{
    /** POST /api/store/telegram/webhook */
    public function receive(Request $request)
    {
        if (! TelegramTell::on() || ! hash_equals(TelegramTell::secret(), (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) abort(403);
        $update = (array) $request->json()->all();
        // Answered at once (Telegram redelivers what isn't); the work is done after.
        defer(function () use ($update) {
            try { TelegramTell::receive($update); } catch (\Throwable $e) { Log::warning('[telegram] could not handle an update', ['error' => class_basename($e)]); }
        });

        return ['ok' => true];
    }
}
