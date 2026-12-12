<?php

namespace App\Services\Mailboxes;

/**
 * A mailbox where bounces arrive, read over IMAP or POP3.
 *
 * Only what arrived since the last read is looked at, and of that only the headers: the body of
 * a message is downloaded when its headers say it may be a bounce, and never otherwise. What is
 * not a bounce is left exactly as it was.
 */
interface Mailbox
{
    /**
     * The messages that arrived since the state was saved, oldest first: their headers and size.
     *
     * @param  array<string, mixed>  $state  what `state()` returned after the previous read
     * @return iterable<MailboxMessage>
     */
    public function newMessages(array $state, int $limit): iterable;

    /**
     * The whole message, headers and body.
     */
    public function source(MailboxMessage $message): ?string;

    /**
     * A bounce has been recorded: the message is marked as read, deleted, moved or left alone, as
     * the settings say.
     */
    public function handled(MailboxMessage $message): void;

    /**
     * What to remember for the next read, or null when the mailbox has not been read.
     *
     * @return array<string, mixed>|null
     */
    public function state(): ?array;

    /**
     * How many messages the mailbox holds: a check that the settings work.
     */
    public function count(): int;

    public function close(): void;
}
