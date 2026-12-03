<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The six digits asked for after the password. Sent at once, never queued: somebody is waiting for it.
 */
class SignInCode extends Mailable
{
    public function __construct(public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your sign-in code'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.sign-in-code', with: ['code' => $this->code, 'minutes' => $this->minutes]);
    }
}
