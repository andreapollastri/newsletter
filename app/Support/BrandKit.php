<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;

/**
 * The look of the organisation, set once in Content → Brand kit and used by:
 *
 *  - messages written in blocks (buttons, links, headings, corners, font);
 *  - the templates of the gallery (see StarterTemplates), which start from these colours;
 *  - the public pages: sign-up, confirmation, unsubscribe, preference centre (subscribe/layout.blade.php);
 *  - the emails those pages send: "confirm your subscription" and the link to the preferences.
 *
 * Colours: `accent` is the primary colour (buttons, links, bands), `secondary` the second colour of
 * the brand (second bands, footers, small marks), `background` what surrounds the content, `surface`
 * what lies behind it, `text` headings and paragraphs. Only fonts every mail program has are
 * offered: a web font would not arrive.
 */
final class BrandKit
{
    public const array FONTS = [
        'system' => "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif",
        'arial' => 'Arial, Helvetica, sans-serif',
        'georgia' => "Georgia, 'Times New Roman', Times, serif",
        'verdana' => 'Verdana, Geneva, sans-serif',
        'trebuchet' => "'Trebuchet MS', Tahoma, sans-serif",
        'courier' => "'Courier New', Courier, monospace",
    ];

    public const array DEFAULTS = [
        'accent' => '#2563eb',
        'secondary' => '#0f172a',
        'text' => '#1f2937',
        'background' => '#f3f4f6',
        'surface' => '#ffffff',
        'font' => 'system',
        'radius' => 6,
        'logo_url' => '',
    ];

    /** A brand kit shown instead of the stored one for the length of a preview. */
    private static ?array $preview = null;

    /**
     * @return array{accent: string, secondary: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}
     */
    public static function get(): array
    {
        if (self::$preview !== null) {
            return self::$preview;
        }

        $stored = Settings::get('brand', []);
        $brand = array_intersect_key(is_array($stored) ? $stored : [], self::DEFAULTS) + self::DEFAULTS;

        // What is stored was validated when it was saved, but it ends up inside styles and attributes:
        // anything that is not what it should be — a row edited by hand, say — falls back to the default.
        foreach (['accent', 'secondary', 'text', 'background', 'surface'] as $colour) {
            $brand[$colour] = is_string($brand[$colour]) && preg_match('/^#[0-9a-fA-F]{6}$/', $brand[$colour]) === 1 ? strtolower($brand[$colour]) : self::DEFAULTS[$colour];
        }
        $brand['font'] = is_string($brand['font']) && isset(self::FONTS[$brand['font']]) ? $brand['font'] : self::DEFAULTS['font'];
        $brand['radius'] = max(0, min(32, (int) $brand['radius']));
        $brand['logo_url'] = is_string($brand['logo_url']) && preg_match('#^https?://[^\s"\'<>]+$#i', $brand['logo_url']) === 1 ? $brand['logo_url'] : '';

        return $brand;
    }

    /**
     * Runs `$callback` with a brand kit that is not saved yet in place of the stored one: how the
     * brand kit page shows the public pages before saving.
     *
     * @template T
     *
     * @param  array{accent: string, secondary: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}  $brand
     * @param  callable(): T  $callback
     * @return T
     */
    public static function previewing(array $brand, callable $callback): mixed
    {
        self::$preview = $brand;

        try {
            return $callback();
        } finally {
            self::$preview = null;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{accent: string, secondary: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}
     */
    public static function validate(array $input): array
    {
        $colour = ['required', 'regex:/^#[0-9a-fA-F]{6}$/'];

        $data = Validator::make($input, [
            'accent' => $colour,
            // Optional: a brand kit saved before the second colour existed, or sent by an older form, keeps the default.
            'secondary' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'text' => $colour,
            'background' => $colour,
            'surface' => $colour,
            'font' => ['required', 'in:'.implode(',', array_keys(self::FONTS))],
            'radius' => ['required', 'integer', 'min:0', 'max:32'],
            'logo_url' => ['nullable', 'url:http,https', 'max:500'],
        ])->validate();

        return [
            'accent' => strtolower($data['accent']),
            'secondary' => strtolower($data['secondary'] ?? self::DEFAULTS['secondary']),
            'text' => strtolower($data['text']),
            'background' => strtolower($data['background']),
            'surface' => strtolower($data['surface']),
            'font' => $data['font'],
            'radius' => (int) $data['radius'],
            'logo_url' => (string) ($data['logo_url'] ?? ''),
        ];
    }

    /**
     * @param  array{font: string}  $brand
     */
    public static function fontStack(array $brand): string
    {
        return self::FONTS[$brand['font']] ?? self::FONTS['system'];
    }

    /**
     * Black or white, whichever reads better on the colour (WCAG relative luminance).
     */
    public static function inkOn(string $colour): string
    {
        return self::luminance($colour) > 0.179 ? '#111827' : '#ffffff';
    }

    /**
     * WCAG relative luminance: 0 is black, 1 is white.
     */
    public static function luminance(string $colour): float
    {
        [$red, $green, $blue] = array_map(function (string $channel): float {
            $value = hexdec($channel) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($colour, '#'), 2));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }

    /**
     * Whether white reads better than black on the colour: a dark background.
     */
    public static function isDark(string $colour): bool
    {
        return self::inkOn($colour) === '#ffffff';
    }

    /**
     * `$colour` let through at `$weight` (0–1) over `$base`: how muted text and hairlines are worked
     * out, so that they follow whatever colours are chosen.
     */
    public static function mix(string $colour, string $base, float $weight): string
    {
        $channels = fn (string $hex): array => array_map(hexdec(...), str_split(ltrim($hex, '#'), 2));
        [$over, $under] = [$channels($colour), $channels($base)];

        return '#'.implode('', array_map(
            fn (int|float $top, int|float $bottom): string => str_pad(dechex((int) round($top * $weight + $bottom * (1 - $weight))), 2, '0', STR_PAD_LEFT),
            $over,
            $under,
        ));
    }

    /**
     * Whether the colours of the pages are still the ones the application ships with and there is no
     * logo: only then the public pages follow the reader's light or dark mode.
     *
     * @param  array{background: string, surface: string, text: string, logo_url: string}  $brand
     */
    public static function isUntouched(array $brand): bool
    {
        return $brand['logo_url'] === '' && array_intersect_key($brand, array_flip(['background', 'surface', 'text'])) == array_intersect_key(self::DEFAULTS, array_flip(['background', 'surface', 'text']));
    }
}
