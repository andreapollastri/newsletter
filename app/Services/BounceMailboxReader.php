<?php

namespace App\Services;

use App\Enums\SubscriberStatus;
use App\Models\MailProvider;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Services\Mailboxes\ImapMailbox;
use App\Services\Mailboxes\Mailbox;
use App\Services\Mailboxes\MailboxMessage;
use App\Services\Mailboxes\Pop3Mailbox;
use App\Support\Settings;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the mailbox where a provider's bounces arrive and records what concerns our emails: bounces
 * and complaints. Everything else — a reply, an out-of-office, a bounce of somebody else's email —
 * is left exactly as it was, unread if it was unread.
 *
 * Only what arrived since the previous read is looked at (by IMAP UID or POP3 UIDL). The first
 * read goes back a week at most.
 */
class BounceMailboxReader
{
    /** Messages read at most in one go; the rest waits for the next read. */
    public const int BATCH = 200;

    /** Where the state of the mailbox of the environment (NEWSLETTER_IMAP_*) is kept. */
    public const string ENVIRONMENT_STATE = 'bounces.environment_mailbox';

    /** @var (Closure(array<string, mixed>): Mailbox)|null */
    private static ?Closure $opener = null;

    public function __construct(
        private readonly ImapBounceDetector $detector,
        private readonly DeliveryEvents $events,
        private readonly RecordSubscriberBounce $recorder,
    ) {}

    /**
     * For tests: mailboxes are opened by this instead of connecting to a server.
     *
     * @param  (Closure(array<string, mixed>): Mailbox)|null  $opener
     */
    public static function openWith(?Closure $opener): void
    {
        self::$opener = $opener;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function open(array $settings): Mailbox
    {
        if (self::$opener !== null) {
            return (self::$opener)($settings);
        }

        return ($settings['protocol'] ?? 'imap') === 'pop3' ? new Pop3Mailbox($settings) : new ImapMailbox($settings);
    }

    /**
     * Reads the mailbox of a provider of Administration → Mail providers.
     *
     * @return array{read: int, bounces: int}
     */
    public function readProvider(MailProvider $provider): array
    {
        try {
            $result = $this->read($provider->bounce_settings ?? [], $provider->mailbox_state ?? [], [$provider->bounce_settings['username'] ?? null], function (array $state) use ($provider): void {
                $provider->forceFill(['mailbox_state' => $state])->saveQuietly();
            });
        } catch (Throwable $exception) {
            $provider->forceFill(['bounces_checked_at' => now(), 'bounces_error' => Str::limit($exception->getMessage(), 1000)])->saveQuietly();

            throw $exception;
        }

        $provider->forceFill(['bounces_checked_at' => now(), 'bounces_error' => null])->saveQuietly();

        return $result;
    }

    /**
     * Reads the mailbox described in the environment (NEWSLETTER_IMAP_*), as before version 3.3.
     *
     * @return array{read: int, bounces: int}
     */
    public function readEnvironment(): array
    {
        $config = (array) config('newsletter.imap');
        $settings = [
            'protocol' => $config['protocol'] ?? 'imap',
            'host' => $config['host'] ?? null,
            'port' => (int) ($config['port'] ?? 993),
            'encryption' => match ($config['encryption'] ?? 'ssl') {
                'tls', 'starttls' => 'starttls',
                'none', 'notls', '', null => '',
                default => 'ssl',
            },
            'username' => $config['username'] ?? null,
            'password' => $config['password'] ?? null,
            'folder' => $config['folder'] ?? 'INBOX',
            'after' => $config['after'] ?? 'seen',
            'move_to' => $config['move_to'] ?? null,
        ];

        return $this->read($settings, (array) Settings::get(self::ENVIRONMENT_STATE, []), [$settings['username']], fn (array $state) => Settings::set(self::ENVIRONMENT_STATE, $state));
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $state
     * @param  array<int, string|null>  $ownAddresses
     * @param  Closure(array<string, mixed>): void  $saveState
     * @return array{read: int, bounces: int}
     */
    private function read(array $settings, array $state, array $ownAddresses, Closure $saveState): array
    {
        $mailbox = self::open($settings);
        $read = 0;
        $bounces = 0;
        $ownAddresses = [...$ownAddresses, config('mail.from.address')];

        try {
            foreach ($mailbox->newMessages($state, self::BATCH) as $message) {
                $read++;

                if ($this->record($message, $ownAddresses)) {
                    $bounces++;
                    $mailbox->handled($message);
                }
            }
        } finally {
            $saveState($mailbox->state());
            $mailbox->close();
        }

        return ['read' => $read, 'bounces' => $bounces];
    }

    /**
     * Records what the message says about our emails. False when it says nothing about them.
     *
     * @param  array<int, string|null>  $ownAddresses
     */
    public function record(MailboxMessage $message, array $ownAddresses = []): bool
    {
        $report = BounceReport::read($message->source, $this->detector, $ownAddresses);
        $recorded = false;

        foreach ($report->findings as $finding) {
            $send = $this->sendFor($report, $finding['email']);
            $detail = Str::limit(trim($report->subject."\n".$report->content), 5000, '');

            if ($send !== null) {
                match ($finding['type']) {
                    'complaint' => $this->events->complained($send),
                    default => $this->events->bounced($send, $finding['type'] === 'hard', $detail),
                };

                $recorded = true;

                continue;
            }

            // A subscriber we never sent a newsletter to: the confirmation email bounced, for instance.
            $subscriber = $finding['email'] === null ? null : $this->subscriber($finding['email']);

            if ($subscriber !== null && $finding['type'] === 'hard' && $subscriber->status !== SubscriberStatus::Bounced) {
                $this->recorder->handle($subscriber, 'hard', $detail, $report->content);
                $recorded = true;
            }
        }

        if ($recorded) {
            Log::info('Bounce mailbox: recorded a report.', ['message' => $message->id, 'findings' => count($report->findings)]);
        }

        return $recorded;
    }

    /**
     * The send the report is about: named in the returned headers, found by a tracking link of the
     * returned email, or else the last email sent to the address.
     */
    private function sendFor(BounceReport $report, ?string $email): ?MessageSend
    {
        if ($report->sendId !== null) {
            $send = MessageSend::query()->with('subscriber')->find($report->sendId);

            if ($send !== null && $send->subscriber !== null) {
                return $send;
            }
        }

        $subscriber = $email === null ? null : $this->subscriber($email);

        if ($subscriber === null) {
            return null;
        }

        $id = $this->detector->resolveMessageSendId($subscriber, $report->content);

        return $id === null ? null : MessageSend::query()->with('subscriber')->find($id);
    }

    private function subscriber(string $email): ?Subscriber
    {
        return Subscriber::query()->whereRaw('LOWER(email) = ?', [Str::lower($email)])->first();
    }
}
