<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Emergency Access - {{ config('app.name') }}</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f4f6f8; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
        .wrapper { max-width: 600px; margin: 40px auto; background: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }
        .header { background-color: #111111; padding: 32px 40px; text-align: center; }
        .header h1 { color: #f5c400; margin: 0; font-size: 22px; font-weight: 700; letter-spacing: 0.5px; }
        .body { padding: 40px; color: #333333; }
        .body h2 { margin-top: 0; font-size: 20px; color: #111111; }
        .body p { line-height: 1.6; color: #555555; }
        .btn-wrapper { text-align: center; margin: 32px 0; }
        .btn { display: inline-block; padding: 14px 32px; background-color: #111111; color: #f5c400 !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 15px; }
        .note { background: #fff8e1; border-left: 4px solid #f9a825; padding: 12px 16px; border-radius: 0 4px 4px 0; font-size: 13px; color: #666666; }
        .footer { background-color: #f4f6f8; padding: 20px 40px; text-align: center; font-size: 12px; color: #999999; }
        .url-fallback { word-break: break-all; font-size: 12px; color: #888888; }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="header">
            <h1>{{ config('app.name') }}</h1>
        </div>

        <div class="body">
            <h2>Emergency access request</h2>
            <p>
                Someone used the "Locked out?" page of {{ config('app.url') }} at {{ now()->format('M d, Y h:i A') }}.
                The button below sets a new password for the IT recovery account <strong>{{ $account }}</strong>.
            </p>

            <div class="btn-wrapper">
                <a href="{{ $resetUrl }}" class="btn">Restore access</a>
            </div>

            <div class="note">
                <strong>Security notice:</strong> this link works once and expires in <strong>{{ $minutes }} minutes</strong>.
                If nobody is locked out, ignore this email; nothing changes until the link is used.
            </div>

            <p style="font-size:13px;">If the button does not work, copy this URL into your browser:</p>
            <p class="url-fallback">{{ $resetUrl }}</p>
        </div>

        <div class="footer">
            &copy; {{ date('Y') }} {{ config('app.name') }}
        </div>
    </div>
</body>
</html>
