<?php

namespace App\Services\Mailboxes;

use RuntimeException;

/**
 * The mailbox could not be reached or read: wrong address, wrong password, refused command.
 */
class MailboxException extends RuntimeException {}
