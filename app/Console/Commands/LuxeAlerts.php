<?php

namespace App\Console\Commands;

use App\Services\AI\Alerts;
use Illuminate\Console\Command;

/** Keeps the "tell me when…" promises LUXE takes: new arrivals, back in stock, price drops, reminders. */
class LuxeAlerts extends Command
{
    protected $signature = 'luxe:alerts';
    protected $description = 'Send the alerts shoppers asked LUXE for (new arrivals, back in stock, price drops, reminders)';

    public function handle(): int
    {
        $r = Alerts::run();
        $this->info("Checked {$r['checked']} alert(s); told {$r['sent']}.");

        return self::SUCCESS;
    }
}
