<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><title>Gift voucher · BLESSLUXE</title></head>
<body style="margin:0;padding:0;background:#FDF8F3;font-family:'Helvetica Neue',Arial,sans-serif;color:#1a1a1a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#FDF8F3;padding:40px 0;">
        <tr><td align="center">
            <table role="presentation" width="560" cellspacing="0" cellpadding="0" style="background:#ffffff;border-top:3px solid #C9A84C;">
                <tr><td style="padding:48px 48px 0;text-align:center;">
                    <img src="{{ $message->embed(public_path('logo.png')) }}" alt="BLESSLUXE" height="72" style="height:72px;width:auto;display:inline-block;" />
                    <p style="font-size:10px;letter-spacing:.32em;text-transform:uppercase;color:#666;margin:14px 0 0;">Gift voucher</p>
                </td></tr>

                <tr><td style="padding:36px 48px 40px;">
                    @if ($forBuyer)
                        <p style="font-family:'Georgia',serif;font-style:italic;color:#B8860B;font-size:20px;margin:0 0 4px;">Thank you,</p>
                        <h2 style="font-family:'Georgia',serif;font-size:26px;font-weight:500;color:#000;margin:0 0 16px;">your gift is on its way.</h2>
                        <p style="line-height:1.6;color:#444;margin:0 0 16px;">
                            We've emailed a <strong>{{ $amount }}</strong> voucher to {{ $v->recipient_name }} at {{ $v->recipient_email }}.
                            Here is the code as well, in case you'd rather hand it over yourself.
                        </p>
                    @else
                        <p style="font-family:'Georgia',serif;font-style:italic;color:#B8860B;font-size:20px;margin:0 0 4px;">{{ $v->recipient_name }},</p>
                        <h2 style="font-family:'Georgia',serif;font-size:26px;font-weight:500;color:#000;margin:0 0 16px;">{{ $v->buyer_name ?: 'someone' }} sent you {{ $amount }} to spend.</h2>
                        @if ($v->message)
                            <p style="line-height:1.6;color:#666;margin:0 0 16px;font-style:italic;border-left:3px solid #C9A84C;padding-left:12px;">{{ $v->message }}</p>
                        @endif
                    @endif

                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:8px 0 24px;">
                        <tr><td style="background:#FDF8F3;border:1px solid #E8DCC4;padding:20px;text-align:center;">
                            <p style="font-size:10px;letter-spacing:.32em;text-transform:uppercase;color:#666;margin:0 0 8px;">Your code</p>
                            <p style="font-family:'Courier New',monospace;font-size:22px;letter-spacing:.08em;color:#000;margin:0;">{{ $v->code }}</p>
                        </td></tr>
                    </table>

                    @unless ($forBuyer)
                        <p style="margin:0 0 24px;">
                            <a href="{{ $redeemUrl }}" style="display:inline-block;background:#C9A84C;color:#ffffff;text-decoration:none;font-size:11px;letter-spacing:.25em;text-transform:uppercase;padding:14px 28px;">Add it to my account</a>
                        </p>
                    @endunless
                    <p style="font-size:13px;line-height:1.6;color:#666;margin:0;">
                        Sign in (or create a free account), open Store credit and enter the code. It becomes credit you can spend on anything at BLESSLUXE.
                        It doesn't expire. It can't be exchanged for cash or passed on once it's been added to an account.
                    </p>
                </td></tr>

                <tr><td style="background:#F5EDE3;padding:20px;text-align:center;">
                    <p style="font-size:10px;letter-spacing:.32em;text-transform:uppercase;color:#666;margin:0;">BLESSLUXE · Luxury Atelier</p>
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
