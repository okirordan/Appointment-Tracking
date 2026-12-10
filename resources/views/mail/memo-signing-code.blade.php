<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading ?? 'Your code to sign a memo' }}</title>
</head>
<body style="margin:0;background:#f4f7f5;color:#17221c;font-family:Arial,Helvetica,sans-serif;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f7f5;padding:28px 12px;">
    <tr><td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;background:#ffffff;border:1px solid #dce4df;border-radius:14px;overflow:hidden;">
            <tr><td style="padding:20px 28px;background:#075c37;color:#ffffff;">
                <div style="font-size:11px;letter-spacing:.1em;text-transform:uppercase;opacity:.82;">{{ config('ats.ministry_short_name') }}</div>
                <div style="margin-top:5px;font-size:18px;font-weight:700;">ATS</div>
            </td></tr>
            <tr><td style="padding:30px 28px;">
                <h1 style="margin:0;font-size:21px;line-height:1.35;color:#17221c;">{{ $heading ?? 'Your code to sign a memo' }}</h1>
                <p style="margin:18px 0 0;font-size:32px;font-weight:700;letter-spacing:.2em;color:#17221c;">{{ $code }}</p>
                <p style="margin:18px 0 0;color:#536159;font-size:14px;line-height:1.65;">{{ $purpose ?? 'Enter this code in e-Memo to sign and submit your memo.' }} It works once and expires in {{ $minutes }} minutes.</p>
                <p style="margin:14px 0 0;color:#536159;font-size:14px;line-height:1.65;">Never share this code. If you did not ask for it, change your ATS password and tell your system administrator.</p>
            </td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
