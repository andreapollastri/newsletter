<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;

/**
 * The look shared by what the block editor and the starter templates produce: colours, font, corners
 * and logo. Only fonts every mail program has are offered: a web font would not arrive.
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
        'text' => '#1f2937',
        'background' => '#f3f4f6',
        'surface' => '#ffffff',
        'font' => 'system',
        'radius' => 6,
        'logo_url' => '',
    ];

    /**
     * @return array{accent: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}
     */
    public static function get(): array
    {
        $stored = Settings::get('brand', []);

        return array_intersect_key(is_array($stored) ? $stored : [], self::DEFAULTS) + self::DEFAULTS;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{accent: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}
     */
    public static function validate(array $input): array
    {
        $colour = ['required', 'regex:/^#[0-9a-fA-F]{6}$/'];

        $data = Validator::make($input, [
            'accent' => $colour,
            'text' => $colour,
            'background' => $colour,
            'surface' => $colour,
            'font' => ['required', 'in:'.implode(',', array_keys(self::FONTS))],
            'radius' => ['required', 'integer', 'min:0', 'max:32'],
            'logo_url' => ['nullable', 'url:http,https', 'max:500'],
        ])->validate();

        return [
            'accent' => strtolower($data['accent']),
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
        [$red, $green, $blue] = array_map(function (string $channel): float {
            $value = hexdec($channel) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($colour, '#'), 2));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue > 0.179 ? '#111827' : '#ffffff';
    }
}
