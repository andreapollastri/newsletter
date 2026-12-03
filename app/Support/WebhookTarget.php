<?php

namespace App\Support;

use Closure;

/**
 * Where a "call a webhook" step may post to.
 *
 * The address is typed by somebody in the application and called by the server: without a check it
 * could be pointed at the server itself or at the network around it (the metadata service of a
 * cloud, a database console). So only http and https, no credentials in the address, and — unless
 * NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE is set, for a receiver on the same network — only hosts that
 * resolve to public addresses. The address that was checked is the one that is called.
 */
final class WebhookTarget
{
    /** Stands in for the name lookup in tests: a host name in, a list of addresses out. */
    private static ?Closure $resolver = null;

    /**
     * What is wrong with the address as written, before any name is looked up; null when nothing is.
     */
    public static function problem(mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 500 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return __('A webhook needs a full address, such as https://example.com/hook.');
        }

        $parts = parse_url($url);

        if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return __('A webhook needs a full address, such as https://example.com/hook.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return __('Leave user name and password out of the address of a webhook.');
        }

        $host = trim($parts['host'], '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) !== false && ! self::isAllowed($host)) {
            return __('A webhook cannot point at this server or at a private network.');
        }

        return null;
    }

    /**
     * Looks the host up and returns the address to call, or what is wrong.
     *
     * @return array{ip: ?string, host: string, port: int, problem: ?string}
     */
    public static function resolve(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $port = (int) ($parts['port'] ?? (strtolower((string) ($parts['scheme'] ?? '')) === 'http' ? 80 : 443));
        $answer = fn (?string $ip, ?string $problem): array => ['ip' => $ip, 'host' => $host, 'port' => $port, 'problem' => $problem];

        if (($problem = self::problem($url)) !== null) {
            return $answer(null, $problem);
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::lookUp($host);

        if ($addresses === []) {
            return $answer(null, __('The host of the webhook cannot be found.'));
        }

        // Every address the name answers with must be allowed: one private address among public ones is enough to refuse.
        foreach ($addresses as $address) {
            if (! self::isAllowed($address)) {
                return $answer(null, __('A webhook cannot point at this server or at a private network.'));
            }
        }

        return $answer($addresses[0], null);
    }

    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * @return list<string>
     */
    private static function lookUp(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($host));
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));

        return $addresses !== [] ? $addresses : (gethostbynamel($host) ?: []);
    }

    private static function isAllowed(string $ip): bool
    {
        if (config('newsletter.automation_webhooks.allow_private') === true) {
            return true;
        }

        $packed = @inet_pton($ip);

        if ($packed === false || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        // What the filter above lets through and is still not a public host: multicast, and an IPv4
        // address wrapped for a NAT64 gateway (64:ff9b::/96), which is judged as the address inside.
        if (strlen($packed) === 4) {
            return (ord($packed[0]) & 0xF0) !== 0xE0;
        }

        if (ord($packed[0]) === 0xFF) {
            return false;
        }

        if (str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\x00", 8))) {
            return self::isAllowed((string) inet_ntop(substr($packed, 12)));
        }

        return true;
    }
}
