<?php

namespace App\Services\Mailboxes;

use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox as ImapEngineMailbox;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\Message;
use DirectoryTree\ImapEngine\MessageInterface;
use Throwable;

/**
 * A bounce mailbox read over IMAP. Messages are found by UID: only those above the last one read
 * are looked at — their headers first, without marking them as read. A change of UIDVALIDITY
 * (the folder was recreated) starts over with the last week.
 */
final class ImapMailbox implements Mailbox
{
    /** How far back the first read looks: older messages are history. */
    public const int FIRST_READ_DAYS = 7;

    private ?FolderInterface $folder = null;

    /** @var array<string, MessageInterface> */
    private array $listed = [];

    /** @var array{uidvalidity: int, last_uid: int}|null */
    private ?array $state = null;

    private bool $expunge = false;

    private bool $moveFolderReady = false;

    /**
     * @param  array<string, mixed>  $settings  host, port, encryption (ssl, starttls or none), validate_cert, username, password, folder, after (seen, delete, move, keep), move_to
     */
    public function __construct(private readonly array $settings, private ?MailboxInterface $mailbox = null) {}

    public function newMessages(array $state, int $limit): iterable
    {
        $folder = $this->folder();
        $status = $folder->status();
        $validity = (int) ($status['UIDVALIDITY'] ?? 0);
        $highest = max(0, (int) ($status['UIDNEXT'] ?? 1) - 1);
        $first = ($state['uidvalidity'] ?? null) !== $validity || ! isset($state['last_uid']);
        $lastUid = $first ? 0 : (int) $state['last_uid'];

        $this->state = ['uidvalidity' => $validity, 'last_uid' => $lastUid];
        $this->listed = [];

        $query = $folder->messages()->withHeaders()->withSize()->oldest()->limit($limit);
        $query = $first ? $query->since(now()->subDays(self::FIRST_READ_DAYS)) : $query->uid($lastUid + 1, INF);
        $count = 0;

        foreach ($query->get() as $message) {
            $uid = $message->uid();

            // A range of UIDs can answer with the last message, even when it is below the range.
            if ($uid <= $lastUid) {
                continue;
            }

            $count++;
            $this->state['last_uid'] = max($this->state['last_uid'], $uid);
            $this->listed[(string) $uid] = $message;

            // Only the headers were asked for; a message that carries more is cut at the first empty line.
            yield new MailboxMessage((string) $uid, (string) (preg_split('/\r?\n\r?\n/', (string) $message, 2)[0] ?? ''), $message->size());
        }

        // A first read that saw the whole last week: what is older stays behind for good.
        if ($first && $count < $limit) {
            $this->state['last_uid'] = max($this->state['last_uid'], $highest);
        }
    }

    public function source(MailboxMessage $message): ?string
    {
        $whole = $this->folder()->messages()->withHeaders()->withBody()->find((int) $message->id);

        return $whole === null ? null : (string) $whole;
    }

    public function handled(MailboxMessage $message): void
    {
        $listed = $this->listed[$message->id] ?? null;

        if ($listed === null) {
            return;
        }

        match ($this->settings['after'] ?? 'seen') {
            'delete' => $this->delete($listed),
            'move' => filled($this->settings['move_to'] ?? null) ? $this->move($listed, (string) $this->settings['move_to']) : $listed->markSeen(),
            'keep' => null,
            default => $listed->markSeen(),
        };
    }

    public function state(): ?array
    {
        return $this->state;
    }

    public function count(): int
    {
        return (int) ($this->folder()->status()['MESSAGES'] ?? 0);
    }

    public function close(): void
    {
        try {
            if ($this->expunge && $this->folder !== null) {
                $this->folder->expunge();
            }
        } finally {
            $this->mailbox?->disconnect();
        }
    }

    private function folder(): FolderInterface
    {
        if ($this->folder !== null) {
            return $this->folder;
        }

        $encryption = (string) ($this->settings['encryption'] ?? 'ssl');

        $this->mailbox ??= new ImapEngineMailbox([
            'host' => (string) ($this->settings['host'] ?? ''),
            'port' => (int) ($this->settings['port'] ?? 993),
            'encryption' => in_array($encryption, ['ssl', 'starttls'], true) ? $encryption : '',
            'username' => (string) ($this->settings['username'] ?? ''),
            'password' => (string) ($this->settings['password'] ?? ''),
            'validate_cert' => (bool) ($this->settings['validate_cert'] ?? true),
            'timeout' => 30,
        ]);

        try {
            $this->mailbox->connect();
            $name = (string) (($this->settings['folder'] ?? null) ?: 'INBOX');

            return $this->folder = strtoupper($name) === 'INBOX' ? $this->mailbox->inbox() : ($this->mailbox->folders()->find($name) ?? throw new MailboxException("The folder \"{$name}\" does not exist."));
        } catch (MailboxException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new MailboxException($exception->getMessage(), 0, $exception);
        }
    }

    private function delete(MessageInterface $message): void
    {
        $message->markDeleted();
        $this->expunge = true;
    }

    /**
     * Moves the message to the folder, created the first time if missing. Servers that cannot move
     * get the message marked as read instead.
     */
    private function move(MessageInterface $message, string $folder): void
    {
        if (! $message instanceof Message) {
            $message->markSeen();

            return;
        }

        try {
            if (! $this->moveFolderReady) {
                $this->mailbox?->folders()->firstOrCreate($folder);
                $this->moveFolderReady = true;
            }

            $message->move($folder);
            $this->expunge = true;
        } catch (Throwable) {
            $message->markSeen();
        }
    }
}
