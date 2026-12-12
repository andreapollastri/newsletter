<?php

namespace App\Services\Mailboxes;

/**
 * A mailbox where bounces arrive, read over IMAP or POP3. Only what arrived since the last read is
 * looked at; what is not a bounce is left exactly as it was.
 */
interface Mailbox
{
    /**
     * Messages that arrived since the state was saved, oldest first.
     *
     * @param  array<string, mixed>  $state  what `state()` returned after the previous read
     * @return iterable<MailboxMessage>
     */
    public function newMessages(array $state, int $limit): iterable;

    /**
     * A bounce has been recorded: the message is marked as read, deleted, moved or left alone, as
     * the settings say.
     */
    public function handled(MailboxMessage $message): void;

    /**
     * What to remember for the next read.
     *
     * @return array<string, mixed>
     */
    public function state(): array;

    /**
     * How many messages the mailbox holds: a check that the settings work.
     */
    public function count(): int;

    public function close(): void;
}
