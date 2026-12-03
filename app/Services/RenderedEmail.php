<?php

namespace App\Services;

/**
 * One email, ready to leave: what the recipient reads and who it comes from.
 */
final readonly class RenderedEmail
{
    public function __construct(
        public string $subject,
        public string $html,
        public string $text,
        public string $unsubscribeUrl,
        public ?string $fromName = null,
        public ?string $fromEmail = null,
        public ?string $replyTo = null,
    ) {}
}
