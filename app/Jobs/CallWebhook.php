<?php

namespace App\Jobs;

use App\Models\AutomationRun;
use App\Models\WebhookDelivery;
use App\Support\WebhookTarget;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * One "call a webhook" step, for one person.
 *
 * A POST with a JSON body, signed: `X-Newsletter-Signature: t=<unix time>,v1=<hex>` where the hex is
 * the HMAC-SHA256 of "<unix time>.<body>" with the signing secret of the automation. Any 2xx answer
 * is a delivery. A timeout, a 5xx, 408, 425 or 429 is tried again after 1, 5 and 30 minutes; any
 * other answer means the other side refused, and is not repeated. Redirects are not followed.
 */
class CallWebhook implements ShouldQueue
{
    use Queueable;

    /** Seconds between one attempt and the next. */
    private const array WAITS = [60, 300, 1800];

    public int $tries = 4;

    public int $timeout = 45;

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        $delivery = WebhookDelivery::query()->with(['automation.triggerTag', 'subscriber.tags'])->find($this->deliveryId);

        if ($delivery === null || $delivery->automation === null || $delivery->status !== WebhookDelivery::PENDING) {
            return;
        }

        $delivery->increment('attempts');

        if ($delivery->subscriber === null) {
            $this->giveUp($delivery, __('The subscriber no longer exists.'));

            return;
        }

        // Looked up now, not when the step was written: the address that is checked is the one that is called.
        $target = WebhookTarget::resolve($delivery->url);

        if ($target['problem'] !== null) {
            $this->giveUp($delivery, $target['problem']);

            return;
        }

        $body = (string) json_encode(self::payload($delivery), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = now()->getTimestamp();
        $pinned = filter_var($target['host'], FILTER_VALIDATE_IP) !== false
            ? []
            : ['curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:".(str_contains((string) $target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'])]]];

        try {
            $response = Http::timeout((int) config('newsletter.automation_webhooks.timeout', 10))
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withOptions($pinned)
                ->withHeaders([
                    'User-Agent' => 'Newsletter-Webhook/1.0 (+'.config('app.url').')',
                    'X-Newsletter-Event' => 'automation.webhook',
                    'X-Newsletter-Delivery' => (string) $delivery->id,
                    'X-Newsletter-Signature' => "t={$timestamp},v1=".self::sign($timestamp, $body, (string) $delivery->automation->signing_secret),
                ])
                ->withBody($body, 'application/json')
                ->post($delivery->url);
        } catch (ConnectionException $exception) {
            $this->tryAgainOrGiveUp($delivery, null, Str::limit($exception->getMessage(), 200));

            return;
        }

        if ($response->successful()) {
            $delivery->update(['status' => WebhookDelivery::DELIVERED, 'response_code' => $response->status(), 'error' => null]);

            return;
        }

        $error = __('The other side answered :status.', ['status' => $response->status()]);

        in_array($response->status(), [408, 425, 429], true) || $response->serverError()
            ? $this->tryAgainOrGiveUp($delivery, $response->status(), $error)
            : $this->giveUp($delivery, $error, $response->status());
    }

    /**
     * The hex part of the signature: what the receiver computes again to know the call is ours.
     */
    public static function sign(int $timestamp, string $body, string $secret): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }

    /**
     * What is sent: who the person is, which automation and step, and what let them in.
     *
     * @return array<string, mixed>
     */
    public static function payload(WebhookDelivery $delivery): array
    {
        $automation = $delivery->automation;
        $subscriber = $delivery->subscriber;
        $run = AutomationRun::query()->where('automation_id', $automation->id)->where('subscriber_id', $subscriber->id)->with('event')->first();

        return [
            // The same id on every attempt of the same call: lets the receiver ignore a repeat.
            'id' => $delivery->id,
            'type' => 'automation.webhook',
            'created_at' => $delivery->created_at?->toIso8601String(),
            'automation' => ['id' => $automation->id, 'name' => $automation->name, 'step' => $delivery->step + 1],
            'subscriber' => [
                'id' => $subscriber->id,
                'email' => $subscriber->email,
                'name' => $subscriber->name,
                'status' => $subscriber->status->value,
                'confirmed_at' => $subscriber->confirmed_at?->toIso8601String(),
                'tags' => $subscriber->tags->pluck('name')->sort()->values()->all(),
                'fields' => (object) $subscriber->fields(),
            ],
            'trigger' => match ($automation->trigger) {
                'event' => [
                    'type' => 'event',
                    'event' => $automation->trigger_event,
                    'data' => (object) ($run?->event?->payload ?? []),
                    'received_at' => $run?->event?->created_at?->toIso8601String(),
                ],
                'tag_added' => ['type' => 'tag_added', 'tag' => $automation->triggerTag?->name],
                default => ['type' => 'subscribed'],
            },
        ];
    }

    private function tryAgainOrGiveUp(WebhookDelivery $delivery, ?int $status, string $error): void
    {
        if ($this->attempts() >= $this->tries) {
            $this->giveUp($delivery, $error, $status);

            return;
        }

        $delivery->update(['response_code' => $status, 'error' => $error]);
        $this->release(self::WAITS[$this->attempts() - 1] ?? 1800);
    }

    private function giveUp(WebhookDelivery $delivery, string $error, ?int $status = null): void
    {
        $delivery->update(['status' => WebhookDelivery::FAILED, 'response_code' => $status, 'error' => Str::limit($error, 250)]);
    }
}
