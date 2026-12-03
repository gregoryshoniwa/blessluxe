<?php

namespace App\Console\Commands;

use App\Services\Agents\Agents;
use Illuminate\Console\Command;

/**
 * The agents' daily sitting: the Director chooses today's posts, then each is
 * written, pictured and checked. Scheduled every morning (routes/console.php);
 * safe to run twice — a date gets one daily run. Nothing is posted: the drafts
 * wait at /admin/agents for a person.
 */
class AgentsRun extends Command
{
    protected $signature = 'agents:run';
    protected $description = 'Draft today\'s social posts for approval (the marketing agents\' daily run)';

    public function handle(): int
    {
        $r = Agents::daily();
        if (! $r['ran']) {
            $this->line('Nothing done: ' . $r['reason'] . '.');
            return self::SUCCESS;
        }
        $this->info("Planned {$r['planned']} post(s), {$r['made']} ready for review. Spent this month: $" . number_format(Agents::spent(), 2) . '.');

        return self::SUCCESS;
    }
}
