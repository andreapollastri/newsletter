<?php

namespace App\Http\Controllers;

use App\Models\MailProvider;
use App\Services\DeliveryEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifications from mail providers about emails already sent. Each endpoint works only when its
 * secret is configured, checks that the call really comes from the provider, and answers 2xx for
 * anything it understood — including events about emails it does not know — so that the provider
 * does not keep repeating them.
 *
 * There are two kinds of address: /webhooks/mail/{driver}, with the secret in the environment
 * (config/newsletter.php), and /webhooks/mail/{driver}/{token}, one for each provider saved in
 * Administration → Mail providers, with the secret saved there. The token in the address is a secret too.
 */
class MailWebhookController extends Controller
{
    private const int TOLERANCE_SECONDS = 300;

    public function __construct(private readonly DeliveryEvents $events) {}

    /**
     * Resend signs with Svix: HMAC-SHA256 of "id.timestamp.body" with the endpoint's secret.
     */
    public function resend(Request $request): Response
    {
        return $this->receiveResend($request, (string) config('newsletter.webhooks.resend.secret'));
    }

    /**
     * The address of one provider of Administration → Mail providers: its secret is the one saved with it.
     */
    public function provider(Request $request, string $driver, string $token): Response
    {
        $provider = MailProvider::query()
            ->where('webhook_token', $token)
            ->where('driver', $driver)
            ->where('bounces', MailProvider::BOUNCES_WEBHOOK)
            ->first();

        abort_if($provider === null, 404);

        $secret = (string) $provider->webhookSecret();

        return match ($driver) {
            'resend' => $this->receiveResend($request, $secret),
            'postmark' => $this->receivePostmark($request, $secret, optional: true),
            'mailgun' => $this->receiveMailgun($request, $secret),
            'ses', 'ses-v2' => $this->receiveSes($request, $secret),
            'brevo' => $this->receiveBrevo($request),
            default => abort(404),
        };
    }

