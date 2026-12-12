<?php

namespace App\Console\Commands;

use App\Mail\SeriesReadyMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * php artisan mail:check someone@example.com
 *
 * Proves email leaves this server: says which mailer and sender are configured, sends the real
 * "your size is yours" email to the address, and prints the mail service's own refusal if there is one.
 * Run it from Laravel Cloud → Commands when an email didn't arrive.
 */
class MailCheck extends Command
{
    protected $signature = 'mail:check {to : Where to send the test}';
    protected $description = 'Send a test email with the real mailer and say exactly what happened';

    public function handle(): int
    {
        $to = (string) $this->argument('to');
        $mailer = (string) config('mail.default');
        $this->line('Mailer: ' . $mailer);
        $this->line('From:   ' . config('mail.from.name') . ' <' . config('mail.from.address') . '>');
        if (in_array($mailer, ['log', 'array'], true)) {
            $this->error("The mailer is \"{$mailer}\": emails are written to the log, not sent. Set MAIL_MAILER (and its host, username and password) in the environment.");

            return self::FAILURE;
        }
        if (str_contains((string) config('mail.from.address'), 'example.com')) {
            $this->warn('The sender is still the example address — set MAIL_FROM_ADDRESS to an address on your own domain, or mail services will refuse or bin it.');
        }

        try {
            Mail::to($to)->send(new SeriesReadyMail('Test series', 'M', '', url('/shop/series'), 'there',
                'BLESSLUXE test: your size is yours', 'This is a test of the email a customer gets when they hold a size. If you are reading it, email is leaving the shop.', 'See the series'));
        } catch (\Throwable $e) {
            $this->error('The mail service refused it: ' . $e->getMessage());

            return self::FAILURE;
        }
        $this->info("Sent to {$to}. If it isn't in the inbox in a minute, look in Spam — and check the sending domain is verified with the mail service (SPF and DKIM records).");

        return self::SUCCESS;
    }
}
