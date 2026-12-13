<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Bounce mailbox of the environment (optional)
    |--------------------------------------------------------------------------
    |
    | Every provider of Administration → Mail providers can have its own bounce mailbox. This
    | one is for installations configured in .env only: set
    | NEWSLETTER_IMAP_ENABLED=true with host, username and password, and
    | newsletter:process-bounces (every 15 minutes) reads it.
    |
    | Only bounces and complaints are recorded and then handled as `after` says
    | (seen, delete, move to `move_to`, keep); every other message is left as it
    | was, and its body is not even downloaded. Protocol: imap or pop3.
    | Encryption: ssl (or tls: TLS from the start), starttls or none. Set
    | NEWSLETTER_IMAP_VALIDATE_CERT=false for a server with a self-signed
    | certificate.
    |
    */

    'imap' => [
        'enabled' => (bool) env('NEWSLETTER_IMAP_ENABLED', false),
        'protocol' => env('NEWSLETTER_IMAP_PROTOCOL', 'imap'),
        'host' => env('NEWSLETTER_IMAP_HOST'),
        'port' => env('NEWSLETTER_IMAP_PORT', 993),
        'username' => env('NEWSLETTER_IMAP_USERNAME'),
        'password' => env('NEWSLETTER_IMAP_PASSWORD'),
        'encryption' => env('NEWSLETTER_IMAP_ENCRYPTION', 'ssl'),
        'validate_cert' => (bool) env('NEWSLETTER_IMAP_VALIDATE_CERT', true),
        'folder' => env('NEWSLETTER_IMAP_FOLDER', 'INBOX'),
        'after' => env('NEWSLETTER_IMAP_AFTER', 'seen'),
        'move_to' => env('NEWSLETTER_IMAP_MOVE_TO'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tracking Configuration
    |--------------------------------------------------------------------------
    |
    | Enable or disable email tracking (opens and clicks).
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Mailer
    |--------------------------------------------------------------------------
    |
    | The mailer of config/mail.php newsletters go out with while no provider is
    | saved in Administration → Mail providers. Empty means the application's default mailer;
    | "failover" and "roundrobin" work too. Once a provider is saved there,
    | newsletters leave through the providers, and this mailer can be kept as
    | their last resort.
    |
    */

    'mailer' => env('NEWSLETTER_MAILER'),

    /*
    |--------------------------------------------------------------------------
    | Provider webhooks
    |--------------------------------------------------------------------------
    |
    | What the mail provider reports after an email has left: delivered,
    | bounced, marked as spam. Point the provider's webhook to
    | /webhooks/mail/{resend|ses|postmark|mailgun} and set its secret here;
    | an endpoint without a secret answers 404.
    |
    */

    'webhooks' => [
        'resend' => ['secret' => env('NEWSLETTER_RESEND_WEBHOOK_SECRET')],
        'postmark' => ['token' => env('NEWSLETTER_POSTMARK_WEBHOOK_TOKEN')],
        'mailgun' => ['signing_key' => env('NEWSLETTER_MAILGUN_WEBHOOK_SIGNING_KEY')],
        'ses' => ['topic_arn' => env('NEWSLETTER_SES_TOPIC_ARN')],
    ],

    /*
    |--------------------------------------------------------------------------
    | API
    |--------------------------------------------------------------------------
    |
    | Requests per minute each token may make. Answers carry the usual
    | X-RateLimit-* headers; past the limit the API answers 429.
    |
    */

    'api' => [
        'rate_limit' => (int) env('NEWSLETTER_API_RATE_LIMIT', 120),
    ],

    // The MCP server for AI clients (/mcp/newsletter). Off: the address answers 404.
    'mcp' => [
        'enabled' => (bool) env('NEWSLETTER_MCP_ENABLED', true),
    ],

    'tracking' => [
        'enabled' => env('NEWSLETTER_TRACKING_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Rate Limiting
    |--------------------------------------------------------------------------
    |
    | All limits use rolling windows in cache (minute / hour / day). Set any value
    | to 0 to disable that window; the others still apply.
    |
    | Sending checks limits in this order: daily → hourly → per-minute. A send is
    | allowed only if it fits under every enabled cap. The tightest cap determines
    | throughput in practice.
    |
    | When a cap is exceeded, SendNewsletterEmail calls release() with a delay
    | (retry_after); no email is sent and counters are not incremented for that
    | attempt. A low per-minute cap causes frequent short delays; for large blasts,
    | many deployments set per-minute to 0 and rely on per-hour / per-day only.
    |
    | Estimated completion time for messages in "Sending" status (see Message::
    | getEstimatedSendTime) uses the same three values.
    |
    | Env keys: NEWSLETTER_RATE_LIMIT_PER_MINUTE, _PER_HOUR, _PER_DAY
    |
    */

    'rate_limits' => [
        'per_minute' => (int) env('NEWSLETTER_RATE_LIMIT_PER_MINUTE', 0),
        'per_hour' => (int) env('NEWSLETTER_RATE_LIMIT_PER_HOUR', 0),
        'per_day' => (int) env('NEWSLETTER_RATE_LIMIT_PER_DAY', 0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks of automations
    |--------------------------------------------------------------------------
    |
    | A "call a webhook" step posts to an address typed in the application. By default only hosts
    | that resolve to public addresses are called, so that the server cannot be pointed at itself
    | or at the network around it. Set NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE=true when the receiver
    | lives on the same private network. Calls and events older than `keep_days` are removed.
    | (Not to be confused with `webhooks` above: those are the mail provider calling us.)
    |
    */

    'automation_webhooks' => [
        'allow_private' => (bool) env('NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE', false),
        'timeout' => (int) env('NEWSLETTER_WEBHOOKS_TIMEOUT', 10),
        'keep_days' => (int) env('NEWSLETTER_WEBHOOKS_KEEP_DAYS', 90),
    ],

];
