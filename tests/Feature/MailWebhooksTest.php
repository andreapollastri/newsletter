<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Models\Bounce;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Services\SubscriberPrivacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * What mail providers report after an email has left. Each provider proves who it is in its own way;
 * what happens next is the same for all of them.
 */
class MailWebhooksTest extends TestCase
{
    use RefreshDatabase;

    private const string RESEND_SECRET = 'whsec_c2VjcmV0LWtleS1mb3ItdGVzdHM=';

    private const string TOPIC = 'arn:aws:sns:eu-west-1:123456789012:newsletter';

    private MessageSend $send;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'newsletter.webhooks.resend.secret' => self::RESEND_SECRET,
            'newsletter.webhooks.postmark.token' => 'postmark-token',
            'newsletter.webhooks.mailgun.signing_key' => 'mailgun-key',
            'newsletter.webhooks.ses.topic_arn' => self::TOPIC,
        ]);

        $this->send = MessageSend::factory()->sent()->create([
            'subscriber_id' => Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com']),
            'provider_message_id' => 'provider-id-1',
            'opens_count' => 1,
        ]);
    }

    public function test_an_endpoint_without_a_secret_does_not_exist(): void
    {
        config(['newsletter.webhooks.resend.secret' => null, 'newsletter.webhooks.postmark.token' => null, 'newsletter.webhooks.mailgun.signing_key' => null, 'newsletter.webhooks.ses.topic_arn' => null]);

        foreach (['resend', 'postmark', 'mailgun', 'ses'] as $provider) {
            $this->postJson("/webhooks/mail/{$provider}", [])->assertNotFound();
        }
    }

    /**
     * The secrets are read from config/newsletter.php. A second `webhooks` entry in that file — the
     * settings of the webhooks of automations were nearly written as one — replaces them without a
     * word, and every provider endpoint answers "not found".
     */
    public function test_the_settings_file_holds_a_place_for_the_secret_of_every_provider(): void
    {
        $settings = require config_path('newsletter.php');

        $this->assertEqualsCanonicalizing(['resend', 'postmark', 'mailgun', 'ses'], array_keys($settings['webhooks']));
        $this->assertEqualsCanonicalizing(['allow_private', 'timeout', 'keep_days'], array_keys($settings['automation_webhooks']));
    }

    public function test_resend_reports_a_delivery(): void
    {
        $this->resend(['type' => 'email.delivered', 'created_at' => '2026-12-03T10:00:00Z', 'data' => ['email_id' => 'provider-id-1']])->assertNoContent();

        $this->assertSame('2026-12-03 10:00:00', $this->send->refresh()->delivered_at->toDateTimeString());
    }

    public function test_resend_calls_with_a_wrong_or_old_signature_are_refused(): void
    {
        $payload = ['type' => 'email.bounced', 'data' => ['email_id' => 'provider-id-1']];

        $this->resend($payload, secret: 'whsec_'.base64_encode('another-key'))->assertUnauthorized();
        $this->resend($payload, timestamp: now()->subMinutes(10)->getTimestamp())->assertUnauthorized();
        $this->postJson('/webhooks/mail/resend', $payload)->assertUnauthorized();

        $this->assertDatabaseCount('bounces', 0);
    }

    public function test_a_permanent_bounce_takes_the_person_off_the_list_and_discards_what_was_counted(): void
    {
        MessageOpen::create(['message_send_id' => $this->send->id, 'opened_at' => now()]);

        $payload = ['type' => 'email.bounced', 'data' => ['email_id' => 'provider-id-1', 'bounce' => ['type' => 'Permanent', 'message' => 'Mailbox does not exist']]];
        $this->resend($payload)->assertNoContent();
        $this->resend($payload)->assertNoContent();

        $bounce = Bounce::query()->sole();
        $this->assertSame(['hard', 'ada@example.com', 'Mailbox does not exist'], [$bounce->type, $bounce->email, $bounce->raw_message]);
        $this->assertSame(SubscriberStatus::Bounced, $this->send->subscriber->refresh()->status);
        $this->assertSame(0, $this->send->refresh()->opens_count);
        $this->assertDatabaseCount('message_opens', 0);
    }

    public function test_a_temporary_bounce_is_recorded_and_the_person_stays(): void
    {
        $this->resend(['type' => 'email.bounced', 'data' => ['email_id' => 'provider-id-1', 'bounce' => ['type' => 'Transient', 'message' => 'Mailbox full']]])->assertNoContent();

        $this->assertSame('soft', Bounce::query()->sole()->type);
        $this->assertSame(SubscriberStatus::Confirmed, $this->send->subscriber->refresh()->status);
    }

    public function test_a_spam_complaint_unsubscribes_and_suppresses_the_address(): void
    {
        $this->resend(['type' => 'email.complained', 'data' => ['email_id' => 'provider-id-1']])->assertNoContent();

        $subscriber = $this->send->subscriber->refresh();
        $this->assertSame([SubscriberStatus::Unsubscribed, 'complaint', $this->send->message_id], [$subscriber->status, $subscriber->unsubscribe_reason, $subscriber->unsubscribed_from_message_id]);
        $this->assertNotNull($this->send->refresh()->complained_at);
        $this->assertTrue(app(SubscriberPrivacy::class)->isSuppressed('ada@example.com'));
    }

    public function test_an_event_about_an_unknown_email_is_accepted_and_changes_nothing(): void
    {
        $this->resend(['type' => 'email.bounced', 'data' => ['email_id' => 'somebody-elses']])->assertNoContent();

        $this->assertDatabaseCount('bounces', 0);
    }

    public function test_postmark_is_recognised_by_its_token_as_header_or_as_password(): void
    {
        $this->postJson('/webhooks/mail/postmark', ['RecordType' => 'Delivery', 'MessageID' => 'provider-id-1', 'DeliveredAt' => '2026-12-03T10:00:00Z'])->assertUnauthorized();
        $this->postJson('/webhooks/mail/postmark', ['RecordType' => 'Delivery', 'MessageID' => 'provider-id-1'], ['X-Webhook-Token' => 'wrong'])->assertUnauthorized();
        $this->assertNull($this->send->refresh()->delivered_at);

        $this->postJson('/webhooks/mail/postmark', ['RecordType' => 'Delivery', 'MessageID' => 'provider-id-1', 'DeliveredAt' => '2026-12-03T10:00:00Z'], ['X-Webhook-Token' => 'postmark-token'])->assertNoContent();
        $this->assertNotNull($this->send->refresh()->delivered_at);

        $this->postJson('/webhooks/mail/postmark', ['RecordType' => 'SpamComplaint', 'MessageID' => 'provider-id-1'], ['Authorization' => 'Basic '.base64_encode('anyone:postmark-token')])->assertNoContent();
        $this->assertNotNull($this->send->refresh()->complained_at);
    }

    public function test_postmark_bounces_are_permanent_only_when_postmark_says_so(): void
    {
        $post = fn (array $payload): TestResponse => $this->postJson('/webhooks/mail/postmark', ['RecordType' => 'Bounce', 'MessageID' => 'provider-id-1'] + $payload, ['X-Webhook-Token' => 'postmark-token']);

        $post(['Type' => 'Transient', 'Description' => 'Delayed'])->assertNoContent();
        $this->assertDatabaseCount('bounces', 0);

        $post(['Type' => 'SoftBounce', 'Description' => 'Mailbox full'])->assertNoContent();
        $this->assertSame(SubscriberStatus::Confirmed, $this->send->subscriber->refresh()->status);

        $post(['Type' => 'HardBounce', 'Description' => 'Unknown user'])->assertNoContent();
        $this->assertSame(SubscriberStatus::Bounced, $this->send->subscriber->refresh()->status);
        $this->assertDatabaseCount('bounces', 1);
    }

    public function test_mailgun_calls_are_signed_and_a_recorded_call_cannot_be_played_again(): void
    {
        $this->send->update(['provider_message_id' => '20261203.abc@mg.example.com']);

        $payload = fn (string $token, string $key = 'mailgun-key'): array => [
            'signature' => ['timestamp' => (string) now()->getTimestamp(), 'token' => $token, 'signature' => hash_hmac('sha256', now()->getTimestamp().$token, $key)],
            'event-data' => ['event' => 'failed', 'severity' => 'permanent', 'message' => ['headers' => ['message-id' => '20261203.abc@mg.example.com']], 'delivery-status' => ['code' => 550, 'message' => 'No such user']],
        ];

        $this->postJson('/webhooks/mail/mailgun', $payload('token-1', 'wrong-key'))->assertUnauthorized();
        $this->assertDatabaseCount('bounces', 0);

        $first = $payload('token-2');
        $this->postJson('/webhooks/mail/mailgun', $first)->assertNoContent();
        $this->postJson('/webhooks/mail/mailgun', $first)->assertUnauthorized();

        $this->assertSame(['hard', '550 No such user'], [Bounce::query()->sole()->type, Bounce::query()->sole()->raw_message]);
    }

    public function test_a_temporary_failure_at_mailgun_is_not_a_bounce(): void
    {
        $timestamp = (string) now()->getTimestamp();

        $this->postJson('/webhooks/mail/mailgun', [
            'signature' => ['timestamp' => $timestamp, 'token' => 't', 'signature' => hash_hmac('sha256', $timestamp.'t', 'mailgun-key')],
            'event-data' => ['event' => 'failed', 'severity' => 'temporary', 'message' => ['headers' => ['message-id' => 'provider-id-1']]],
        ])->assertNoContent();

        $this->assertDatabaseCount('bounces', 0);
    }

    public function test_amazon_ses_reports_through_a_signed_sns_message(): void
    {
        [$certificate, $key] = $this->certificate();
        Http::fake(['sns.eu-west-1.amazonaws.com/*' => Http::response($certificate)]);

        $this->sns($key, ['Message' => json_encode(['eventType' => 'Bounce', 'mail' => ['messageId' => 'provider-id-1'], 'bounce' => ['bounceType' => 'Permanent', 'bounceSubType' => 'General', 'bouncedRecipients' => [['diagnosticCode' => 'smtp; 550 user unknown']]]])])->assertNoContent();

        $this->assertSame(['hard', 'General smtp; 550 user unknown'], [Bounce::query()->sole()->type, Bounce::query()->sole()->raw_message]);
        $this->assertSame(SubscriberStatus::Bounced, $this->send->subscriber->refresh()->status);
    }

    public function test_sns_messages_are_refused_when_tampered_with_signed_by_someone_else_or_about_another_topic(): void
    {
        [$certificate, $key] = $this->certificate();
        [, $otherKey] = $this->certificate();
        Http::fake(['sns.eu-west-1.amazonaws.com/*' => Http::response($certificate)]);

        $message = ['Message' => json_encode(['eventType' => 'Complaint', 'mail' => ['messageId' => 'provider-id-1']])];

        $this->sns($otherKey, $message)->assertUnauthorized();
        $this->sns($key, $message, tamper: ['Message' => json_encode(['eventType' => 'Bounce', 'mail' => ['messageId' => 'provider-id-1']])])->assertUnauthorized();
        $this->sns($key, $message + ['TopicArn' => 'arn:aws:sns:eu-west-1:999:another'])->assertUnauthorized();
        $this->sns($key, $message + ['SigningCertURL' => 'https://sns.eu-west-1.amazonaws.com.example.org/cert.pem'])->assertUnauthorized();

        $this->assertNull($this->send->refresh()->complained_at);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'example.org'));
    }

    public function test_the_subscription_of_the_configured_topic_is_confirmed_at_amazon_only(): void
    {
        [$certificate, $key] = $this->certificate();
        Http::fake(['sns.eu-west-1.amazonaws.com/*' => Http::response($certificate), '*' => Http::response('', 500)]);

        $this->sns($key, ['Type' => 'SubscriptionConfirmation', 'Message' => 'Confirm', 'Token' => 'abc', 'SubscribeURL' => 'https://sns.eu-west-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc'])->assertNoContent();
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'Action=ConfirmSubscription'));

        $this->sns($key, ['Type' => 'SubscriptionConfirmation', 'Message' => 'Confirm', 'Token' => 'abc', 'SubscribeURL' => 'https://attacker.example/steal'])->assertNoContent();
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'attacker.example'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resend(array $payload, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $body = (string) json_encode($payload);
        $timestamp ??= now()->getTimestamp();
        $key = base64_decode(substr($secret ?? self::RESEND_SECRET, 6));

        return $this->call('POST', '/webhooks/mail/resend', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SVIX_ID' => 'msg_1',
            'HTTP_SVIX_TIMESTAMP' => (string) $timestamp,
            'HTTP_SVIX_SIGNATURE' => 'v1,'.base64_encode(hash_hmac('sha256', "msg_1.{$timestamp}.{$body}", $key, true)),
        ], content: $body);
    }

    /**
     * An SNS message signed the way Amazon signs it (version 2: SHA-256 over the fields in order).
     *
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $tamper  changed after signing
     */
    private function sns(\OpenSSLAsymmetricKey $key, array $fields, array $tamper = []): TestResponse
    {
        $message = $fields + [
            'Type' => 'Notification',
            'MessageId' => 'sns-message-1',
            'TopicArn' => self::TOPIC,
            'Timestamp' => now()->toIso8601ZuluString(),
            'SignatureVersion' => '2',
            'SigningCertURL' => 'https://sns.eu-west-1.amazonaws.com/SimpleNotificationService-test.pem',
        ];

        $order = $message['Type'] === 'Notification' ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'] : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        $signed = implode('', array_map(fn (string $field): string => isset($message[$field]) ? $field."\n".$message[$field]."\n" : '', $order));

        openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256);

        return $this->call('POST', '/webhooks/mail/ses', server: ['CONTENT_TYPE' => 'text/plain; charset=UTF-8'], content: (string) json_encode($tamper + $message + ['Signature' => base64_encode($signature)]));
    }

    /**
     * @return array{string, \OpenSSLAsymmetricKey}
     */
    private function certificate(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $request = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1), $certificate);

        return [$certificate, $key];
    }
}
