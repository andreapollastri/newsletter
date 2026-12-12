<?php

namespace App\Jobs;

use App\Models\MailProvider;
use App\Services\BounceMailboxReader;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads one bounce mailbox: the one of a provider of Administration → Mail providers, or — without a provider —
 * the one described in the environment (NEWSLETTER_IMAP_*). One read of a mailbox at a time.
 */
class ProcessMailboxBounces implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** A read stops by itself well before this (BounceMailboxReader::SECONDS); kept under the queue's retry_after. */
    public int $timeout = 85;

    public int $uniqueFor = 900;

    public function __construct(public ?int $providerId = null) {}

    public function uniqueId(): string
    {
        return 'mailbox-bounces:'.($this->providerId ?? 'environment');
    }

    public function handle(BounceMailboxReader $reader): void
    {
        if ($this->providerId === null) {
            $this->readEnvironment($reader);

            return;
        }

        $provider = MailProvider::query()->find($this->providerId);

        if ($provider === null || $provider->bounces !== MailProvider::BOUNCES_MAILBOX) {
            return;
        }

        try {
            $result = $reader->readProvider($provider);
        } catch (Throwable $exception) {
            // Kept on the provider and shown on the settings page; the next run tries again.
            Log::warning('The bounce mailbox of a mail provider could not be read.', ['provider' => $provider->name, 'error' => $exception->getMessage()]);

            return;
        }

        if ($result['bounces'] > 0) {
            Log::info('Bounces read from the mailbox of a mail provider.', ['provider' => $provider->name] + $result);
        }
    }

    private function readEnvironment(BounceMailboxReader $reader): void
    {
        $config = (array) config('newsletter.imap');

        if (! ($config['enabled'] ?? false) || blank($config['host'] ?? null) || blank($config['username'] ?? null) || blank($config['password'] ?? null)) {
            return;
        }

        try {
            $reader->readEnvironment();
        } catch (Throwable $exception) {
            Log::error('Bounce mailbox processing failed: '.$exception->getMessage());
        }
    }
}
