<?php

namespace App\Console\Commands;

use App\Models\PaymentSession;
use App\Services\Payments\Payments;
use Illuminate\Console\Command;

/**
 * Ask every gateway about payments still marked pending.
 *
 * Paynow tells us when a payment lands (IPN). VelocityAfrica doesn't — so a
 * customer who paid by USSD and then closed the tab leaves a paid payment we
 * haven't heard about, with no order made. This finds those. No scheduler
 * It is a button on /admin/payments and runs every 15 minutes in the schedule.
 * A payment still open a day later is closed as not completed (Payments::reconcile),
 * so what it held goes back; a late "paid" is still honoured.
 */
class PaymentsReconcile extends Command
{
    protected $signature = 'payments:reconcile {--days=30} {--limit=60}';
    protected $description = 'Refresh pending payment sessions against their gateways and apply the outcome';

    public function handle(): int
    {
        $r = Payments::reconcile((int) $this->option('limit'), (int) $this->option('days'));
        $this->info(sprintf('Checked %d pending payment(s); %d settled; %d still open; %d closed one(s) turned out paid.', $r['checked'], $r['settled'], $r['left'], $r['recovered']));

        return self::SUCCESS;
    }
}
