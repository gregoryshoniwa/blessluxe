<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * To someone HOLDING a size in a series: "it's complete and the supplier has
 * confirmed it — pay by …", with their own link. Given a `$subjectLine` and a
 * `$note` it is the other news instead: the series closed before anyone paid.
 *
 * NOT queued: no queue worker runs in production.
 */
class SeriesReadyMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $seriesTitle,
        public string $sizes,
        public string $deadline,
        public string $link,
        public string $firstName = 'there',
        public ?string $subjectLine = null,
        public ?string $note = null,
        public string $action = "See what's open",
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine ?: "{$this->seriesTitle} is confirmed — pay for your size by {$this->deadline}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.series-ready', with: [
            'seriesTitle' => $this->seriesTitle, 'sizes' => $this->sizes, 'deadline' => $this->deadline,
            'link' => $this->link, 'firstName' => $this->firstName, 'note' => $this->note, 'action' => $this->action,
        ]);
    }
}
