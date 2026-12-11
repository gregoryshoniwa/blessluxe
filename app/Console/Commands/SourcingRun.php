<?php

namespace App\Console\Commands;

use App\Services\Sourcing;
use Illuminate\Console\Command;

/**
 * The buyer's hourly round: when the owner switched "ask suppliers by itself" on,
 * every supplier with newly paid pieces to order (imports, and series that have
 * filled) is asked on WhatsApp whether they are still available. Off by default;
 * safe to run as often as you like — a piece is asked about once.
 */
class SourcingRun extends Command
{
    protected $signature = 'sourcing:run';
    protected $description = 'Ask suppliers whether newly paid pieces are still available (only when switched on)';

    public function handle(): int
    {
        $this->line('Suppliers asked: ' . Sourcing::run()['asked'] . '.');

        return self::SUCCESS;
    }
}
