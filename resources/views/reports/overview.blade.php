@extends('reports.layout')

@php
    use App\Services\Reports\ReportExporter;
    use App\Services\Reports\SvgChart;

    $labels = ReportExporter::labels();
    $kpis = $report['kpis'];
    $series = collect($report['series']);
    $growth = collect($report['growth']);
    $short = fn (string $day): string => \Illuminate\Support\Carbon::parse($day)->locale(app()->getLocale())->isoFormat('D MMM');

    $change = function (string $key) use ($kpis, $percent, $number): string {
        ['value' => $value, 'previous' => $previous] = $kpis[$key];

        if ($value === null || $previous === null) {
            return '';
        }

        $rate = str_ends_with($key, '_rate');
        $difference = $value - $previous;
        $lowerIsBetter = in_array($key, ['bounce_rate', 'unsubscribe_rate', 'unsubscribes'], true);
        $class = $difference == 0 ? 'muted' : (($difference > 0) !== $lowerIsBetter ? 'up' : 'down');
        $text = ($difference > 0 ? '+' : '').($rate ? $number($difference, 1).' '.__('points') : ($previous > 0 ? $number($difference / $previous * 100, 0).'%' : $number($difference)));

        return '<span class="'.$class.'">'.e($text).'</span> '.e(__('vs the period before'));
    };

    $kpi = fn (string $key): string => str_ends_with($key, '_rate') ? $percent($kpis[$key]['value']) : $number($kpis[$key]['value']);
@endphp

@section('title', __('Newsletter report'))

@section('content')
    <h1>{{ __('Newsletter report') }}</h1>
    <p class="meta">
        {{ __('Last :days days', ['days' => $report['period']['days']]) }} · {{ $date($report['period']['from'], 'LL') }} – {{ $date($report['period']['to'], 'LL') }}
        @if ($report['period']['campaign'])
            · {{ $report['period']['campaign'] }}
        @endif
    </p>

    <table class="kpis">
        @foreach (array_chunk(['emails_sent', 'open_rate', 'click_rate', 'bounce_rate', 'messages_sent', 'new_subscribers', 'unsubscribes', 'unsubscribe_rate'], 4) as $row)
            <tr>
                @foreach ($row as $key)
                    <td><div class="kpi"><div class="label">{{ $labels[$key] }}</div><div class="value">{{ $kpi($key) }}</div><div class="note">{!! $change($key) ?: '&nbsp;' !!}</div></div></td>
                @endforeach
            </tr>
        @endforeach
    </table>

    @if ($series->sum('sent') > 0)
        <h2>{{ __('Over time') }}</h2>
        <img class="chart" alt="" src="{{ SvgChart::lines($series->map(fn (array $row): string => $short($row['date']))->all(), [__('Sent') => $series->pluck('sent')->all(), __('Opens') => $series->pluck('opens')->all(), __('Clicks') => $series->pluck('clicks')->all()]) }}">
    @endif

    <h2>{{ __('List growth') }}</h2>
    <img class="chart" alt="" src="{{ SvgChart::lines($growth->map(fn (array $row): string => $short($row['date']))->all(), [__('Subscribers') => $growth->pluck('total')->all()], 720, 200) }}">
    <p class="muted small">{{ __(':gained gained, :lost lost in the period.', ['gained' => $number($growth->sum('gained')), 'lost' => $number($growth->sum('lost'))]) }}</p>

    <table class="cols"><tbody><tr>
        <td>
            <h2>{{ __('Engagement') }}</h2>
            <table>
                @foreach ($report['cohorts'] as $cohort => $count)
                    <tr><td>{{ ReportExporter::cohort($cohort) }}</td><td class="n">{{ $number($count) }}</td></tr>
                @endforeach
            </table>
        </td>
        <td>
            <h2>{{ __('Sources') }}</h2>
            @if ($report['sources'] === [])
                <p class="muted">{{ __('Nobody joined in the period.') }}</p>
            @else
                <table>
                    @foreach ($report['sources'] as $source)
                        <tr><td>{{ ReportExporter::source($source['source']) }}</td><td class="n">{{ $number($source['count']) }}</td></tr>
                    @endforeach
                </table>
            @endif
        </td>
    </tr></tbody></table>

    @if (collect($report['heatmap'])->flatten()->sum() > 0)
        <h2>{{ __('Best time') }}</h2>
        <img class="chart" alt="" src="{{ SvgChart::heatmap($report['heatmap'], ReportExporter::weekdays()) }}">
        <p class="muted small">{{ __('When people opened, by weekday and hour (:zone). Darker means more.', ['zone' => $zone]) }}</p>
    @endif

    @if ($report['messages'] !== [])
        <h2>{{ __('Messages') }}</h2>
        <table>
            <tr><th>{{ __('Subject') }}</th><th>{{ __('Sent') }}</th><th class="n">{{ __('Emails') }}</th><th class="n">{{ __('Open rate') }}</th><th class="n">{{ __('Click rate') }}</th><th class="n">{{ __('Bounces') }}</th></tr>
            @foreach (array_slice($report['messages'], 0, 25) as $message)
                <tr>
                    <td>{{ $message['subject'] }}<br><span class="muted small">{{ $message['campaign'] }}</span></td>
                    <td>{{ $date($message['sent_at'], 'll') }}</td>
                    <td class="n">{{ $number($message['sent']) }}</td>
                    <td class="n">{{ $percent($message['open_rate']) }}</td>
                    <td class="n">{{ $percent($message['click_rate']) }}</td>
                    <td class="n">{{ $number($message['bounces']) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if (count($report['campaigns']) > 1)
        <h2>{{ __('Campaigns') }}</h2>
        <table>
            <tr><th>{{ __('Campaign') }}</th><th class="n">{{ __('Messages') }}</th><th class="n">{{ __('Emails') }}</th><th class="n">{{ __('Open rate') }}</th><th class="n">{{ __('Click rate') }}</th><th class="n">{{ __('Bounce rate') }}</th></tr>
            @foreach ($report['campaigns'] as $campaign)
                <tr>
                    <td>{{ $campaign['name'] }}</td>
                    <td class="n">{{ $number($campaign['messages_sent']) }}</td>
                    <td class="n">{{ $number($campaign['emails_sent']) }}</td>
                    <td class="n">{{ $percent($campaign['open_rate']) }}</td>
                    <td class="n">{{ $percent($campaign['click_rate']) }}</td>
                    <td class="n">{{ $percent($campaign['bounce_rate']) }}</td>
                </tr>
            @endforeach
        </table>
    @endif
@endsection
