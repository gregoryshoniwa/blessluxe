<?php

namespace App\Console\Commands;

use App\Services\Agents\Agents;
use Illuminate\Console\Command;

/** Posts the approved drafts whose posting time has come ("post at set times"). */
class AgentsPublishDue extends Command
{
    protected $signature = 'agents:publish-due';
    protected $description = 'Post the approved marketing drafts whose scheduled time has come';

    public function handle(): int
    {
        $r = Agents::publishDue();
        $this->info("Posted {$r['posted']}, still preparing {$r['waiting']}, refused {$r['failed']}.");

        return self::SUCCESS;
    }
}
