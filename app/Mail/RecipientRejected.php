<?php

namespace App\Mail;

use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

/**
 * The provider refused the address itself while the email was being handed over: an SMTP server
 * answering "550 5.1.1 user unknown" to RCPT TO, or Postmark refusing a recipient it has marked
 * as inactive. That is a bounce, not a fault of the provider: trying the next one would only burn
 * its credits and get the same answer.
 *
 * Only answers about the address count. Refusals about relaying, authentication, policy, spam
 * or limits are faults of the provider, and the next one is tried.
 */
class RecipientRejected extends TransportException
{
    public function __construct(string $reply, public readonly int $smtpCode, public readonly ?string $providerName = null, ?Throwable $previous = null)
    {
        parent::__construct($reply, $smtpCode, $previous);
    }

    public static function detect(Throwable $exception, ?string $providerName = null): ?self
    {
        // Postmark refuses at once an address it has seen bounce or complain (error 406).
        if (preg_match('/marked as inactive.*\(code 406\)/is', $exception->getMessage()) === 1) {
            return new self($exception->getMessage(), 550, $providerName, $exception);
        }

        if (preg_match('/Expected response code "250\/251\/252" but got code "(\d{3})", with message "(.*)"/s', $exception->getMessage(), $matches) !== 1) {
            return null;
        }

        $code = (int) $matches[1];
        $reply = rtrim($matches[2], '".');

        // A temporary refusal (4xx) is retried like any other failure.
        if ($code < 500) {
            return null;
        }

        // With an enhanced status code (RFC 3463), only problems of the address count: 5.1.x (no such
        // mailbox, no such domain, bad syntax) and 5.2.1 (mailbox disabled).
        if (preg_match('/\b5\.(\d{1,3})\.(\d{1,3})\b/', $reply, $status) === 1) {
            return $status[1] === '1' || ($status[1] === '2' && $status[2] === '1') ? new self($reply, $code, $providerName, $exception) : null;
        }

        if (preg_match('/relay|denied|authenticat|permission|not permitted|policy|spam|block|rate|quota|limit|sender/i', $reply) === 1) {
            return null;
        }

        return preg_match('/user unknown|unknown user|no such (user|mailbox|recipient)|does not exist|mailbox (unavailable|not found)|invalid (recipient|mailbox|address)|recipient address rejected|address rejected/i', $reply) === 1
            ? new self($reply, $code, $providerName, $exception)
            : null;
    }
}
