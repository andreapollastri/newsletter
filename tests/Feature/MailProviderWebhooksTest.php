<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Models\MailProvider;
use App\Models\MessageSend;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Each provider of Administration → Mail providers that reports by webhook has an address of its
 * own, checked with the secret saved with it.
 */
class MailProviderWebhooksTest extends TestCase
{
    use RefreshDatabase;

    private const string SECRET = 'whsec_c2VjcmV0LWtleS1mb3ItdGVzdHM=';

    private MessageSend $send;

    protected function setUp(): void
    {
        parent::setUp();

        $this->send = MessageSend::factory()->sent()->create([
            'subscriber_id' => Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com']),
            'provider_message_id' => '202612121000.1@smtp-relay.brevo.com',
        ]);
    }

    private function signed(string $url, array $payload, string $secret = self::SECRET): TestResponse
    {
        $body = (string) json_encode($payload);
        $timestamp = now()->getTimestamp();
        $key = base64_decode(substr($secret, 6));

        return $this->call('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SVIX_ID' => 'msg_1',
            'HTTP_SVIX_TIMESTAMP' => (string) $timestamp,
            'HTTP_SVIX_SIGNATURE' => 'v1,'.base64_encode(hash_hmac('sha256', "msg_1.{$timestamp}.{$body}", $key, true)),
        ], content: $body);
    }

    public function test_resend_is_checked_with_the_secret_of_its_provider(): void
    {
        $this->send->update(['provider_message_id' => 'resend-id-1']);
        $provider = MailProvider::factory()->bouncesByWebhook(['secret' => self::SECRET])->create(['driver' => 'resend']);
        $bounce = ['type' => 'email.bounced', 'data' => ['email_id' => 'resend-id-1', 'bounce' => ['type' => 'Permanent', 'message' => 'Mailbox does not exist']]];

        $this->signed($provider->webhookUrl(), $bounce, 'whsec_'.base64_encode('another-secret'))->assertUnauthorized();
        $this->assertSame(SubscriberStatus::Confirmed, $this->send->subscriber->refresh()->status);

        $this->signed($provider->webhookUrl(), $bounce)->assertNoContent();
        $this->assertSame(SubscriberStatus::Bounced, $this->send->subscriber->refresh()->status);
        $this->assertDatabaseHas('bounces', ['message_send_id' => $this->send->id, 'type' => 'hard']);

        // The secret of the environment endpoint is another one, and it is not set: that one stays closed.
        $this->signed('/webhooks/mail/resend', $bounce)->assertNotFound();
    }

    public function test_an_address_answers_only_for_its_provider_and_while_it_reports_by_webhook(): void
    {
        $provider = MailProvider::factory()->bouncesByWebhook(['secret' => self::SECRET])->create(['driver' => 'resend']);
        $token = $provider->webhook_token;

        $this->postJson("/webhooks/mail/mailgun/{$token}", [])->assertNotFound();
        $this->postJson('/webhooks/mail/resend/'.str_repeat('a', 40), [])->assertNotFound();

        $provider->update(['bounces' => MailProvider::BOUNCES_MAILBOX]);
        $this->postJson("/webhooks/mail/resend/{$token}", [])->assertNotFound();

        $provider->update(['bounces' => MailProvider::BOUNCES_WEBHOOK]);
        $provider->rotateWebhook();
        $this->postJson("/webhooks/mail/resend/{$token}", [])->assertNotFound();
    }

    public function test_brevo_reports_deliveries_bounces_and_complaints(): void
    {
        $provider = MailProvider::factory()->bouncesByWebhook()->create(['driver' => 'brevo']);
        $other = MessageSend::factory()->sent()->create(['subscriber_id' => Subscriber::factory()->confirmed(), 'provider_message_id' => 'brevo-2']);

        $this->postJson($provider->webhookUrl(), ['event' => 'delivered', 'message-id' => '<202612121000.1@smtp-relay.brevo.com>', 'ts_event' => 1765533600])->assertNoContent();
        $this->assertNotNull($this->send->refresh()->delivered_at);

        $this->postJson($provider->webhookUrl(), [
            ['event' => 'soft_bounce', 'message-id' => 'brevo-2', 'reason' => 'mailbox full'],
            ['event' => 'hard_bounce', 'message-id' => '<202612121000.1@smtp-relay.brevo.com>', 'reason' => 'unknown user'],
        ])->assertNoContent();

        $this->assertSame(SubscriberStatus::Bounced, $this->send->subscriber->refresh()->status);
        $this->assertSame(SubscriberStatus::Confirmed, $other->subscriber->refresh()->status, 'a soft bounce keeps the person');
        $this->assertDatabaseHas('bounces', ['message_send_id' => $other->id, 'type' => 'soft']);

        $this->postJson($provider->webhookUrl(), ['event' => 'spam', 'message-id' => 'brevo-2'])->assertNoContent();
        $this->assertNotNull($other->refresh()->complained_at);
        $this->assertSame(SubscriberStatus::Unsubscribed, $other->subscriber->refresh()->status);
    }

    public function test_postmark_asks_for_its_token_only_when_one_is_saved(): void
    {
        $this->send->update(['provider_message_id' => 'pm-1']);
        $open = MailProvider::factory()->bouncesByWebhook()->create(['driver' => 'postmark']);
        $closed = MailProvider::factory()->bouncesByWebhook(['token' => 'pm-token'])->create(['driver' => 'postmark']);
        $delivery = ['RecordType' => 'Delivery', 'MessageID' => 'pm-1', 'DeliveredAt' => '2026-12-12T10:00:00Z'];

        $this->postJson($open->webhookUrl(), $delivery)->assertNoContent();
        $this->postJson($closed->webhookUrl(), $delivery)->assertUnauthorized();
        $this->postJson($closed->webhookUrl(), $delivery, ['X-Webhook-Token' => 'pm-token'])->assertNoContent();
    }
}
