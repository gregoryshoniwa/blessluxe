<?php

namespace App\Console\Commands;

use App\Services\Messenger;
use App\Services\WhatsApp;
use Illuminate\Console\Command;

/** Says what LUXE on Messenger still needs, and (with --subscribe) points the Page's messages at this app. */
class MessengerCheck extends Command
{
    protected $signature = 'messenger:check {--subscribe : Tell Meta to send the Page\'s messages to this app}';
    protected $description = 'Verify the Facebook Messenger set-up for LUXE';

    public function handle(): int
    {
        $this->line('Webhook  : ' . WhatsApp::link('/api/store/messenger/webhook'));
        $this->line('  secret : ' . (config('services.messenger.app_secret') ? '<info>set</info>' : '<error>MESSENGER_APP_SECRET (or WHATSAPP_APP_SECRET) is missing — no message will be accepted</error>'));
        $this->line('  verify : ' . (config('services.messenger.verify_token') ? '<info>set</info>' : '<error>MESSENGER_VERIFY_TOKEN (or WHATSAPP_VERIFY_TOKEN) is missing — Meta cannot confirm the webhook</error>'));
        $this->line('LUXE     : ' . (config('services.messenger.luxe') ? 'answers messages' : 'off (messages are only logged)'));

        if ($this->option('subscribe')) {
            $s = Messenger::subscribe();
            $s['ok'] ? $this->info('The Page now sends its messages to this app.') : $this->error('Meta refused: ' . $s['error']);
        }
        $r = Messenger::check();
        if (! $r['ok']) {
            $this->error('Messenger is not ready: ' . $r['error']);
            return self::FAILURE;
        }
        $this->line('Page     : ' . ($r['subscribed'] ? '<info>sends its messages here</info>' : '<error>does not send its messages here yet — run with --subscribe</error>'));
        $this->line('Team     : ' . ($r['echoes'] ? 'LUXE steps back when a person answers in Business Suite' : '<comment>message_echoes is not subscribed — LUXE cannot tell when a person answers</comment>'));

        return $r['subscribed'] ? self::SUCCESS : self::FAILURE;
    }
}
