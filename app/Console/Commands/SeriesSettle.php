<?php

namespace App\Console\Commands;

use App\Services\SeriesRefunds;
use Illuminate\Console\Command;

/**
 * Closes every series whose deadline has passed unfilled and pays its buyers
 * back as store credit or a voucher. Hourly (routes/console.php); safe to run
 * as often as you like — every step is once-only.
 */
class SeriesSettle extends Command
{
    protected $signature = 'series:settle';
    protected $description = 'Close series past their deadline and pay their buyers back';

    public function handle(): int
    {
        $r = SeriesRefunds::sweep();
        // Approved series: a size nobody paid for in time is open again.
        $lapsed = \App\Services\SeriesHolds::reap();
        // …and whoever is in the last hours of their time to pay is reminded, once.
        $reminded = \App\Services\SeriesHolds::remind();
        $this->info("Closed {$r['expired']} series; paid back {$r['refunded']} order(s); {$lapsed} unpaid size(s) reopened; {$reminded} holder(s) reminded to pay.");

        return self::SUCCESS;
    }
}
