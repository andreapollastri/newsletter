<?php

namespace App\Support;

/**
 * What a user agent says about the program and the device behind an open or a click, and whether
 * a machine rather than a person made the request.
 *
 * It is a short list of the programs people read email with, not a full parser: what it does not
 * recognise is reported as unknown rather than guessed.
 */
final readonly class UserAgentInfo
{
    public function __construct(
        public ?string $client,
        public ?string $device,
        public ?string $os,
        public bool $machine,
    ) {}

    public static function parse(?string $userAgent, ?string $ip = null): self
    {
        $agent = trim((string) $userAgent);

        if ($agent === '') {
            return new self(null, null, null, self::isAppleRelay($ip));
        }

        return new self(self::client($agent), self::device($agent), self::os($agent), self::isMachine($agent, $ip));
    }

    /**
     * Apple Mail Privacy Protection downloads every image through Apple's proxies as soon as the
     * message arrives, whether or not it is read; link scanners of mail gateways follow links before
     * the person does. Gmail's image proxy is not in the list: it fetches when the person opens.
     */
    private static function isMachine(string $agent, ?string $ip): bool
    {
        if (self::isAppleRelay($ip) && $agent === 'Mozilla/5.0') {
            return true;
        }

        return preg_match('/\b(bot|crawler|spider|scanner|barracuda|proofpoint|mimecast|symantec|trendmicro|fortinet|forcepoint|sophos|safelinks|urldefense|python-requests|curl|wget|okhttp|go-http-client|java\/|headless|phantomjs|preview)\b/i', $agent) === 1;
    }

    /** Apple owns 17.0.0.0/8; its mail proxies answer from there. */
    private static function isAppleRelay(?string $ip): bool
    {
        return $ip !== null && str_starts_with($ip, '17.');
    }

    private static function client(string $agent): ?string
    {
        return match (true) {
            str_contains($agent, 'GoogleImageProxy') => 'Gmail',
            str_contains($agent, 'YahooMailProxy') => 'Yahoo Mail',
            preg_match('/Microsoft Outlook|MSOffice|ms-office/i', $agent) === 1 => 'Outlook',
            str_contains($agent, 'Thunderbird') => 'Thunderbird',
            str_contains($agent, 'Superhuman') => 'Superhuman',
            preg_match('/\bEdg(e|A|iOS)?\//', $agent) === 1 => 'Edge',
            preg_match('/\b(OPR|Opera)\//', $agent) === 1 => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            preg_match('/\b(Firefox|FxiOS)\//', $agent) === 1 => 'Firefox',
            preg_match('/\b(Chrome|CriOS)\//', $agent) === 1 => 'Chrome',
            preg_match('/\bSafari\//', $agent) === 1 => 'Safari',
            preg_match('/\((iPhone|iPad|Macintosh)[^)]*\).*AppleWebKit/', $agent) === 1 => 'Apple Mail',
            default => null,
        };
    }

    private static function device(string $agent): ?string
    {
        return match (true) {
            preg_match('/iPad|Tablet|Android(?!.*Mobile)/i', $agent) === 1 => 'tablet',
            preg_match('/iPhone|iPod|Android.*Mobile|Windows Phone|Mobile/i', $agent) === 1 => 'mobile',
            preg_match('/Windows NT|Macintosh|X11|Linux|CrOS/i', $agent) === 1 => 'desktop',
            default => null,
        };
    }

    private static function os(string $agent): ?string
    {
        return match (true) {
            preg_match('/iPhone|iPad|iPod/', $agent) === 1 => 'iOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            preg_match('/Macintosh|Mac OS X/', $agent) === 1 => 'macOS',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            preg_match('/Linux|X11/', $agent) === 1 => 'Linux',
            default => null,
        };
    }
}