    private function receiveResend(Request $request, string $secret): Response
    {
        abort_if($secret === '', 404);

        $id = (string) $request->header('svix-id');
        $timestamp = (string) $request->header('svix-timestamp');
        $key = base64_decode(preg_replace('/^whsec_/', '', $secret) ?? '', true);

        abort_unless($key !== false && $key !== '' && $id !== '' && $this->recent($timestamp), 401);

        $expected = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$request->getContent(), $key, true));
        $given = array_map(fn (string $part): string => preg_replace('/^v1,/', '', $part) ?? '', explode(' ', (string) $request->header('svix-signature')));

        abort_unless(array_any($given, fn (string $signature): bool => hash_equals($expected, $signature)), 401);

        $send = $this->events->find($request->input('data.email_id'));

        if ($send !== null) {
            match ($request->input('type')) {
                'email.delivered' => $this->events->delivered($send, $this->time($request->input('created_at'))),
                'email.bounced' => $this->events->bounced($send, strcasecmp((string) $request->input('data.bounce.type', 'Permanent'), 'Permanent') === 0, (string) $request->input('data.bounce.message')),
                'email.complained' => $this->events->complained($send),
                default => null,
            };
        }

        return response()->noContent();
    }

    /**
     * Postmark does not sign its calls: it sends the credentials or the header set on the webhook.
     */
    public function postmark(Request $request): Response
    {
        return $this->receivePostmark($request, (string) config('newsletter.webhooks.postmark.token'));
    }

    /**
     * @param  bool  $optional  the address of a saved provider is a secret already: the token is an extra
     */
    private function receivePostmark(Request $request, string $token, bool $optional = false): Response
    {
        abort_if($token === '' && ! $optional, 404);

        if ($token !== '') {
            $given = (string) ($request->header('X-Webhook-Token') ?? $request->getPassword());
            abort_unless($given !== '' && hash_equals($token, $given), 401);
        }

        $send = $this->events->find($request->input('MessageID'));

        if ($send !== null) {
            $type = (string) $request->input('Type');

            match ($request->input('RecordType')) {
                'Delivery' => $this->events->delivered($send, $this->time($request->input('DeliveredAt'))),
                'SpamComplaint' => $this->events->complained($send),
                // "Transient" is a delay Postmark is still retrying, not a bounce.
                'Bounce' => $type === 'Transient' ? null : $this->events->bounced(
                    $send,
                    in_array($type, ['HardBounce', 'BadEmailAddress', 'ManuallyDeactivated'], true) || $request->boolean('Inactive'),
                    trim($request->input('Description').' '.$request->input('Details')),
                ),
                default => null,
            };
        }

        return response()->noContent();
    }

    /**
     * Mailgun signs timestamp and token with the account's webhook signing key.
     */
    public function mailgun(Request $request): Response
    {
        return $this->receiveMailgun($request, (string) config('newsletter.webhooks.mailgun.signing_key'));
    }

    private function receiveMailgun(Request $request, string $signingKey): Response
    {
        abort_if($signingKey === '', 404);

        $timestamp = (string) $request->input('signature.timestamp');
        $token = (string) $request->input('signature.token');

        abort_unless($token !== '' && $this->recent($timestamp), 401);
        abort_unless(hash_equals(hash_hmac('sha256', $timestamp.$token, $signingKey), (string) $request->input('signature.signature')), 401);

        // A token is good once: a recorded call cannot be played again.
        abort_unless(Cache::add('mailgun-webhook:'.hash('sha256', $token), true, self::TOLERANCE_SECONDS * 2), 401);

        $send = $this->events->find($request->input('event-data.message.headers.message-id'));

        if ($send !== null) {
            $status = trim($request->input('event-data.delivery-status.code').' '.($request->input('event-data.delivery-status.message') ?: $request->input('event-data.delivery-status.description')));

            match ($request->input('event-data.event')) {
                'delivered' => $this->events->delivered($send, $this->time($request->input('event-data.timestamp'))),
                'complained' => $this->events->complained($send),
                // A temporary failure is retried by Mailgun; the permanent one is the bounce.
                'failed' => $request->input('event-data.severity') === 'permanent' ? $this->events->bounced($send, true, $status) : null,
                default => null,
            };
        }

        return response()->noContent();
    }

    /**
     * Amazon SES reports through an SNS topic. SNS signs every message with a certificate served by
     * Amazon; the first message asks to confirm the subscription, which is done for the configured
     * topic only.
     */
    public function ses(Request $request): Response
    {
        return $this->receiveSes($request, (string) config('newsletter.webhooks.ses.topic_arn'));
    }

    private function receiveSes(Request $request, string $topic): Response
    {
        abort_if($topic === '', 404);

        $message = json_decode($request->getContent(), true);

        abort_unless(is_array($message) && ($message['TopicArn'] ?? null) === $topic && $this->signedBySns($message), 401);

        if (($message['Type'] ?? null) === 'SubscriptionConfirmation') {
            if ($this->isAmazonUrl($message['SubscribeURL'] ?? null)) {
                Http::timeout(10)->get($message['SubscribeURL']);
            }

            return response()->noContent();
        }

        $event = json_decode((string) ($message['Message'] ?? ''), true);
        $send = is_array($event) ? $this->events->find($event['mail']['messageId'] ?? null) : null;

        if ($send !== null) {
            match ($event['eventType'] ?? $event['notificationType'] ?? null) {
                'Delivery' => $this->events->delivered($send, $this->time($event['delivery']['timestamp'] ?? null)),
                'Complaint' => $this->events->complained($send),
                'Bounce' => $this->events->bounced(
                    $send,
                    ($event['bounce']['bounceType'] ?? null) === 'Permanent',
                    trim(($event['bounce']['bounceSubType'] ?? '').' '.($event['bounce']['bouncedRecipients'][0]['diagnosticCode'] ?? '')),
                ),
                default => null,
            };
        }

        return response()->noContent();
    }

    /**
     * Brevo does not sign its calls: the address of the provider, which only Brevo knows, is the
     * proof. One call may carry one event or a list of them.
     */
    private function receiveBrevo(Request $request): Response
    {
        $events = $request->json()->all();
        $events = array_is_list($events) ? $events : [$events];

        foreach (array_slice($events, 0, 100) as $event) {
            if (! is_array($event) || ($send = $this->events->find($event['message-id'] ?? null)) === null) {
                continue;
            }

            $reason = (string) ($event['reason'] ?? '');

            match ($event['event'] ?? null) {
                'delivered' => $this->events->delivered($send, $this->time($event['ts_event'] ?? $event['date'] ?? null)),
                'hard_bounce', 'invalid_email' => $this->events->bounced($send, true, $reason),
                'soft_bounce' => $this->events->bounced($send, false, $reason),
                'spam', 'complaint' => $this->events->complained($send),
                default => null,
            };
        }

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function signedBySns(array $message): bool
    {
        $keys = ($message['Type'] ?? null) === 'Notification'
            ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

        $signed = '';

        foreach ($keys as $key) {
            if (isset($message[$key]) && is_string($message[$key])) {
                $signed .= $key."\n".$message[$key]."\n";
            }
        }

        $certificateUrl = $message['SigningCertURL'] ?? null;
        $signature = base64_decode((string) ($message['Signature'] ?? ''), true);

        if (! $this->isAmazonUrl($certificateUrl) || ! str_ends_with((string) parse_url($certificateUrl, PHP_URL_PATH), '.pem') || $signature === false || ! $this->recent((string) strtotime((string) ($message['Timestamp'] ?? '')), 3600)) {
            return false;
        }

        try {
            $certificate = Cache::remember('sns-certificate:'.hash('sha256', $certificateUrl), now()->addDay(), fn (): string => Http::timeout(10)->get($certificateUrl)->throw()->body());
            $publicKey = openssl_pkey_get_public($certificate);

            return $publicKey !== false
                && openssl_verify($signed, $signature, $publicKey, ($message['SignatureVersion'] ?? '1') === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1) === 1;
        } catch (Throwable $e) {
            Log::warning('The certificate of an Amazon SNS message could not be read.', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** Certificates and confirmation links are followed only on Amazon's own SNS hosts, over HTTPS. */
    private function isAmazonUrl(mixed $url): bool
    {
        return is_string($url)
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', (string) parse_url($url, PHP_URL_HOST)) === 1;
    }

    private function recent(string $timestamp, int $tolerance = self::TOLERANCE_SECONDS): bool
    {
        return ctype_digit($timestamp) && abs(now()->getTimestamp() - (int) $timestamp) <= $tolerance;
    }

    private function time(mixed $value): ?Carbon
    {
        try {
            return match (true) {
                is_numeric($value) => Carbon::createFromTimestamp((float) $value),
                is_string($value) && $value !== '' => Carbon::parse($value),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }
}
