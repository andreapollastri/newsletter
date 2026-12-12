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
 * - Only what arrived since the previous read is looked at (by IMAP UID or POP3 UIDL). The first
 *   read goes back a week at most.
 * - Of each new message only the headers are read. The body is downloaded when the headers say it
 *   may be a bounce (see BounceReport::mayBeOne), and never for a message of several megabytes.
 * - A read lasts well under a minute: what is left is read the next time.
 */
class BounceMailboxReader
{
    /** Headers asked for in one go. */
    public const int BATCH = 250;

    /** A bounce, even with the email it returns, is small: larger messages are something else. */
    public const int MAX_SIZE = 5 * 1024 * 1024;

    /** Seconds one read may last. */
    public const int SECONDS = 40;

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
     * Reads the mailbox described in the environment (NEWSLETTER_IMAP_*).
     *
     * @return array{read: int, bounces: int}
     */
    public function readEnvironment(): array
    {
        $settings = self::environmentSettings();

        return $this->read($settings, (array) Settings::get(self::ENVIRONMENT_STATE, []), [$settings['username']], fn (array $state) => Settings::set(self::ENVIRONMENT_STATE, $state));
    }

    /**
     * The mailbox of the environment, in the shape the mailboxes of the providers are saved in.
     *
     * @return array<string, mixed>
     */
    public static function environmentSettings(): array
    {
        $config = (array) config('newsletter.imap');

        return [
            'protocol' => ($config['protocol'] ?? 'imap') === 'pop3' ? 'pop3' : 'imap',
            'host' => $config['host'] ?? null,
            'port' => (int) ($config['port'] ?? 993),
            // "ssl" and "tls" both mean TLS from the first byte, as they always did here; "starttls" upgrades.
            'encryption' => match (Str::lower((string) ($config['encryption'] ?? 'ssl'))) {
                'starttls' => 'starttls',
                'none', 'notls', 'tcp', '' => 'none',
                default => 'ssl',
            },
            'validate_cert' => (bool) ($config['validate_cert'] ?? true),
            'username' => $config['username'] ?? null,
            'password' => $config['password'] ?? null,
            'folder' => $config['folder'] ?? 'INBOX',
            'after' => $config['after'] ?? 'seen',
            'move_to' => $config['move_to'] ?? null,
        ];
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
        $deadline = microtime(true) + self::SECONDS;

        try {
            do {
                $listed = 0;

                foreach ($mailbox->newMessages($state, self::BATCH) as $message) {
                    $listed++;
                    $read++;

                    if ($this->take($mailbox, $message, $ownAddresses)) {
                        $bounces++;
                    }

                    if (microtime(true) >= $deadline) {
                        break 2;
                    }
                }

                $state = $mailbox->state() ?? $state;
            } while ($listed === self::BATCH);
        } finally {
            // What was read is not read again, even when the read ended badly; a mailbox that could
            // not be opened keeps the state it had.
            if (($progress = $mailbox->state()) !== null) {
                $saveState($progress);
            }

            $mailbox->close();
        }

        return ['read' => $read, 'bounces' => $bounces];
    }

    /**
     * Looks at one message: its body is downloaded only when its headers say it may be a bounce.
     * A message that cannot be downloaded or read is skipped, not tried for ever.
     *
     * @param  array<int, string|null>  $ownAddresses
     */
    private function take(Mailbox $mailbox, MailboxMessage $message, array $ownAddresses): bool
    {
        if (($message->size ?? 0) > self::MAX_SIZE || ! BounceReport::mayBeOne($message->headers, $this->detector)) {
            return false;
        }

        try {
            $source = $mailbox->source($message);

            if ($source === null || ! $this->record($message->id, $source, $ownAddresses)) {
                return false;
            }

            $mailbox->handled($message);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Bounce mailbox: a message could not be read and was skipped.', ['message' => $message->id, 'error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * Records what a message says about our emails. False when it says nothing about them.
     *
     * @param  array<int, string|null>  $ownAddresses
     */
    public function record(string $id, string $source, array $ownAddresses = []): bool
    {
        $report = BounceReport::read($source, $this->detector, $ownAddresses);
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
            Log::info('Bounce mailbox: recorded a report.', ['message' => $id, 'findings' => count($report->findings)]);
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
