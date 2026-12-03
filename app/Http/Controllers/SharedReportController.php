<?php

namespace App\Http\Controllers;

use App\Models\ReportShare;
use App\Services\Reports\MessageReport;
use App\Services\Reports\OverviewReport;
use App\Services\Reports\ReportExporter;
use App\Support\Timezones;
use Illuminate\Http\Response;

/**
 * A report read through a shared link, without an account. It shows totals only — never who
 * received, opened or clicked — and stops working when the link expires or is revoked.
 */
class SharedReportController extends Controller
{
    public function __construct(private readonly ReportExporter $exporter) {}

    public function show(string $token): Response
    {
        $share = $this->share($token);
        $share->forceFill(['views' => $share->views + 1, 'last_viewed_at' => now()])->save();

        return response($this->exporter->html($share->kind, $this->report($share), Timezones::organisation(), downloadUrl: route('reports.shared.pdf', $token)))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('X-Robots-Tag', 'noindex')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store');
    }

    public function pdf(string $token): Response
    {
        $share = $this->share($token);

        return response($this->exporter->pdf($share->kind, $this->report($share), Timezones::organisation()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="report.pdf"',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function share(string $token): ReportShare
    {
        $share = ReportShare::findByToken($token);

        // The same answer for a link that never existed, has expired or was revoked.
        abort_if($share === null || ! $share->isUsable() || ($share->kind === ReportShare::MESSAGE && $share->message === null), 404);

        return $share;
    }

    /**
     * @return array<string, mixed>
     */
    private function report(ReportShare $share): array
    {
        return $share->kind === ReportShare::MESSAGE
            ? app(MessageReport::class)->build($share->message)
            : app(OverviewReport::class)->build((int) $share->days, Timezones::organisation(), $share->campaign_id);
    }
}
