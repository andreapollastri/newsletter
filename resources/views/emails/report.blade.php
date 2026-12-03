@php
    use App\Services\Reports\ReportExporter;
    use Illuminate\Support\Number;

    $labels = ReportExporter::labels();
    $show = fn (string $key): string => $kpis[$key]['value'] === null ? '—' : Number::format($kpis[$key]['value'], str_ends_with($key, '_rate') ? 1 : 0, locale: app()->getLocale()).(str_ends_with($key, '_rate') ? '%' : '');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="background: #f8f9fa; border-radius: 8px; padding: 32px;">
        <h1 style="color: #1a1a1a; margin: 0 0 4px; font-size: 22px;">{{ __('Newsletter report') }}</h1>
        <p style="color: #666; margin: 0 0 24px;">{{ \App\Support\Organisation::name() }} · {{ __('Last :days days', ['days' => $days]) }}</p>

        <table style="width: 100%; border-collapse: collapse; margin-bottom: 24px;">
            @foreach (['emails_sent', 'open_rate', 'click_rate', 'bounce_rate', 'new_subscribers', 'unsubscribes'] as $key)
                <tr>
                    <td style="padding: 8px 0; border-bottom: 1px solid #e5e7eb; color: #555;">{{ $labels[$key] }}</td>
                    <td style="padding: 8px 0; border-bottom: 1px solid #e5e7eb; text-align: right; font-weight: 600;">{{ $show($key) }}</td>
                </tr>
            @endforeach
        </table>

        <p style="margin: 0 0 24px;">{{ __('The full report is attached as a PDF.') }}</p>

        <a href="{{ $url }}" style="display: inline-block; background: #18181b; color: white; text-decoration: none; padding: 12px 24px; border-radius: 6px; font-weight: 600;">{{ __('Open the report') }}</a>
    </div>
</body>
</html>
