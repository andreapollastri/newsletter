<?php

namespace App\Mail;

use App\Models\MailProvider;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent from Administration → Mail providers to the person who asked: proof that a provider takes emails.
 */
class ProviderTest extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public MailProvider $provider) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Test email through :provider', ['provider' => $this->provider->name]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.provider-test', with: ['provider' => $this->provider->name, 'at' => now()]);
    }
}
