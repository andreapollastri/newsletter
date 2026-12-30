<?php

namespace App\Services;

use App\Models\MailProvider;
use Aws\Exception\AwsException;
use Aws\Sdk;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

/** Read-only provider figures. Local credit reservations remain independent. */
final class MailProviderUsage
{
    private const array UNAVAILABLE = ['status' => 'unavailable'];

    private const array DENIED = ['status' => 'denied'];

    public static function supports(MailProvider $provider): bool
    {
        return $provider->sends && in_array($provider->driver, ['resend', 'brevo', 'mailgun', 'postmark', 'cloudflare', 'ses', 'ses-v2'], true);
    }

    public function read(MailProvider $provider): array
    {
        $config = $provider->mailerConfig();
        $credential = match ($provider->driver) {
            'postmark' => 'token',
            'mailgun' => 'secret',
            default => 'key',
        };
        if (blank($config[$credential] ?? null) || ($provider->driver === 'cloudflare' && blank($config['account_id'] ?? null))) {
            return self::DENIED;
        }

        $cacheKey = 'mail:usage:'.hash('sha256', serialize($config));

        return Cache::remember($cacheKey, 60, function () use ($config): array {
            try {
                $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);

                return match ($config['transport']) {
                    'resend' => $this->resend($http, $config),
                    'brevo' => $this->brevo($http, $config),
                    'mailgun' => $this->mailgun($http, $config),
                    'postmark' => $this->postmark($http, $config),
                    'cloudflare' => $this->cloudflare($http, $config),
                    'ses', 'ses-v2' => $this->ses($config),
                    default => self::UNAVAILABLE,
                };
            } catch (RequestException $e) {
                return in_array($e->response->status(), [401, 403], true) ? self::DENIED : self::UNAVAILABLE;
            } catch (AwsException $e) {
                return in_array($e->getStatusCode(), [401, 403], true) ? self::DENIED : self::UNAVAILABLE;
            } catch (ConnectionException|\InvalidArgumentException $e) {
                return self::UNAVAILABLE;
            }
        });
    }

    private function resend(PendingRequest $http, array $config): array
    {
        $emails = $http->withToken($config['key'])->get('https://api.resend.com/usage')->throw()->json('emails');
        if (! is_array($emails)) {
            return self::UNAVAILABLE;
        }

        $validator = Validator::make(Arr::only($emails, ['daily', 'monthly']), [
            'daily' => 'required|array',
            'monthly' => 'required|array',
            '*.used' => 'required|integer|min:0',
            '*.limit' => 'present|nullable|integer|min:0',
            '*.sent' => 'required|integer|min:0',
            '*.received' => 'required|integer|min:0',
            '*.resets_at' => 'required|date',
        ]);

        return $validator->fails() ? self::UNAVAILABLE : ['status' => 'ok', 'emails' => $validator->validated()];
    }

    private function brevo(PendingRequest $http, array $config): array
    {
        $plans = $http->withHeaders(['api-key' => $config['key']])->get('https://api.brevo.com/v3/account')->throw()->json('plan');
        $metrics = [];
        foreach (is_array($plans) ? $plans : [] as $plan) {
            // SMS plans can also carry creditsType=sendLimit.
            $type = $plan['type'] ?? null;
            if (($plan['creditsType'] ?? null) === 'sendLimit' && in_array($type, ['free', 'subscription', 'payAsYouGo'], true)
                && is_numeric($plan['credits'] ?? null) && $plan['credits'] >= 0) {
                $metrics[] = ['kind' => $type, 'value' => (int) $plan['credits']];
            }
        }

        return $metrics ? ['status' => 'ok', 'metrics' => $metrics] : self::UNAVAILABLE;
    }

    private function ses(array $config): array
    {
        if (empty($config['key']) || empty($config['secret'])) {
            return self::DENIED;
        }

        $options = [
            'version' => 'latest',
            'region' => $config['region'],
            'credentials' => Arr::only($config, ['key', 'secret']),
            'http' => ['connect_timeout' => 2, 'timeout' => 5],
            'retries' => 0,
        ];
        $aws = app(Sdk::class);
        $quota = $config['transport'] === 'ses'
            ? $aws->createSes($options)->getSendQuota()->toArray()
            : $aws->createSesV2($options)->getAccount()['SendQuota'] ?? [];

        $limit = $quota['Max24HourSend'] ?? null;
        if (! is_numeric($limit) || ($limit < 0 && $limit != -1)) {
            return self::UNAVAILABLE;
        }

        return $this->metric('regional', $quota['SentLast24Hours'] ?? null, $limit == -1 ? null : (int) $limit);
    }

    private function mailgun(PendingRequest $http, array $config): array
    {
        $host = $config['endpoint'] === 'api.eu.mailgun.net' ? 'api.eu.mailgun.net' : 'api.mailgun.net';
        $response = $http->withBasicAuth('api', $config['secret'])->get("https://{$host}/v5/accounts/limit/custom/monthly");
        if ($response->status() === 404) {
            // Accounts without a custom ceiling can still report accepted outgoing messages.
            $now = now('UTC');
            $accepted = $http->post("https://{$host}/v1/analytics/metrics", [
                'start' => $now->copy()->startOfMonth()->toRfc2822String(),
                'end' => $now->toRfc2822String(),
                'metrics' => ['accepted_outgoing_count'],
                'include_aggregates' => true,
            ])->throw()->json('aggregates.metrics.accepted_outgoing_count');

            return $this->metric('accepted', $accepted);
        }
        $limit = $response->throw()->json('limit');

        return is_numeric($limit) && $limit >= 0
            ? $this->metric('monthlyLimit', $response->json('current'), (int) $limit)
            : self::UNAVAILABLE;
    }

    private function postmark(PendingRequest $http, array $config): array
    {
        $today = now('America/New_York');
        $sent = $http->withHeaders(['X-Postmark-Server-Token' => $config['token']])
            ->get('https://api.postmarkapp.com/stats/outbound/sends', [
                'fromdate' => $today->copy()->startOfMonth()->toDateString(),
                'todate' => $today->toDateString(),
                'messagestream' => $config['message_stream_id'] ?? 'outbound',
            ])->throw()->json('Sent');

        return $this->metric('stream', $sent);
    }

    private function cloudflare(PendingRequest $http, array $config): array
    {
        $today = now('UTC');
        $response = $http->withToken($config['key'])->post('https://api.cloudflare.com/client/v4/graphql', [
            'query' => <<<'GRAPHQL'
                query Delivered($account: string!, $start: Date!, $end: Date!) {
                  viewer {
                    accounts(filter: { accountTag: $account }) {
                      emailSendingAdaptiveGroups(limit: 1, filter: { date_geq: $start, date_leq: $end, status: "delivered" }) {
                        count
                      }
                    }
                  }
                }
                GRAPHQL,
            'variables' => ['account' => $config['account_id'], 'start' => $today->copy()->startOfMonth()->toDateString(), 'end' => $today->toDateString()],
        ])->throw();

        if ($response->json('errors')) {
            return self::UNAVAILABLE;
        }

        $groups = $response->json('data.viewer.accounts.0.emailSendingAdaptiveGroups');

        return $this->metric('delivered', $groups === [] ? 0 : ($groups[0]['count'] ?? null));
    }

    private function metric(string $kind, mixed $value, ?int $limit = null): array
    {
        if (! is_numeric($value) || $value < 0) {
            return self::UNAVAILABLE;
        }

        return ['status' => 'ok', 'metrics' => [['kind' => $kind, 'value' => (int) $value, 'limit' => $limit]]];
    }
}
