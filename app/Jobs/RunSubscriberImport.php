<?php

namespace App\Jobs;

use App\Audit\Audit;
use App\Models\DataTransfer;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\SubscriberImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\App;
use Throwable;

class RunSubscriberImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public int $transferId) {}

    public function handle(SubscriberImporter $importer): void
    {
        $transfer = DataTransfer::query()->find($this->transferId);

        if ($transfer === null || $transfer->status !== DataTransfer::QUEUED) {
            return;
        }

        $transfer->update(['status' => DataTransfer::RUNNING, 'started_at' => now(), 'processed_rows' => 0]);

        // The file of the rows left out is written for whoever started the import, in their language.
        if ($transfer->creator instanceof User) {
            App::setLocale($transfer->creator->preferredLocale());
        }

        try {
            $report = $importer->run($transfer, trial: false);
            $transfer->update(['status' => DataTransfer::DONE, 'report' => $report, 'finished_at' => now(), 'processed_rows' => $transfer->total_rows]);

            Audit::action('subscribers.imported', null, ['import' => $transfer->id, 'file' => $transfer->original_name] + array_intersect_key($report, array_flip(['created', 'updated', 'left_out_total'])), $transfer->creator);
            $this->tell($transfer, 'success', fn (string $locale): array => [
                __('Import finished', [], $locale),
                __(':created added, :updated updated, :left left out.', ['created' => $report['created'], 'updated' => $report['updated'], 'left' => $report['left_out_total']], $locale),
            ]);
        } catch (Throwable $e) {
            $transfer->update(['status' => DataTransfer::FAILED, 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
            $this->tell($transfer, 'warning', fn (string $locale): array => [
                __('Import stopped', [], $locale),
                __('The import of ":file" stopped: what was added before the error stays.', ['file' => $transfer->original_name], $locale),
            ]);

            throw $e;
        }
    }

    /**
     * Tells whoever started the import, in their language.
     *
     * @param  callable(string): array{string, string}  $texts
     */
    private function tell(DataTransfer $transfer, string $status, callable $texts): void
    {
        if ($transfer->creator instanceof User) {
            [$title, $body] = $texts($transfer->creator->preferredLocale());

            $transfer->creator->notify(new SystemNotification($title, $body, $status, route('imports.show', $transfer, false)));
        }
    }
}
