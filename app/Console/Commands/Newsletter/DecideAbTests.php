<?php

namespace App\Console\Commands\Newsletter;

use App\Audit\Audit;
use App\Notifications\SystemNotification;
use App\Services\AbTest;
use Illuminate\Console\Command;

class DecideAbTests extends Command
{
    protected $signature = 'newsletter:decide-ab-tests';

    protected $description = 'Close the A/B tests whose time is up and send the winning subject to the rest of each audience';

    public function handle(AbTest $tests): int
    {
        foreach ($tests->due() as $message) {
            $queued = $tests->decide($message);
            $winner = $message->refresh()->ab_test['winner'];

            Audit::action('messages.ab-test-decided', $message, ['winner' => $winner, 'by' => 'schedule', 'queued' => $queued]);
            SystemNotification::toEveryone('A/B test finished', 'Subject :variant of ":subject" won and is going to the other :count recipients.', ['variant' => $winner, 'subject' => $message->variantSubject($winner), 'count' => $queued], 'success', route('messages.show', $message, false));

            $this->components->info("Message {$message->id}: variant {$winner} goes to {$queued} more recipients.");
        }

        return self::SUCCESS;
    }
}
