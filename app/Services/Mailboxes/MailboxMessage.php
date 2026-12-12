<?php

namespace App\Services\Mailboxes;

/**
 * One message of a mailbox: its id there (an IMAP UID, a POP3 UIDL), its headers and its size.
 */
final readonly class MailboxMessage
{
    public function __construct(
        public string $id,
        public string $headers,
        public ?int $size = null,
    ) {}
}
