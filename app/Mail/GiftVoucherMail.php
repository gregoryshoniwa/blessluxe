<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A gift voucher's code — to the person it's for, and a copy to whoever paid
 * (their proof, and the fallback if the recipient's address was mistyped).
 *
 * NOT queued: no queue worker runs in production.
 */
class GiftVoucherMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public object $voucher, public bool $forBuyer = false) {}

    public function envelope(): Envelope
    {
        $amount = '$' . number_format($this->voucher->amount / 100, 2);

        return new Envelope(subject: $this->forBuyer
            ? "Your {$amount} BLESSLUXE gift voucher for {$this->voucher->recipient_name} is on its way"
            : (($this->voucher->buyer_name ?: 'Someone') . " sent you a {$amount} BLESSLUXE gift voucher"));
    }

    public function content(): Content
    {
        $base = rtrim((string) config('app.url', '/'), '/');

        return new Content(view: 'mail.gift-voucher', with: [
            'v'         => $this->voucher,
            'forBuyer'  => $this->forBuyer,
            'amount'    => '$' . number_format($this->voucher->amount / 100, 2),
            'redeemUrl' => "{$base}/account?tab=credit&code=" . urlencode($this->voucher->code),
        ]);
    }
}
