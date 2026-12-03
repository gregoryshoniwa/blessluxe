<?php

namespace App\Console\Commands;

use App\Services\WhatsApp;
use Illuminate\Console\Command;

/**
 * Proves the WhatsApp credentials before anything depends on them: asks Meta
 * about our own number, says what the webhook needs, and — given a phone
 * number — sends Meta's built-in "hello_world" template to it.
 */
class WhatsAppCheck extends Command
{
    protected $signature = 'whatsapp:check {to? : A phone number to send a test message to}';
    protected $description = 'Verify the WhatsApp Business credentials, and optionally send a test message';

    public function handle(): int
    {
        $r = WhatsApp::check();
        if (! $r['ok']) {
            $this->error('WhatsApp is not working: ' . $r['error']);
            return self::FAILURE;
        }
        $this->line('Number   : <info>' . ($r['display_phone_number'] ?? '?') . '</info> (' . ($r['verified_name'] ?? 'no display name') . ')');
        $this->line('Quality  : ' . ($r['quality_rating'] ?? 'unknown'));
        $this->line('Webhook  : ' . WhatsApp::link('/api/store/whatsapp/webhook'));
        $this->line('  secret : ' . (config('services.whatsapp.app_secret') ? '<info>set</info>' : '<error>WHATSAPP_APP_SECRET is missing — no incoming message will be accepted</error>'));
        $this->line('  verify : ' . (config('services.whatsapp.verify_token') ? '<info>set</info>' : '<error>WHATSAPP_VERIFY_TOKEN is missing — Meta cannot confirm the webhook</error>'));
        $this->line('LUXE     : ' . (config('services.whatsapp.luxe') ? 'answers messages' : 'off (messages are only logged)'));

        if ($to = $this->argument('to')) {
            $phone = WhatsApp::phone($to);
            if (! $phone) {
                $this->error("\"$to\" is not a phone number.");
                return self::FAILURE;
            }
            // hello_world exists on every account, in en_US, and takes no parameters.
            config(['services.whatsapp.template_lang' => 'en_US']);
            $sent = WhatsApp::template($phone, 'hello_world', []);
            $sent ? $this->info("Sent hello_world to +$phone.") : $this->error('Meta refused it — the reason is in storage/logs/laravel.log under [whatsapp].');
            return $sent ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }
}
