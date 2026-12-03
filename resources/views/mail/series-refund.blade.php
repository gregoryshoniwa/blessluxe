<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><title>Your money is back · BLESSLUXE</title></head>
<body style="margin:0;padding:0;background:#FDF8F3;font-family:'Helvetica Neue',Arial,sans-serif;color:#1a1a1a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#FDF8F3;padding:40px 0;">
        <tr><td align="center">
            <table role="presentation" width="560" cellspacing="0" cellpadding="0" style="background:#ffffff;border-top:3px solid #C9A84C;">
                <tr><td style="padding:48px 48px 0;text-align:center;">
                    <img src="{{ $message->embed(public_path('logo.png')) }}" alt="BLESSLUXE" height="72" style="height:72px;width:auto;display:inline-block;" />
                    <p style="font-size:10px;letter-spacing:.32em;text-transform:uppercase;color:#666;margin:14px 0 0;">{{ $code ? 'Your voucher' : 'Credit returned' }}</p>
                </td></tr>

                <tr><td style="padding:36px 48px 40px;">
                    <h2 style="font-family:'Georgia',serif;font-size:26px;font-weight:500;color:#000;margin:0 0 16px;">{{ $amount }} is yours to spend.</h2>
                    <p style="line-height:1.6;color:#444;margin:0 0 16px;">
                        The series <strong>{{ $seriesTitle }}</strong> {{ $reason }}, so nothing was ordered and what you paid on order
                        <span style="font-family:'Courier New',monospace;">{{ $orderNumber }}</span> has come back to you.
                    </p>

                    @if ($code)
                        <p style="line-height:1.6;color:#444;margin:0 0 12px;">It is on this voucher. Type the code at checkout to pay with it — no account needed, and whatever you don't use stays on it:</p>
                        <p style="font-family:'Courier New',monospace;font-size:24px;letter-spacing:.08em;background:#FDF8F3;border:1px solid #E8DCC8;padding:18px;text-align:center;margin:0 0 20px;">{{ $code }}</p>
                        <p style="line-height:1.6;color:#444;margin:0 0 24px;">It doesn't expire. Keep this email: the code is the voucher. If you create an account you can also <a href="{{ $creditUrl }}" style="color:#B8860B;">add it to your store credit</a>.</p>
                    @else
                        <p style="line-height:1.6;color:#444;margin:0 0 24px;">It is in your BLESSLUXE store credit now. Use it at checkout on another series or anything else in the shop — it doesn't expire.</p>
                    @endif

                    @if ($also)
                        <p style="line-height:1.6;color:#444;margin:0 0 6px;">Also returned, the way you paid it:</p>
                        <ul style="line-height:1.6;color:#444;margin:0 0 24px;padding-left:18px;">@foreach ($also as $line)<li>{{ $line }}</li>@endforeach</ul>
                    @endif

                    <p style="margin:0 0 24px;">
                        <a href="{{ $shopUrl }}" style="display:inline-block;background:#C9A84C;color:#ffffff;text-decoration:none;font-size:11px;letter-spacing:.25em;text-transform:uppercase;padding:14px 28px;">See what's open now</a>
                    </p>
                    <p style="font-size:13px;line-height:1.5;color:#666;margin:0;">
                        Questions? Reply to this email or write to <a href="mailto:info@blessluxe.com" style="color:#B8860B;">info@blessluxe.com</a>.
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
