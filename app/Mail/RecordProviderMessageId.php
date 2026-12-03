<?php

namespace App\Mail;

use App\Models\MessageSend;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Str;

/**
 * Keeps the id the mail provider gave to an email, so that its later notifications — delivered,
 * bounced, complained — can be matched to the send.
 */
class RecordProviderMessageId
{
    public function handle(MessageSent $event): void
    {
        $headers = $event->message->getHeaders();
        $sendId = $headers->get(NewsletterMail::SEND_HEADER)?->getBodyAsString();

        if (! is_string($sendId) || ! Str::isUuid($sendId)) {
            return;
        }

        // Resend and Amazon SES write their id in a header; the others answer with it.
        $providerId = $headers->get('X-Resend-Email-ID')?->getBodyAsString()
            ?? $headers->get('X-SES-Message-ID')?->getBodyAsString()
            ?? $event->sent->getMessageId();

        $providerId = trim((string) $providerId, " <>\t\r\n");

        if ($providerId !== '') {
            MessageSend::query()->whereKey($sendId)->update(['provider_message_id' => mb_substr($providerId, 0, 255)]);
        }
    }
}
