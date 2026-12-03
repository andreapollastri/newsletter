<?php

namespace App\Mail;

use App\Models\SenderIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

class SenderVerification extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public SenderIdentity $sender, public string $token) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Confirm this sender address'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.sender-verification', with: [
            'url' => URL::temporarySignedRoute('senders.verify', now()->addDays(3), ['sender' => $this->sender->id, 'token' => $this->token]),
            'email' => $this->sender->email,
        ]);
    }
}
