<?php

namespace App\Console\Commands\Newsletter;

use App\Enums\MessageStatus;
use App\Models\ContentVersion;
use App\Models\Message;
use App\Support\Settings;
use Illuminate\Console\Command;

class PruneVersions extends Command
{
    protected $signature = 'newsletter:prune-versions {--days= : Keep unnamed versions of sent messages for this many days}';

    protected $description = 'Delete old unnamed versions of messages that were sent (named versions and the one that was sent stay)';

    public const int DEFAULT_DAYS = 90;

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: Settings::get('versions.prune_days', self::DEFAULT_DAYS));

        if ($days < 1) {
            $this->components->info('Pruning of versions is switched off.');

            return self::SUCCESS;
        }

        $deleted = 0;

        Message::query()
            ->where('status', MessageStatus::Sent)
            ->where('sent_at', '<', now()->subDays($days))
            ->select('id')
            ->chunkById(200, function ($messages) use (&$deleted): void {
                $deleted += ContentVersion::query()
                    ->where('subject_type', 'message')
                    ->whereIn('subject_id', $messages->modelKeys())
                    ->whereNull('name')
                    ->where('is_sent', false)
                    ->delete();
            });

        $this->components->info("Deleted {$deleted} old versions.");

        return self::SUCCESS;
    }
}
