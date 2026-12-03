<?php

namespace App\Console\Commands\Newsletter;

use App\Mail\ReportMail;
use App\Models\ReportSchedule;
use App\Services\Reports\OverviewReport;
use App\Services\Reports\ReportExporter;
use App\Support\Timezones;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Mail;

class SendScheduledReports extends Command
{
    protected $signature = 'newsletter:send-reports';

    protected $description = 'Email the overview report to the people who asked for it: weekly on Monday, monthly on the first day of the month';

    public function handle(OverviewReport $overview, ReportExporter $exporter): int
    {
        $zone = Timezones::organisation();
        $today = now()->setTimezone($zone);
        $sent = 0;

        foreach (ReportSchedule::query()->get() as $schedule) {
            $due = $schedule->frequency === 'weekly' ? $today->isMonday() : $today->day === 1;

            // Once a day at most, whatever the scheduler does.
            if (! $due || $schedule->last_sent_at?->setTimezone($zone)->isSameDay($today)) {
                continue;
            }

            $locale = App::getLocale();
            App::setLocale($schedule->locale);

            try {
                $report = $overview->build($schedule->days(), $zone);

                Mail::to($schedule->recipients)->locale($schedule->locale)->send(new ReportMail($report, $exporter->pdf('overview', $report, $zone)));
            } finally {
                App::setLocale($locale);
            }

            $schedule->update(['last_sent_at' => now()]);
            $sent++;
        }

        $this->components->info("Sent {$sent} reports.");

        return self::SUCCESS;
    }
}
