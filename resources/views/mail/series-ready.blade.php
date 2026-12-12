<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><title>Your series · BLESSLUXE</title></head>
<body style="margin:0;padding:0;background:#FDF8F3;font-family:'Helvetica Neue',Arial,sans-serif;color:#1a1a1a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#FDF8F3;padding:40px 0;">
        <tr><td align="center">
            <table role="presentation" width="560" cellspacing="0" cellpadding="0" style="background:#ffffff;border-top:3px solid #C9A84C;">
                <tr><td style="padding:48px 48px 0;text-align:center;">
                    <img src="{{ $message->embed(public_path('logo.png')) }}" alt="BLESSLUXE" height="72" style="height:72px;width:auto;display:inline-block;" />
                    <p style="font-size:10px;letter-spacing:.32em;text-transform:uppercase;color:#666;margin:14px 0 0;">Your series</p>
                </td></tr>

                <tr><td style="padding:36px 48px 40px;">
                    <p style="font-family:'Georgia',serif;font-style:italic;color:#B8860B;font-size:20px;margin:0 0 4px;">Hi {{ $firstName }},</p>
@if ($note)
                    <h2 style="font-family:'Georgia',serif;font-size:26px;font-weight:500;color:#000;margin:0 0 16px;">{{ $seriesTitle }}</h2>
                    <p style="line-height:1.6;color:#444;margin:0 0 24px;">{{ $note }}</p>
                    <p style="margin:0 0 24px;">
                        <a href="{{ $link }}" style="display:inline-block;background:#C9A84C;color:#ffffff;text-decoration:none;font-size:11px;letter-spacing:.25em;text-transform:uppercase;padding:14px 28px;">See what's open</a>
                    </p>
@else
                    <h2 style="font-family:'Georgia',serif;font-size:26px;font-weight:500;color:#000;margin:0 0 16px;">{{ $seriesTitle }} is confirmed.</h2>
                    <p style="line-height:1.6;color:#444;margin:0 0 16px;">
                        Every size has been taken and we have confirmed with the supplier that the run is available.
                        You are holding <strong>size {{ $sizes }}</strong> — it is time to pay for it.
                    </p>
                    <p style="line-height:1.6;color:#444;margin:0 0 24px;">
                        Please pay by <strong>{{ $deadline }}</strong> (Harare time). A size that isn't paid for by then is offered to someone else.
                    </p>
                    <p style="margin:0 0 24px;">
                        <a href="{{ $link }}" style="display:inline-block;background:#C9A84C;color:#ffffff;text-decoration:none;font-size:11px;letter-spacing:.25em;text-transform:uppercase;padding:14px 28px;">Pay for my size</a>
                    </p>
                    <p style="font-size:13px;line-height:1.5;color:#666;margin:0 0 12px;">
                        This link is yours — it opens your held size on any device. Please don't forward it.
                    </p>
@endif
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
