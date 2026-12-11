<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f1ec;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
<span style="display:none;max-height:0;overflow:hidden;">{{ $paragraphs[0] ?? '' }}</span>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f1ec;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;">
    <tr>
        <td style="background:{{ $brand->color }};padding:20px 28px;color:{{ $brand->onColor }};">
            @if ($logo)
                <img src="{{ $message->embedData($logo, 'logo.png', 'image/png') }}" alt="{{ $brand->name }}" height="40" style="display:block;height:40px;max-width:200px;border:0;">
            @else
                <span style="font-size:20px;font-weight:bold;letter-spacing:0.3px;">{{ $brand->name }}</span>
            @endif
        </td>
    </tr>
    <tr>
        <td style="padding:28px 28px 8px 28px;">
            <h1 style="margin:0 0 16px 0;font-size:22px;line-height:1.3;color:#111827;">{{ $title }}</h1>
            @foreach ($paragraphs as $paragraph)
                <p style="margin:0 0 14px 0;font-size:16px;line-height:1.55;">{{ $paragraph }}</p>
            @endforeach
            @if ($action)
                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:24px 0;">
                    <tr><td style="background:{{ $brand->color }};border-radius:10px;">
                        <a href="{{ $action['url'] }}" style="display:inline-block;padding:13px 22px;color:{{ $brand->onColor }};font-weight:bold;font-size:16px;text-decoration:none;">{{ $action['label'] }}</a>
                    </td></tr>
                </table>
                <p style="margin:0 0 14px 0;font-size:13px;line-height:1.5;color:#6b7280;">Se o botão não funcionar, copie este endereço no navegador:<br><span style="word-break:break-all;">{{ $action['url'] }}</span></p>
            @endif
            @if ($note)
                <p style="margin:0 0 14px 0;font-size:14px;line-height:1.5;color:#6b7280;">{{ $note }}</p>
            @endif
        </td>
    </tr>
    <tr>
        <td style="padding:16px 28px 24px 28px;border-top:1px solid #eee7dc;font-size:12px;line-height:1.5;color:#9ca3af;">
            @if (! $brand->platform)
                {{ $brand->name }} usa o BarberVix.<br>
            @endif
            BarberVix · Vixforge Softwares. Este é um e-mail automático; não é preciso responder.
        </td>
    </tr>
</table>
</td></tr>
</table>
</body>
</html>
