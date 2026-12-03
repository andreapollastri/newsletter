@extends('reports.layout')

@php
    use App\Services\Reports\ReportExporter;
    use App\Services\Reports\SvgChart;

    $summary = $report['summary'];
    $labels = ReportExporter::labels();
    $timeline = collect($report['timeline']);
    $busy = $timeline->sum('opens') + $timeline->sum('clicks') > 0;
@endphp

@section('title', $report['message']['subject'])

@section('content')
    <h1>{{ $report['message']['subject'] }}</h1>
    @if ($report['message']['preheader'])
        <p class="meta">{{ $report['message']['preheader'] }}</p>
    @endif
    <p class="meta">
        {{ $report['message']['campaign'] }} · {{ __('From') }} {{ $report['message']['sender'] }}
        @if ($report['message']['started_at'])
            · {{ __('Sending started') }} {{ $date($report['message']['started_at']) }}
        @endif
    </p>
    @if ($report['message']['audience'] !== [])
        <p class="meta">{{ __('Audience') }}: {{ implode(', ', $report['message']['audience']) }}</p>
    @endif
    @if ($report['message']['cancelled_at'])
        <p class="meta down">{{ __('Stopped before the end') }} · {{ $date($report['message']['cancelled_at']) }}</p>
    @endif

    <table class="kpis">
        <tr>
            <td><div class="kpi"><div class="label">{{ $labels['sent'] }}</div><div class="value">{{ $number($summary['sent']) }}</div><div class="note">{{ __(':count recipients', ['count' => $number($summary['recipients'])]) }}</div></div></td>
            <td><div class="kpi"><div class="label">{{ $labels['open_rate'] }}</div><div class="value">{{ $percent($summary['open_rate']) }}</div><div class="note">{{ __(':count people', ['count' => $number($summary['unique_opens'])]) }}</div></div></td>
            <td><div class="kpi"><div class="label">{{ $labels['click_rate'] }}</div><div class="value">{{ $percent($summary['click_rate']) }}</div><div class="note">{{ __(':count people', ['count' => $number($summary['unique_clicks'])]) }}</div></div></td>
            <td><div class="kpi"><div class="label">{{ $labels['bounce_rate'] }}</div><div class="value">{{ $percent($summary['bounce_rate']) }}</div><div class="note">{{ __(':count bounces', ['count' => $number($summary['bounces'])]) }}</div></div></td>
        </tr>
    </table>

    <h2>{{ __('From sent to clicked') }}</h2>
    <img class="chart" alt="" src="{{ SvgChart::bars(array_map(fn (array $step): array => [
        'label' => ['sent' => $labels['sent'], 'delivered' => $labels['delivered'], 'opened' => $labels['unique_opens'], 'clicked' => $labels['unique_clicks']][$step['key']],
        'value' => $step['value'],
        'note' => $number($step['value']).($summary['sent'] > 0 ? ' · '.$percent(round($step['value'] / $summary['sent'] * 100, 1)) : ''),
    ], $report['funnel'])) }}">
    @unless ($summary['delivery_reported'])
        <p class="muted small">{{ __('The mail provider does not report deliveries here: delivered is sent minus bounced.') }}</p>
    @endunless

    <table class="cols"><tbody><tr>
        <td>
            <h2>{{ __('Numbers') }}</h2>
            <table>
                @foreach (['unique_opens', 'total_opens', 'machine_opens', 'unique_clicks', 'total_clicks', 'click_to_open_rate'] as $key)
                    <tr><td>{{ $labels[$key] }}</td><td class="n">{{ str_ends_with($key, '_rate') ? $percent($summary[$key]) : $number($summary[$key]) }}</td></tr>
                @endforeach
            </table>
        </td>
        <td>
            <h2>{{ __('Problems') }}</h2>
            <table>
                @foreach (['hard_bounces', 'soft_bounces', 'complaints', 'unsubscribes', 'unsubscribe_rate', 'failed'] as $key)
                    <tr><td>{{ $labels[$key] }}</td><td class="n">{{ str_ends_with($key, '_rate') ? $percent($summary[$key]) : $number($summary[$key]) }}</td></tr>
                @endforeach
            </table>
        </td>
    </tr></tbody></table>

    @if ($busy)
        <h2>{{ __('First 48 hours') }}</h2>
        <img class="chart" alt="" src="{{ SvgChart::lines($timeline->map(fn (array $row): string => ($row['hour'] + 1).'h')->all(), [__('Opens') => $timeline->pluck('opens')->all(), __('Clicks') => $timeline->pluck('clicks')->all()]) }}">
    @endif

    @if ($report['links'] !== [])
        <h2>{{ __('Links') }}</h2>
        <table>
            <tr><th>{{ __('Link') }}</th><th class="n">{{ __('People') }}</th><th class="n">{{ __('Clicks') }}</th></tr>
            @foreach (array_slice($report['links'], 0, 20) as $link)
                <tr><td class="url">{{ $link['url'] }}</td><td class="n">{{ $number($link['unique']) }}</td><td class="n">{{ $number($link['total']) }}</td></tr>
            @endforeach
        </table>
    @endif

    @if ($report['clients'] !== [] || $report['devices'] !== [])
        <table class="cols"><tbody><tr>
            <td>
                <h2>{{ __('Mail programs') }}</h2>
                <img class="chart" alt="" src="{{ SvgChart::bars(array_map(fn (array $row): array => ['label' => $row['name'] ?? __('Not known'), 'value' => $row['count']], array_slice($report['clients'], 0, 8)), 340) }}">
            </td>
            <td>
                <h2>{{ __('Devices') }}</h2>
                <img class="chart" alt="" src="{{ SvgChart::bars(array_map(fn (array $row): array => ['label' => ReportExporter::device($row['name']), 'value' => $row['count']], $report['devices']), 340, SvgChart::COLOURS[1]) }}">
            </td>
        </tr></tbody></table>
    @endif

    @if ($report['domains'] !== [])
        <h2>{{ __('Domains') }}</h2>
        <table>
            <tr><th>{{ __('Domain') }}</th><th class="n">{{ __('Sent') }}</th><th class="n">{{ __('Opened') }}</th><th class="n">{{ __('Clicked') }}</th><th class="n">{{ __('Bounced') }}</th></tr>
            @foreach ($report['domains'] as $domain)
                <tr>
                    <td>{{ $domain['domain'] ?: __('Others') }}</td>
                    <td class="n">{{ $number($domain['sent']) }}</td>
                    <td class="n">{{ $number($domain['opened']) }} <span class="muted">· {{ $percent($domain['sent'] > 0 ? round($domain['opened'] / $domain['sent'] * 100, 1) : null) }}</span></td>
                    <td class="n">{{ $number($domain['clicked']) }}</td>
                    <td class="n">{{ $number($domain['bounced']) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($report['unsubscribe_reasons'] !== [])
        <h2>{{ __('Unsubscribe reasons') }}</h2>
        <table>
            @foreach ($report['unsubscribe_reasons'] as $reason)
                <tr><td>{{ ReportExporter::reason($reason['reason']) }}</td><td class="n">{{ $number($reason['count']) }}</td></tr>
            @endforeach
        </table>
    @endif
@endsection
