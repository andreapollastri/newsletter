<?php

namespace App\Console\Commands;

use App\Jobs\ProcessMailboxBounces;
use App\Models\MailProvider;
use Illuminate\Console\Command;

class ProcessBounces extends Command
{
    /**
     * @var string
     */
    protected $signature = 'newsletter:process-bounces';

    /**
     * @var string
     */
    protected $description = 'Read the bounce mailboxes (IMAP or POP3) of the mail providers, and the one of the environment (NEWSLETTER_IMAP_*)';

    public function handle(): int
    {
        $providers = MailProvider::query()->where('bounces', MailProvider::BOUNCES_MAILBOX)->pluck('name', 'id');

        foreach ($providers as $id => $name) {
            ProcessMailboxBounces::dispatch($id);
            $this->line("Reading the bounce mailbox of {$name}.");
        }

        if (config('newsletter.imap.enabled')) {
            ProcessMailboxBounces::dispatch();
            $this->line('Reading the bounce mailbox of the environment (NEWSLETTER_IMAP_*).');
        }

        if ($providers->isEmpty() && ! config('newsletter.imap.enabled')) {
            $this->components->info('No bounce mailbox to read: set one on a provider in Administration → Mail providers.');
        }

        return self::SUCCESS;
    }
}
