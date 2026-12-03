<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>@yield('title') · {{ $organisation }}</title>
    <style>
        @page { margin: 16mm 14mm 18mm; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111827; font-family: "DejaVu Sans", Helvetica, Arial, sans-serif; font-size: 11px; line-height: 1.45; @unless ($printed) background: #f3f4f6; @endunless }
        .sheet { @unless ($printed) max-width: 820px; margin: 24px auto; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 36px 40px; @endunless }
        .brand { color: #6b7280; font-size: 10px; text-transform: uppercase; letter-spacing: 0.08em; }
        h1 { font-size: 22px; line-height: 1.2; margin: 4px 0 6px; }
        h2 { font-size: 13px; margin: 26px 0 8px; padding-bottom: 5px; border-bottom: 1px solid #e5e7eb; page-break-after: avoid; }
        .meta { color: #6b7280; margin: 0 0 2px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; padding: 5px 6px; border-bottom: 1px solid #f0f1f3; vertical-align: top; }
        th { color: #6b7280; font-weight: normal; font-size: 10px; text-transform: uppercase; letter-spacing: 0.04em; }
        td.n, th.n { text-align: right; white-space: nowrap; }
        .kpis { margin: 18px -5px 0; }
        .kpis td { border: 0; padding: 0 5px 10px; width: 25%; }
        .kpi { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; }
        .kpi .label { color: #6b7280; font-size: 10px; }
        .kpi .value { font-size: 20px; font-weight: bold; line-height: 1.25; }
        .kpi .note { color: #6b7280; font-size: 9px; white-space: nowrap; overflow: hidden; }
        .up { color: #15803d; } .down { color: #b91c1c; }
        img.chart { width: 100%; height: auto; display: block; }
        .cols { margin: 0 -8px; } .cols > tbody > tr > td { border: 0; width: 50%; padding: 0 8px; }
        .muted { color: #6b7280; } .small { font-size: 10px; }
        .url { word-break: break-all; }
        .footer { margin-top: 28px; padding-top: 8px; border-top: 1px solid #e5e7eb; color: #6b7280; font-size: 9px; }
        .bar { margin: 0 0 18px; text-align: right; }
        .bar a { display: inline-block; background: #111827; color: #ffffff; text-decoration: none; border-radius: 8px; padding: 8px 14px; font-size: 12px; }
        @media print { body { background: #ffffff; } .sheet { border: 0; margin: 0; padding: 0; max-width: none; } .bar { display: none; } }
    </style>
</head>
<body>
    <div class="sheet">
        @if (! $printed && $downloadUrl)
            <div class="bar"><a href="{{ $downloadUrl }}">{{ __('Download as PDF') }}</a></div>
        @endif

        <div class="brand">{{ $organisation }}</div>

        @yield('content')

        <div class="footer">
            {{ __('Written on :date. Times in :zone. Opens are counted when images are loaded: mail programs that load them on their own (or never) make the open rate an estimate; clicks are the firmer figure.', ['date' => $date(now()->toIso8601String()), 'zone' => $zone]) }}
        </div>
    </div>
</body>
</html>
