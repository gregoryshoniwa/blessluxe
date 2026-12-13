<?php

namespace App\Console\Commands;

use App\Services\TelegramPosts;
use Illuminate\Console\Command;

/**
 * Keeps the shop's Telegram channel true: posts series that have no post yet
 * (a few a run) and edits the posts whose series changed. Every five minutes
 * (routes/console.php), also a button on Quick process → Series. `--check`
 * only asks Telegram whether the bot may post in the channel.
 */
class TelegramSync extends Command
{
    protected $signature = 'telegram:sync {--check : Only prove the bot and the channel} {--webhook : Tell Telegram where to send what people write to the bot}';
    protected $description = 'Post open series to the Telegram channel and keep their posts up to date';

    public function handle(): int
    {
        // Photos a staff member forwarded without words: drafted from the photos alone after a few minutes.
        if ($w = \App\Services\WhatsAppDrafts::sweep()) $this->info("Drafted {$w} post(s) forwarded on WhatsApp that came without words.");
        if (\App\Services\TelegramTell::on() && ($n = \App\Services\TelegramDrafts::sweep())) $this->info("Drafted {$n} forwarded post(s) that came without words.");
        if (! TelegramPosts::on()) {
            $this->warn('Telegram posting is off: set TELEGRAM_BOT_TOKEN and TELEGRAM_CHANNEL.');

            return self::SUCCESS;
        }
        if ($this->option('webhook')) {
            $ok = \App\Services\TelegramTell::ensureWebhook(true);
            $ok ? $this->info('Telegram will send what people write to the bot to this site.') : $this->error('The webhook could not be set (it needs an https APP_URL and a working bot token).');

            return $ok ? self::SUCCESS : self::FAILURE;
        }
        if ($this->option('check')) {
            $c = TelegramPosts::check();
            $c['ok'] ? $this->info("{$c['bot']} may post in {$c['channel']}.") : $this->error((string) $c['problem']);

            return $c['ok'] ? self::SUCCESS : self::FAILURE;
        }
        $r = TelegramPosts::sweep();
        $this->info("Posted {$r['posted']}, edited {$r['edited']}, failed {$r['failed']}; {$r['waiting']} still to post." . ($r['error'] ? " Last problem: {$r['error']}" : ''));

        return self::SUCCESS;
    }
}
