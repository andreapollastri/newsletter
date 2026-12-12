<?php

namespace App\Support;

/**
 * The kinds of mail provider newsletters can leave through: every transport Laravel's mailer
 * knows, plus Brevo through its Symfony transport. Each one says which fields it needs, how they
 * become the configuration of a Laravel mailer, and how — if at all — it reports bounces with a
 * webhook. Any of them can also have its bounces read from a mailbox over IMAP or POP3.
 */
final class MailDrivers
{
    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::definitions());
    }

    public static function exists(string $driver): bool
    {
        return array_key_exists($driver, self::definitions());
    }

    /**
     * Everything the settings page needs to draw the form of each driver.
     *
     * @return list<array{id: string, name: string, description: string, docs: string|null, fields: list<array<string, mixed>>, webhook: array{field: array<string, mixed>|null, hint: string}|null, testing: bool}>
     */
    public static function all(): array
    {
        $catalogue = [];

        foreach (self::definitions() as $id => $definition) {
            $catalogue[] = ['id' => $id] + $definition;
        }

        return $catalogue;
    }

    /**
     * @return array{name: string, description: string, docs: string|null, fields: list<array<string, mixed>>, webhook: array{field: array<string, mixed>|null, hint: string}|null, testing: bool}|null
     */
    public static function definition(string $driver): ?array
    {
        return self::definitions()[$driver] ?? null;
    }

    public static function name(string $driver): string
    {
        return self::definitions()[$driver]['name'] ?? $driver;
    }

    /**
     * Whether the provider can tell about bounces by calling a webhook of this application.
     */
    public static function hasWebhook(string $driver): bool
    {
        return (self::definitions()[$driver]['webhook'] ?? null) !== null;
    }

    /**
     * The secret that proves a webhook call comes from the provider, when the provider has one.
     *
     * @return array<string, mixed>|null
     */
    public static function webhookField(string $driver): ?array
    {
        return self::definitions()[$driver]['webhook']['field'] ?? null;
    }

    /**
     * The configuration of a Laravel mailer (as in config/mail.php) for a driver and its saved fields.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function mailerConfig(string $driver, array $settings): array
    {
        $value = fn (string $key, mixed $default = null): mixed => filled($settings[$key] ?? null) ? $settings[$key] : $default;

        return match ($driver) {
            'smtp' => array_filter([
                'transport' => 'smtp',
                'host' => $value('host'),
                'port' => (int) $value('port', 587),
                'username' => $value('username'),
                'password' => $value('password'),
                // smtps is TLS from the first byte (usually port 465); smtp upgrades with STARTTLS.
                'scheme' => $value('security') === 'tls' ? 'smtps' : 'smtp',
                'auto_tls' => $value('security', 'auto') !== 'none',
                'require_tls' => $value('security') === 'starttls',
                'verify_peer' => $value('verify_peer', 'yes') !== 'no',
                'local_domain' => $value('local_domain', config('mail.mailers.smtp.local_domain')),
                'timeout' => 30,
            ], fn (mixed $item): bool => $item !== null),
            'sendmail' => ['transport' => 'sendmail', 'path' => $value('path', '/usr/sbin/sendmail -bs -i')],
            'ses', 'ses-v2' => array_filter([
                'transport' => $driver,
                'key' => $value('key'),
                'secret' => $value('secret'),
                'region' => $value('region', 'us-east-1'),
                'options' => filled($value('configuration_set')) ? ['ConfigurationSetName' => $value('configuration_set')] : null,
            ], fn (mixed $item): bool => $item !== null),
            'mailgun' => [
                'transport' => 'mailgun',
                'domain' => $value('domain'),
                'secret' => $value('secret'),
                'endpoint' => $value('endpoint', 'api.mailgun.net'),
                'scheme' => 'https',
            ],
            'postmark' => array_filter([
                'transport' => 'postmark',
                'token' => $value('token'),
                'message_stream_id' => $value('message_stream_id'),
            ], fn (mixed $item): bool => $item !== null),
            'resend' => ['transport' => 'resend', 'key' => $value('key')],
            'brevo' => ['transport' => 'brevo', 'key' => $value('key')],
            'cloudflare' => ['transport' => 'cloudflare', 'account_id' => $value('account_id'), 'key' => $value('key')],
            'log' => array_filter(['transport' => 'log', 'channel' => $value('channel')], fn (mixed $item): bool => $item !== null),
            default => throw new \InvalidArgumentException("Unknown mail driver [{$driver}]."),
        };
    }

    /**
     * @return array<string, array{name: string, description: string, docs: string|null, fields: list<array<string, mixed>>, webhook: array{field: array<string, mixed>|null, hint: string}|null, testing: bool}>
     */
    private static function definitions(): array
    {
        $awsFields = [
            ['key' => 'key', 'label' => __('Access key ID'), 'type' => 'text', 'required' => true],
            ['key' => 'secret', 'label' => __('Secret access key'), 'type' => 'secret', 'required' => true],
            ['key' => 'region', 'label' => __('Region'), 'type' => 'text', 'required' => true, 'placeholder' => 'eu-south-1', 'hint' => __('Where the identities are verified: eu-south-1 is Milan, eu-central-1 Frankfurt, eu-west-1 Ireland.')],
            ['key' => 'configuration_set', 'label' => __('Configuration set'), 'type' => 'text', 'hint' => __('Optional. The one that publishes bounces and complaints to Amazon SNS.')],
        ];

        $sesWebhook = [
            'field' => ['key' => 'topic_arn', 'label' => __('ARN of the SNS topic'), 'type' => 'text', 'required' => true, 'placeholder' => 'arn:aws:sns:eu-south-1:123456789012:newsletter'],
            'hint' => __('Have the configuration set publish bounces, complaints and deliveries to an SNS topic, and subscribe the address above to it over HTTPS: the subscription is confirmed by itself, and only messages signed by Amazon for this topic are accepted.'),
        ];

        return [
            'smtp' => [
                'name' => 'SMTP',
                'description' => __('Any mail server: your own, the one of your hosting, Gmail, Microsoft 365, Mailjet, SendPulse…'),
                'docs' => null,
                'fields' => [
                    ['key' => 'host', 'label' => __('Server'), 'type' => 'text', 'required' => true, 'placeholder' => 'smtp.example.com'],
                    ['key' => 'port', 'label' => __('Port'), 'type' => 'number', 'required' => true, 'default' => 587],
                    ['key' => 'security', 'label' => __('Encryption'), 'type' => 'select', 'default' => 'auto', 'options' => [
                        ['value' => 'auto', 'label' => __('STARTTLS when the server offers it')],
                        ['value' => 'starttls', 'label' => __('STARTTLS, always')],
                        ['value' => 'tls', 'label' => __('SSL/TLS from the start (port 465)')],
                        ['value' => 'none', 'label' => __('None')],
                    ]],
                    ['key' => 'username', 'label' => __('Username'), 'type' => 'text'],
                    ['key' => 'password', 'label' => __('Password'), 'type' => 'secret'],
                    ['key' => 'verify_peer', 'label' => __('Certificate of the server'), 'type' => 'select', 'default' => 'yes', 'options' => [
                        ['value' => 'yes', 'label' => __('Checked (recommended)')],
                        ['value' => 'no', 'label' => __('Not checked: for a self-signed certificate')],
                    ]],
                    ['key' => 'local_domain', 'label' => __('Name given to the server (HELO)'), 'type' => 'text', 'hint' => __('Optional. The domain of this installation is used otherwise.')],
                ],
                'webhook' => null,
                'testing' => false,
            ],
            'ses' => [
                'name' => 'Amazon SES',
                'description' => __('Amazon Simple Email Service, through its SendRawEmail API.'),
                'docs' => 'https://docs.aws.amazon.com/ses/latest/dg/send-email-api.html',
                'fields' => $awsFields,
                'webhook' => $sesWebhook,
                'testing' => false,
            ],
            'ses-v2' => [
                'name' => 'Amazon SES (API v2)',
                'description' => __('Amazon Simple Email Service through the SendEmail API of version 2, which also accepts the list management headers.'),
                'docs' => 'https://docs.aws.amazon.com/ses/latest/APIReference-V2/API_SendEmail.html',
                'fields' => $awsFields,
                'webhook' => $sesWebhook,
                'testing' => false,
            ],
            'resend' => [
                'name' => 'Resend',
                'description' => __('Resend, through its API.'),
                'docs' => 'https://resend.com/docs/dashboard/webhooks/introduction',
                'fields' => [
                    ['key' => 'key', 'label' => __('API key'), 'type' => 'secret', 'required' => true, 'placeholder' => 're_…'],
                ],
                'webhook' => [
                    'field' => ['key' => 'secret', 'label' => __('Signing secret'), 'type' => 'secret', 'required' => true, 'placeholder' => 'whsec_…'],
                    'hint' => __('In Resend under Webhooks: add the address above with the events email.delivered, email.bounced and email.complained, then copy its signing secret here.'),
                ],
                'testing' => false,
            ],
            'mailgun' => [
                'name' => 'Mailgun',
                'description' => __('Mailgun, through its API.'),
                'docs' => 'https://documentation.mailgun.com/docs/mailgun/user-manual/tracking-messages/#webhooks',
                'fields' => [
                    ['key' => 'domain', 'label' => __('Sending domain'), 'type' => 'text', 'required' => true, 'placeholder' => 'mg.example.com'],
                    ['key' => 'secret', 'label' => __('API key'), 'type' => 'secret', 'required' => true],
                    ['key' => 'endpoint', 'label' => __('Region'), 'type' => 'select', 'default' => 'api.mailgun.net', 'options' => [
                        ['value' => 'api.mailgun.net', 'label' => __('United States')],
                        ['value' => 'api.eu.mailgun.net', 'label' => __('European Union')],
                    ]],
                ],
                'webhook' => [
                    'field' => ['key' => 'signing_key', 'label' => __('HTTP webhook signing key'), 'type' => 'secret', 'required' => true],
                    'hint' => __('In Mailgun under Sending → Webhooks: point the delivered, permanent failure and spam complaint events to the address above, and copy the signing key here.'),
                ],
                'testing' => false,
            ],
            'postmark' => [
                'name' => 'Postmark',
                'description' => __('Postmark, through its API.'),
                'docs' => 'https://postmarkapp.com/developer/webhooks/webhooks-overview',
                'fields' => [
                    ['key' => 'token', 'label' => __('Server API token'), 'type' => 'secret', 'required' => true],
                    ['key' => 'message_stream_id', 'label' => __('Message stream'), 'type' => 'text', 'placeholder' => 'broadcast', 'hint' => __('Postmark wants newsletters on a broadcast stream. Empty means the default transactional stream.')],
                ],
                'webhook' => [
                    'field' => ['key' => 'token', 'label' => __('Credentials of the webhook'), 'type' => 'secret', 'required' => false, 'hint' => __('Optional: the address is already a secret. If you set a password (basic authentication) or an X-Webhook-Token header at Postmark, write it here and calls without it are refused.')],
                    'hint' => __('In Postmark, on the message stream under Webhooks: add the address above with the Delivery, Bounce and Spam complaint events.'),
                ],
                'testing' => false,
            ],
            'brevo' => [
                'name' => 'Brevo',
                'description' => __('Brevo (formerly Sendinblue), through its API.'),
                'docs' => 'https://developers.brevo.com/docs/transactional-webhooks',
                'fields' => [
                    ['key' => 'key', 'label' => __('API key'), 'type' => 'secret', 'required' => true, 'placeholder' => 'xkeysib-…'],
                ],
                'webhook' => [
                    'field' => null,
                    'hint' => __('In Brevo under Transactional → Settings → Webhooks: add the address above with the events delivered, hard bounce, soft bounce, invalid email and complaint. The address is the secret: keep it to yourself.'),
                ],
                'testing' => false,
            ],
            'cloudflare' => [
                'name' => 'Cloudflare',
                'description' => __('Cloudflare Email Service, through its API.'),
                'docs' => 'https://developers.cloudflare.com/email-service/',
                'fields' => [
                    ['key' => 'account_id', 'label' => __('Account ID'), 'type' => 'text', 'required' => true],
                    ['key' => 'key', 'label' => __('API token'), 'type' => 'secret', 'required' => true],
                ],
                'webhook' => null,
                'testing' => false,
            ],
            'sendmail' => [
                'name' => 'Sendmail',
                'description' => __('The mail program of this server (sendmail, Postfix, Exim).'),
                'docs' => null,
                'fields' => [
                    ['key' => 'path', 'label' => __('Command'), 'type' => 'text', 'required' => true, 'default' => '/usr/sbin/sendmail -bs -i'],
                ],
                'webhook' => null,
                'testing' => false,
            ],
            'log' => [
                'name' => __('Log (for testing)'),
                'description' => __('Sends nothing: every email is written to the application log. For trying things out, never for real sending.'),
                'docs' => null,
                'fields' => [
                    ['key' => 'channel', 'label' => __('Log channel'), 'type' => 'text', 'hint' => __('Optional. The default channel is used otherwise.')],
                ],
                'webhook' => null,
                'testing' => true,
            ],
        ];
    }
}
