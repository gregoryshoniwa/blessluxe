<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Your series didn't go ahead — here is your money back": as store credit on
 * an account, or as a voucher code for a buyer without one. See
 * App\Services\SeriesRefunds.
 *
 * NOT queued: no queue worker runs in production.
 */
class SeriesRefundMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param string  $why     expired | cancelled | left
     * @param ?string $code    the voucher code, when the money came back as a voucher
     * @param list<string> $also other things returned the way they were paid (Bees, earlier credit, a voucher)
     */
    public function __construct(public string $seriesTitle, public string $orderNumber, public string $why, public string $amount, public ?string $code = null, public array $also = []) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->code
            ? "Your {$this->amount} BLESSLUXE voucher — {$this->seriesTitle}"
            : "{$this->amount} is back in your BLESSLUXE credit — {$this->seriesTitle}");
    }

    public function content(): Content
    {
        $base = rtrim((string) config('app.url', '/'), '/');

        return new Content(view: 'mail.series-refund', with: [
            'seriesTitle' => $this->seriesTitle, 'orderNumber' => $this->orderNumber, 'amount' => $this->amount, 'code' => $this->code, 'also' => $this->also,
            'reason'      => ['expired' => "didn't fill before its deadline", 'cancelled' => 'was cancelled', 'left' => 'is no longer holding your size, as you asked'][$this->why] ?? 'did not go ahead',
            'shopUrl'     => "{$base}/shop/series",
            'creditUrl'   => "{$base}/account?tab=credit" . ($this->code ? '&code=' . urlencode($this->code) : ''),
        ]);
    }
}
