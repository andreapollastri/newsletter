<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="background: #f8f9fa; border-radius: 8px; padding: 40px; text-align: center;">
        <h1 style="color: #1a1a1a; margin-bottom: 20px;">{{ __('It works') }}</h1>

        <p style="font-size: 16px; margin-bottom: 0;">
            {{ __(':provider took this email on :date: newsletters can leave through it.', ['provider' => $provider, 'date' => $at->toDayDateTimeString()]) }}
        </p>
    </div>
</body>
</html>
