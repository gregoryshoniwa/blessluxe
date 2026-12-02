<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Your series is full" — for a buyer who has no account, and so no bell.
 * Account holders get the same news as a notification instead.
 *
 * NOT queued: no queue worker runs in production.
 */
class SeriesFilledMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $seriesTitle, public string $code, public string $orderNumber) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->seriesTitle} is full — it's being ordered now");
    }

    public function content(): Content
    {
        $base = rtrim((string) config('app.url', '/'), '/');

        return new Content(view: 'mail.series-filled', with: [
            'seriesTitle' => $this->seriesTitle,
            'orderNumber' => $this->orderNumber,
            'seriesUrl'   => "{$base}/shop/series/{$this->code}",
        ]);
    }
}
