<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="background: #f8f9fa; border-radius: 8px; padding: 40px; text-align: center;">
        <h1 style="color: #1a1a1a; margin-bottom: 20px;">{{ __('Your sign-in code') }}</h1>

        <p style="font-size: 16px; margin-bottom: 24px;">
            {{ __('Enter this code to finish signing in to :organisation.', ['organisation' => \App\Support\Organisation::name()]) }}
        </p>

        <p style="font-family: 'SF Mono', Menlo, Consolas, monospace; font-size: 34px; font-weight: 700; letter-spacing: 8px; color: #18181b; margin: 0 0 24px 0;">{{ $code }}</p>

        <p style="font-size: 14px; color: #666; margin: 0;">
            {{ __('It works for :minutes minutes, in the browser that asked for it. If it was not you, change your password.', ['minutes' => $minutes]) }}
        </p>
    </div>
</body>
</html>
