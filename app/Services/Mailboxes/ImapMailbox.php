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
 * are fetched, without marking them as read. A change of UIDVALIDITY (the folder was recreated)
 * starts over with the last week.
 */
final class ImapMailbox implements Mailbox
{
    /** How far back the first read looks: older messages are history. */
    public const int FIRST_READ_DAYS = 7;

    private ?FolderInterface $folder = null;

    /** @var array<string, MessageInterface> */
    private array $fetched = [];

    /** @var array{uidvalidity: int, last_uid: int} */
    private array $state = ['uidvalidity' => 0, 'last_uid' => 0];

    private bool $expunge = false;

    private bool $moveFolderReady = false;

    /**
     * @param  array<string, mixed>  $settings  host, port, encryption (ssl, starttls or empty), username, password, folder, after (seen, delete, move, keep), move_to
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

        $query = $folder->messages()->withHeaders()->withBody()->oldest()->limit($limit);
        $query = $first ? $query->since(now()->subDays(self::FIRST_READ_DAYS)) : $query->uid($lastUid + 1, INF);
        $count = 0;

        foreach ($query->get() as $message) {
            $uid = $message->uid();

            // "UID n:*" always answers with the last message, even when it is older than n.
            if ($uid <= $lastUid) {
                continue;
            }

            $count++;
            $this->state['last_uid'] = max($this->state['last_uid'], $uid);
            $this->fetched[(string) $uid] = $message;

            yield new MailboxMessage((string) $uid, (string) $message);
        }

        // A first read that saw the whole last week: what is older stays behind for good.
        if ($first && $count < $limit) {
            $this->state['last_uid'] = max($this->state['last_uid'], $highest);
        }
    }

    public function handled(MailboxMessage $message): void
    {
        $fetched = $this->fetched[$message->id] ?? null;

        if ($fetched === null) {
            return;
        }

        match ($this->settings['after'] ?? 'seen') {
            'delete' => $this->delete($fetched),
            'move' => filled($this->settings['move_to'] ?? null) ? $this->move($fetched, (string) $this->settings['move_to']) : $fetched->markSeen(),
            'keep' => null,
            default => $fetched->markSeen(),
        };
    }

    public function state(): array
    {
        return $this->state;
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

    public function count(): int
    {
        return (int) ($this->folder()->status()['MESSAGES'] ?? 0);
    }

    private function folder(): FolderInterface
    {
        if ($this->folder !== null) {
            return $this->folder;
        }

        $this->mailbox ??= new ImapEngineMailbox([
            'host' => (string) ($this->settings['host'] ?? ''),
            'port' => (int) ($this->settings['port'] ?? 993),
            'encryption' => in_array($this->settings['encryption'] ?? 'ssl', ['ssl', 'starttls'], true) ? $this->settings['encryption'] ?? 'ssl' : '',
            'username' => (string) ($this->settings['username'] ?? ''),
            'password' => (string) ($this->settings['password'] ?? ''),
            'validate_cert' => true,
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

        if (! $this->moveFolderReady) {
            $this->mailbox?->folders()->firstOrCreate($folder);
            $this->moveFolderReady = true;
        }

        try {
            $message->move($folder);
            $this->expunge = true;
        } catch (Throwable) {
            $message->markSeen();
        }
    }
}
