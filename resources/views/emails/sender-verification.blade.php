<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="background: #f8f9fa; border-radius: 8px; padding: 40px; text-align: center;">
        <h1 style="color: #1a1a1a; margin-bottom: 20px;">{{ __('Confirm this sender address') }}</h1>

        <p style="font-size: 16px; margin-bottom: 30px;">
            {{ __(':organisation would like to send its newsletters from :email. Confirm that this mailbox is yours.', ['organisation' => \App\Support\Organisation::name(), 'email' => $email]) }}
        </p>

        <a href="{{ $url }}"
           style="display: inline-block; background: #18181b; color: white; text-decoration: none; padding: 14px 32px; border-radius: 6px; font-weight: 600; font-size: 16px;">
            {{ __('Confirm the address') }}
        </a>

        <p style="font-size: 14px; color: #666; margin-top: 30px;">
            {{ __('The link works for three days. If you did not expect this email, ignore it: nothing will be sent from this address.') }}
        </p>
    </div>
</body>
</html>
