<?php

namespace App\Console\Commands;

use App\Services\WarRoom\WarRoom;
use Illuminate\Console\Command;

/**
 * The War Room's morning sitting: each member of the owner's AI staff reads
 * their own figures and leaves one proposal (or nothing), the designers attach
 * a picture, and the Chief of Staff writes the briefing. Scheduled every morning
 * (routes/console.php); safe to run twice — a member sits once per Harare day.
 * Nothing is done to the shop: proposals wait at /admin/war-room for the owner.
 */
class WarRoomRun extends Command
{
    protected $signature = 'warroom:run';
    protected $description = 'Hold the War Room\'s morning sitting (proposals and a briefing for the owner)';

    public function handle(): int
    {
        $r = WarRoom::daily();
        if (! $r['ran']) {
            $this->line('Nothing done: ' . $r['reason'] . '.');

            return self::SUCCESS;
        }
        $this->info("{$r['proposals']} proposal(s), {$r['pictures']} picture(s). Spent this month: $" . number_format(WarRoom::spent(), 2) . '.');

        return self::SUCCESS;
    }
}
