<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

class NewsletterMail extends Mailable
{
    use Queueable, SerializesModels;

    /** Carries the id of the send, so that what the provider says later can be matched to it. */
    public const string SEND_HEADER = 'X-Newsletter-Send';

    public function __construct(
        public string $emailSubject,
        public string $htmlContent,
        public string $unsubscribeUrl,
        public ?string $textContent = null,
        public ?string $fromName = null,
        public ?string $fromEmail = null,
        public ?string $replyToAddress = null,
        public ?string $sendId = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: $this->fromEmail !== null ? new Address($this->fromEmail, (string) $this->fromName) : null,
            replyTo: $this->replyToAddress !== null ? [new Address($this->replyToAddress)] : [],
            subject: $this->emailSubject,
        );
    }

    public function build(): self
    {
        $this->html($this->htmlContent);

        if ($this->textContent !== null && $this->textContent !== '') {
            $this->withSymfonyMessage(fn (Email $email) => $email->text($this->textContent));
        }

        return $this;
    }

    public function headers(): Headers
    {
        return new Headers(text: array_filter([
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            self::SEND_HEADER => $this->sendId ?? 'test',
        ]));
    }
}
