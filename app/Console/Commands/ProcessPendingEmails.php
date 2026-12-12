<?php

namespace App\Console\Commands;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\MessageSend;
use Illuminate\Console\Command;

class ProcessPendingEmails extends Command
{
    /**
     * @var string
     */
    protected $signature = 'newsletter:process-pending
        {--force : Queue every pending send again now, also those that still count as on their way}';

    /**
     * @var string
     */
    protected $description = 'Queue again the pending sends that have no job on its way, and complete the messages that are finished';

    public function handle(): int
    {
        $pendingSends = MessageSend::query()->whereNull('sent_at')->whereNull('failed_at')->count();

        // A message can be left "sending" with nothing pending: the job brings it to its end.
        if ($pendingSends === 0 && ! Message::query()->where('status', MessageStatus::Sending)->exists()) {
            $this->components->info('No pending emails.');

            return self::SUCCESS;
        }

        $force = (bool) $this->option('force');

        \App\Jobs\ProcessPendingEmails::dispatch($force, $force);

        $this->components->info($force
            ? "{$pendingSends} pending emails: all of them are being queued again."
            : "{$pendingSends} pending emails: those without a job are queued again when it is time (at once if they were waiting for a provider, otherwise once an hour; --force does it now).");

        return self::SUCCESS;
    }
}
