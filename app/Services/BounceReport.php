<?php

namespace App\Services;

use Illuminate\Support\Str;
use Throwable;
use ZBateson\MailMimeParser\Message;
use ZBateson\MailMimeParser\Message\IMessagePart;

/**
 * What a message found in a bounce mailbox says, if it says anything about our emails.
 *
 * - A delivery status notification (RFC 3464, multipart/report; report-type=delivery-status):
 *   the recipients whose delivery failed, permanently (5.x.x) or not (4.x.x). Delays and
 *   successful deliveries are not bounces.
 * - A complaint (ARF, RFC 5965, report-type=feedback-report) sent by a mailbox provider's
 *   feedback loop.
 * - Otherwise, a notice that only looks like a bounce — sent by MAILER-DAEMON or postmaster, or
 *   with the usual subject — read with the older heuristics.
 *
 * Anything else is not a bounce and yields nothing: the reader leaves it alone.
 */
final class BounceReport
{
    /**
     * @param  list<array{email: string|null, type: 'hard'|'soft'|'complaint'}>  $findings
     */
    private function __construct(
        public readonly array $findings,
        public readonly ?string $sendId,
        public readonly string $content,
        public readonly string $subject,
    ) {}

    /**
     * @param  array<int, string|null>  $ownAddresses  addresses of ours that appear in returned messages
     */
    public static function read(string $source, ImapBounceDetector $detector, array $ownAddresses = []): self
    {
        try {
            $message = Message::from($source, false);
        } catch (Throwable) {
            return new self([], null, '', '');
        }

        $subject = (string) $message->getSubject();
        $reportType = Str::lower((string) $message->getHeaderParameter('Content-Type', 'report-type'));
        $parts = [];

        foreach ($message->getAllParts() as $part) {
            $type = Str::lower($part->getContentType());

            if ($part->hasContent() && (str_starts_with($type, 'text/') || str_starts_with($type, 'message/'))) {
                $parts[$type][] = self::contentOf($part);
            }
        }

        $content = implode("\n\n", array_merge(...array_values($parts ?: [[]])));
        $sendId = self::sendIdIn($content."\n".$source) ?? $detector->extractMessageSendIdFromContent($content);

        if ($reportType === 'feedback-report' || isset($parts['message/feedback-report'])) {
            $feedback = implode("\n", $parts['message/feedback-report'] ?? []);
            preg_match('/^Original-Rcpt-To:\s*<?([^\s<>]+@[^\s<>]+)>?/im', $feedback, $recipient);

            return new self([['email' => isset($recipient[1]) ? Str::lower($recipient[1]) : null, 'type' => 'complaint']], $sendId, $content, $subject);
        }

        if ($reportType === 'delivery-status' || isset($parts['message/delivery-status']) || isset($parts['message/global-delivery-status'])) {
            $status = implode("\n\n", array_merge($parts['message/delivery-status'] ?? [], $parts['message/global-delivery-status'] ?? []));
            $findings = [];

            foreach ($detector->parseDeliveryStatus($status) as $entry) {
                if ($entry['action'] === 'failed') {
                    $findings[$entry['recipient']] = ['email' => $entry['recipient'], 'type' => $detector->bounceTypeFromStatus($entry['status']) ?? $detector->detectBounceType($content)];
                }
            }

            return new self(array_values($findings), $sendId, $content, $subject);
        }

        if (! self::looksLikeABounce($message->getHeaderValue('From') ?? '', (string) $message->getHeaderValue('Return-Path'), $subject, $detector, $content)) {
            return new self([], $sendId, $content, $subject);
        }

        // The notice is about one of our emails: that send bounced, whichever address it names.
        if ($sendId !== null) {
            return new self([['email' => null, 'type' => $detector->detectBounceType($content) === 'hard' ? 'hard' : 'soft']], $sendId, $content, $subject);
        }

        $findings = array_map(
            fn (array $failure): array => ['email' => Str::lower($failure['email']), 'type' => $failure['type'] === 'hard' ? 'hard' : 'soft'],
            $detector->detectFailedRecipients($subject, $content, $ownAddresses),
        );

        return new self($findings, null, $content, $subject);
    }

    public function isEmpty(): bool
    {
        return $this->findings === [];
    }

    /**
     * Whether the headers of a message say it may be a bounce or a complaint: a report
     * (multipart/report), a message from a mail server (MAILER-DAEMON, postmaster, an empty return
     * path, a list of failed recipients) or one with the usual subject. The body of anything else
     * is never downloaded.
     */
    public static function mayBeOne(string $headers, ImapBounceDetector $detector): bool
    {
        $headers = (string) preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        $header = function (string $name) use ($headers): string {
            return preg_match('/^'.preg_quote($name, '/').':[ \t]*(.*)$/mi', $headers, $match) === 1 ? trim($match[1]) : '';
        };

        $subject = $header('Subject');
        $subject = str_contains($subject, '=?') ? (string) (@iconv_mime_decode($subject, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $subject) : $subject;

        return stripos($header('Content-Type'), 'multipart/report') !== false
            || preg_match('/mailer-daemon|postmaster|mail delivery (subsystem|system)/i', $header('From')) === 1
            || $header('Return-Path') === '<>'
            || $header('X-Failed-Recipients') !== ''
            || $detector->isBounceLikely($subject, '');
    }

    /**
     * Sent by a mail server about a delivery: from MAILER-DAEMON or postmaster, with an empty return
     * path, or with the usual subject — and not a mere delay.
     */
    private static function looksLikeABounce(string $from, string $returnPath, string $subject, ImapBounceDetector $detector, string $content): bool
    {
        if ($detector->isDelayNotice($subject, $content)) {
            return false;
        }

        return preg_match('/mailer-daemon|postmaster|mail delivery (subsystem|system)/i', $from) === 1
            || trim($returnPath) === '<>'
            || $detector->isBounceLikely($subject, '');
    }

    /**
     * The id of our send, from the X-Newsletter-Send header of the returned message or its headers.
     */
    private static function sendIdIn(string $content): ?string
    {
        if (preg_match('/^X-Newsletter-Send:\s*([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/im', $content, $matches) === 1 && Str::isUuid($matches[1])) {
            return Str::lower($matches[1]);
        }

        return null;
    }

    private static function contentOf(IMessagePart $part): string
    {
        try {
            return (string) $part->getContent();
        } catch (Throwable) {
            return '';
        }
    }
}
