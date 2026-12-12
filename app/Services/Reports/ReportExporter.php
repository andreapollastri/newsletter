<?php

namespace App\Services\Reports;

use App\Models\Subscriber;
use App\Support\Organisation;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;

/**
 * A report as a file: PDF to read and forward, XLSX with a sheet per table, CSV, or JSON. All four
 * are written from the same array the screen shows.
 */
class ReportExporter
{
    public const array FORMATS = ['pdf', 'xlsx', 'csv', 'json'];

    /**
     * @param  array<string, mixed>  $report
     */
    public function download(string $format, string $kind, array $report, string $zone): Response
    {
        $name = $this->fileName($kind, $report);

        return match ($format) {
            'pdf' => response($this->pdf($kind, $report, $zone), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"']),
            'xlsx' => response()->download($this->xlsx($kind, $report, $zone), $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(),
            'csv' => response($this->csv($kind, $report, $zone), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.csv"']),
            default => response()->json($report, 200, ['Content-Disposition' => 'attachment; filename="'.$name.'.json"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function pdf(string $kind, array $report, string $zone): string
    {
        $directory = storage_path('app/dompdf');
        File::ensureDirectoryExists($directory);

        $options = new Options;
        $options->setFontCache($directory);
        $options->setTempDir(sys_get_temp_dir());
        $options->setChroot([$directory]);
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setDpi(96);

        $pdf = new Dompdf($options);
        $pdf->setPaper('a4');
        $pdf->loadHtml($this->html($kind, $report, $zone, printed: true), 'UTF-8');
        $pdf->render();

        return (string) $pdf->output();
    }

    /**
     * The report as a page: what the PDF prints and what a shared link shows.
     *
     * @param  array<string, mixed>  $report
     */
    public function html(string $kind, array $report, string $zone, bool $printed = false, ?string $downloadUrl = null): string
    {
        return view("reports.{$kind}", [
            'report' => $report,
            'zone' => $zone,
            'printed' => $printed,
            'downloadUrl' => $downloadUrl,
            'organisation' => Organisation::name(),
            'date' => fn (?string $iso, string $format = 'LLL'): string => $iso === null ? '—' : Carbon::parse($iso)->setTimezone($zone)->locale(app()->getLocale())->isoFormat($format),
            'number' => fn (int|float|null $value, int $decimals = 0): string => $value === null ? '—' : Number::format($value, $decimals, locale: app()->getLocale()),
            'percent' => fn (?float $value): string => $value === null ? '—' : Number::format($value, 1, locale: app()->getLocale()).'%',
        ])->render();
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, array{columns: list<string>, rows: list<list<mixed>>}>
     */
    public function tables(string $kind, array $report, string $zone): array
    {
        $at = fn (?string $iso): string => $iso === null ? '' : Carbon::parse($iso)->setTimezone($zone)->format('Y-m-d H:i');
        $labels = self::labels();

        if ($kind === 'message') {
            $summary = $report['summary'];

            return [
                __('Summary') => ['columns' => [__('Measure'), __('Value')], 'rows' => [
                    [__('Subject'), $report['message']['subject']],
                    [__('Campaign'), $report['message']['campaign']],
                    [__('Sender'), $report['message']['sender']],
                    [__('Sending started'), $at($report['message']['started_at'])],
                    ...array_map(fn (string $key): array => [$labels[$key] ?? $key, $summary[$key]], ['recipients', 'sent', 'failed', 'pending', 'delivered', 'unique_opens', 'total_opens', 'machine_opens', 'unique_clicks', 'total_clicks', 'bounces', 'hard_bounces', 'soft_bounces', 'complaints', 'unsubscribes', 'open_rate', 'click_rate', 'click_to_open_rate', 'bounce_rate', 'unsubscribe_rate']),
                ]],
                __('First 48 hours') => ['columns' => [__('Hour'), __('Opens'), __('Clicks')], 'rows' => array_map(fn (array $row): array => [$row['hour'] + 1, $row['opens'], $row['clicks']], $report['timeline'])],
                __('Links') => ['columns' => [__('Link'), __('People'), __('Clicks')], 'rows' => array_map(fn (array $row): array => [$row['url'], $row['unique'], $row['total']], $report['links'])],
                __('Mail programs') => ['columns' => [__('Program'), __('Opens')], 'rows' => array_map(fn (array $row): array => [$row['name'] ?? __('Not known'), $row['count']], $report['clients'])],
                __('Devices') => ['columns' => [__('Device'), __('Opens')], 'rows' => array_map(fn (array $row): array => [self::device($row['name']), $row['count']], $report['devices'])],
                __('Domains') => ['columns' => [__('Domain'), __('Sent'), __('Opened'), __('Clicked'), __('Bounced')], 'rows' => array_map(fn (array $row): array => [$row['domain'] ?: __('Others'), $row['sent'], $row['opened'], $row['clicked'], $row['bounced']], $report['domains'])],
                __('Unsubscribe reasons') => ['columns' => [__('Reason'), __('People')], 'rows' => array_map(fn (array $row): array => [self::reason($row['reason']), $row['count']], $report['unsubscribe_reasons'])],
            ];
        }

        return [
            __('Summary') => ['columns' => [__('Measure'), __('This period'), __('Previous period')], 'rows' => array_map(
                fn (string $key, array $kpi): array => [$labels[$key] ?? $key, $kpi['value'], $kpi['previous']],
                array_keys($report['kpis']),
                $report['kpis'],
            )],
            __('Over time') => ['columns' => [__('Date'), __('Sent'), __('Opens'), __('Clicks')], 'rows' => array_map(fn (array $row): array => [$row['date'], $row['sent'], $row['opens'], $row['clicks']], $report['series'])],
            __('List growth') => ['columns' => [__('Date'), __('Gained'), __('Lost'), __('Subscribers')], 'rows' => array_map(fn (array $row): array => [$row['date'], $row['gained'], $row['lost'], $row['total']], $report['growth'])],
            __('Sources') => ['columns' => [__('Source'), __('People')], 'rows' => array_map(fn (array $row): array => [self::source($row['source']), $row['count']], $report['sources'])],
            __('Engagement') => ['columns' => [__('Group'), __('People')], 'rows' => array_map(fn (string $key, int $count): array => [self::cohort($key), $count], array_keys($report['cohorts']), $report['cohorts'])],
            __('Best time') => ['columns' => [__('Day'), ...array_map(fn (int $hour): string => sprintf('%02d', $hour), range(0, 23))], 'rows' => array_map(fn (int $day, array $hours): array => [self::weekdays()[$day], ...$hours], array_keys($report['heatmap']), $report['heatmap'])],
            __('Messages') => ['columns' => [__('Subject'), __('Campaign'), __('Sent'), __('Emails'), __('Open rate'), __('Click rate'), __('Bounces')], 'rows' => array_map(fn (array $row): array => [$row['subject'], $row['campaign'], $at($row['sent_at']), $row['sent'], $row['open_rate'], $row['click_rate'], $row['bounces']], $report['messages'])],
            __('Campaigns') => ['columns' => [__('Campaign'), __('Messages'), __('Emails'), __('Open rate'), __('Click rate'), __('Bounce rate'), __('Unsubscribe rate')], 'rows' => array_map(fn (array $row): array => [$row['name'], $row['messages_sent'], $row['emails_sent'], $row['open_rate'], $row['click_rate'], $row['bounce_rate'], $row['unsubscribe_rate']], $report['campaigns'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'recipients' => __('Recipients'),
            'sent' => __('Sent'),
            'failed' => __('Not sent'),
            'pending' => __('Still to send'),
            'delivered' => __('Delivered'),
            'unique_opens' => __('People who opened'),
            'total_opens' => __('Opens in total'),
            'machine_opens' => __('Opens by machines (not counted)'),
            'unique_clicks' => __('People who clicked'),
            'total_clicks' => __('Clicks in total'),
            'bounces' => __('Bounces'),
            'hard_bounces' => __('Permanent bounces'),
            'soft_bounces' => __('Temporary bounces'),
            'complaints' => __('Spam complaints'),
            'unsubscribes' => __('Unsubscribes'),
            'open_rate' => __('Open rate'),
            'click_rate' => __('Click rate'),
            'click_to_open_rate' => __('Clicks among those who opened'),
            'bounce_rate' => __('Bounce rate'),
            'unsubscribe_rate' => __('Unsubscribe rate'),
            'messages_sent' => __('Messages sent'),
            'emails_sent' => __('Emails sent'),
            'new_subscribers' => __('New subscribers'),
        ];
    }

    /**
     * @return list<string>
     */
    public static function weekdays(): array
    {
        return array_map(fn (int $day): string => Carbon::create(2024, 1, $day)->locale(app()->getLocale())->isoFormat('ddd'), range(1, 7));
    }

    public static function device(?string $device): string
    {
        return match ($device) {
            'desktop' => __('Computer'),
            'mobile' => __('Phone'),
            'tablet' => __('Tablet'),
            default => __('Not known'),
        };
    }

    public static function reason(?string $reason): string
    {
        return match (true) {
            $reason === null => __('No reason given'),
            $reason === 'complaint' => __('Marked as spam'),
            $reason === 'inactive' => __('Inactive for too long'),
            default => Subscriber::unsubscribeReasons()[$reason] ?? $reason,
        };
    }

    public static function source(string $source): string
    {
        return match ($source) {
            'form' => __('Public form'),
            'admin' => __('Added by the organisation'),
            'import' => __('Import'),
            'api' => __('API'),
            'legacy' => __('Before version 3'),
            default => $source,
        };
    }

    public static function cohort(string $cohort): string
    {
        return match ($cohort) {
            'active' => __('Active: opened or clicked in the last 90 days'),
            'at_risk' => __('At risk: last opened or clicked 3 to 6 months ago'),
            'inactive' => __('Inactive: nothing for 6 months or more'),
            'new' => __('New: joined in the last 30 days, nothing yet'),
            default => __('Never sent anything'),
        };
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function csv(string $kind, array $report, string $zone): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");

        foreach ($this->tables($kind, $report, $zone) as $title => $table) {
            fputcsv($out, [self::safe($title)]);
            fputcsv($out, array_map(self::safe(...), $table['columns']));

            foreach ($table['rows'] as $row) {
                fputcsv($out, array_map(self::safe(...), $row));
            }

            fputcsv($out, []);
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function xlsx(string $kind, array $report, string $zone): string
    {
        $path = tempnam(sys_get_temp_dir(), 'report').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $heading = (new Style)->withFontBold(true);
        $first = true;

        foreach ($this->tables($kind, $report, $zone) as $title => $table) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName(mb_substr(preg_replace('/[\\\\\/?*:\[\]]/', ' ', $title) ?? $title, 0, 31));
            $sheet->setColumnWidth(42, 1);
            $first = false;

            $writer->addRow(Row::fromValuesWithStyle($table['columns'], $heading));

            foreach ($table['rows'] as $row) {
                $writer->addRow(Row::fromValues(array_map(fn (mixed $cell): mixed => is_string($cell) ? self::safe($cell) : $cell, $row)));
            }
        }

        $writer->close();

        return $path;
    }

    /** A cell a spreadsheet would run as a formula is made plain text. */
    private static function safe(mixed $cell): mixed
    {
        return is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function fileName(string $kind, array $report): string
    {
        $slug = $kind === 'message'
            ? Str::slug(mb_substr((string) $report['message']['subject'], 0, 60)) ?: 'message'
            : 'overview-'.$report['period']['days'].'d';

        return 'report-'.$slug.'-'.now()->format('Ymd');
    }
}
