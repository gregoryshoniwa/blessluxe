<?php

namespace App\Console\Commands;

use App\Services\LuxeFollowUp as FollowUp;
use Illuminate\Console\Command;

/** LUXE comes back once to a WhatsApp chat that went quiet, before its 24 hours close. */
class LuxeFollowUp extends Command
{
    protected $signature = 'luxe:follow-up';
    protected $description = 'LUXE follows up WhatsApp chats that went quiet, once, before the 24-hour window closes';

    public function handle(): int
    {
        $r = FollowUp::run();
        $this->info("Looked at {$r['considered']} chat(s); wrote to {$r['sent']}." . ($r['why'] ? ' ' . $r['why'] : ''));

        return self::SUCCESS;
    }
}
