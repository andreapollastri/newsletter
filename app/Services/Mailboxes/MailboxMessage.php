<?php

namespace App\Services\Mailboxes;

/**
 * One message of a mailbox: its id there (an IMAP UID, a POP3 UIDL) and its source.
 */
final readonly class MailboxMessage
{
    public function __construct(
        public string $id,
        public string $source,
    ) {}
}
