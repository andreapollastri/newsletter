<?php

namespace App\Support;

use App\Models\Template;

/**
 * The colours, fonts and corners an email is drawn with: shared by a template and the blocks of the
 * messages that use it, so that a heading, a button or a quote always fit the frame around them.
 *
 * WHERE A THEME COMES FROM
 * A template made in the gallery keeps its design (see TemplateDesign): its theme comes from there,
 * light, dark or automatic. Any other template — HTML written by hand — gives the blocks the colours of
 * the brand kit, as before.
 *
 * THE THREE APPEARANCES
 *   light  drawn with the light colours;
 *   dark   drawn with the dark colours;
 *   auto   drawn with the light colours, and with the dark ones where the reader's mail program is in
 *          dark mode and lets an email say how it looks there (Apple Mail, Outlook for Mac and iOS,
 *          Thunderbird…). Elsewhere the light colours stay: never something unreadable.
 *
 * Automatic works with classes (`nl-surface`, `nl-text`…) written on the parts that change, and the
 * rules of darkCss() in the <style> of the template: inline styles stay what mail programs read first.
 *
 * @phpstan-type Scheme array{background: string, surface: string, text: string, heading: string, muted: string, line: string, tint: string, link: string, on_background: string, quiet: string}
 * @phpstan-type Theme array{mode: string, font: string, heading_font: string, radius: int, primary: string, on_primary: string, secondary: string, on_secondary: string, background: string, surface: string, text: string, heading: string, muted: string, line: string, tint: string, link: string, on_background: string, quiet: string, dark: Scheme|null, plate: string}
 */
final class EmailTheme
{
    public const array MODES = ['light', 'dark', 'auto'];

    /**
     * The theme of the blocks of a message: the design of its template, or the brand kit.
     *
     * @return Theme
     */
    public static function forTemplate(?Template $template): array
    {
        return is_array($template?->design) ? TemplateDesign::theme(TemplateDesign::normalise($template->design)) : self::fromBrand();
    }

    /**
     * Light colours of the brand kit: how blocks look inside a template written by hand.
     *
     * @param  array{accent: string, secondary?: string, text: string, background?: string, surface?: string, font: string, radius: int}|null  $brand
     * @return Theme
     */
    public static function fromBrand(?array $brand = null): array
    {
        $brand ??= BrandKit::get();
        $font = BrandKit::fontStack($brand);

        return self::make(
            'light',
            ['primary' => $brand['accent'], 'secondary' => $brand['secondary'] ?? BrandKit::DEFAULTS['secondary'], 'background' => $brand['background'] ?? BrandKit::DEFAULTS['background'], 'surface' => $brand['surface'] ?? BrandKit::DEFAULTS['surface'], 'text' => $brand['text']],
            null,
            $font,
            $font,
            (int) $brand['radius'],
            strtolower($brand['surface'] ?? BrandKit::DEFAULTS['surface']),
        );
    }

    /**
     * @param  array{primary: string, secondary: string, background: string, surface: string, text: string}  $light
     * @param  array{background: string, surface: string, text: string}|null  $dark
     * @return Theme
     */
    public static function make(string $mode, array $light, ?array $dark, string $font, string $headingFont, int $radius, string $plate = '#ffffff'): array
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : 'light';
        $dark ??= self::darkFrom($light['primary']);
        $lightScheme = self::scheme($light['primary'], $light['background'], $light['surface'], $light['text']);
        $darkScheme = self::scheme($light['primary'], $dark['background'], $dark['surface'], $dark['text']);

        return ($mode === 'dark' ? $darkScheme : $lightScheme) + [
            'mode' => $mode,
            'font' => $font,
            'heading_font' => $headingFont,
            'radius' => max(0, min(32, $radius)),
            'primary' => strtolower($light['primary']),
            'on_primary' => BrandKit::inkOn($light['primary']),
            'secondary' => strtolower($light['secondary']),
            'on_secondary' => BrandKit::inkOn($light['secondary']),
            'dark' => $mode === 'auto' ? $darkScheme : null,
            // What a logo drawn for light backgrounds sits on where the background is dark.
            'plate' => $plate,
        ];
    }

    /**
     * Dark colours that go with a primary colour: a deep background and a surface a little lighter,
     * both with a hint of the primary, and soft white text.
     *
     * @return array{background: string, surface: string, text: string}
     */
    public static function darkFrom(string $primary): array
    {
        return [
            'background' => BrandKit::mix($primary, '#05070c', 0.1),
            'surface' => BrandKit::mix($primary, '#10131a', 0.1),
            'text' => '#e7eaf0',
        ];
    }

    /**
     * One set of colours and what is worked out from it, so that it always fits: muted text, lines,
     * a tint of the primary, and links that stay readable on the surface whatever the primary.
     *
     * @return Scheme
     */
    public static function scheme(string $primary, string $background, string $surface, string $text): array
    {
        $dark = BrandKit::isDark($surface);
        $onBackground = BrandKit::isDark($background) === BrandKit::isDark($surface) ? $text : BrandKit::inkOn($background);

        return [
            'background' => strtolower($background),
            'surface' => strtolower($surface),
            'text' => strtolower($text),
            'heading' => strtolower($text),
            'muted' => BrandKit::mix($text, $surface, 0.64),
            'line' => BrandKit::mix($text, $surface, $dark ? 0.18 : 0.13),
            'tint' => BrandKit::mix($primary, $surface, $dark ? 0.16 : 0.08),
            'link' => self::readable($primary, $surface),
            'on_background' => strtolower($onBackground),
            'quiet' => BrandKit::mix($onBackground, $background, 0.62),
        ];
    }

    /**
     * `$colour`, or the closest tone of it that reads on `$behind` (contrast of 4.5 at least, the
     * WCAG level for text): a dark blue link on a dark surface becomes a lighter blue.
     */
    public static function readable(string $colour, string $behind): string
    {
        $towards = BrandKit::isDark($behind) ? '#ffffff' : '#000000';

        foreach ([0, 0.15, 0.3, 0.45, 0.6, 0.75] as $step) {
            $candidate = BrandKit::mix($towards, $colour, $step);

            if (self::contrast($candidate, $behind) >= 4.5) {
                return $candidate;
            }
        }

        return BrandKit::inkOn($behind);
    }

    /**
     * WCAG contrast ratio between two colours, from 1 (none) to 21 (black on white).
     */
    public static function contrast(string $first, string $second): float
    {
        [$light, $dark] = [max(BrandKit::luminance($first), BrandKit::luminance($second)), min(BrandKit::luminance($first), BrandKit::luminance($second))];

        return ($light + 0.05) / ($dark + 0.05);
    }

    /**
     * The rules that switch an automatic email to its dark colours. Empty for light and dark emails.
     *
     * @param  Theme  $theme
     */
    public static function darkCss(array $theme): string
    {
        $dark = $theme['dark'];

        if ($dark === null) {
            return '';
        }

        $rules = implode(' ', [
            ".nl-bg { background-color: {$dark['background']} !important; }",
            ".nl-surface { background-color: {$dark['surface']} !important; }",
            ".nl-tint { background-color: {$dark['tint']} !important; }",
            ".nl-text, .nl-text p, .nl-text li, .nl-text td { color: {$dark['text']} !important; }",
            ".nl-heading, .nl-text h1, .nl-text h2, .nl-text h3 { color: {$dark['heading']} !important; }",
            ".nl-muted { color: {$dark['muted']} !important; }",
            ".nl-quiet, .nl-quiet a { color: {$dark['quiet']} !important; }",
            ".nl-on-bg { color: {$dark['on_background']} !important; }",
            ".nl-link, .nl-text a { color: {$dark['link']} !important; }",
            ".nl-line { border-color: {$dark['line']} !important; }",
            ".nl-outline { border-color: {$dark['link']} !important; }",
            ".nl-rule { background-color: {$dark['line']} !important; }",
            ".nl-ink { background-color: {$dark['heading']} !important; }",
            ".nl-ink-line { border-color: {$dark['heading']} !important; }",
            ".nl-plate { background-color: {$theme['plate']} !important; padding: 8px 12px !important; border-radius: {$theme['radius']}px !important; }",
        ]);

        // The media query for the mail programs that follow it; the attributes for Outlook.com, which
        // marks the elements it darkens itself.
        $outlook = implode(' ', [
            "[data-ogsb] .nl-bg { background-color: {$dark['background']} !important; }",
            "[data-ogsb] .nl-surface { background-color: {$dark['surface']} !important; }",
            "[data-ogsc] .nl-text, [data-ogsc] .nl-heading { color: {$dark['text']} !important; }",
            "[data-ogsc] .nl-muted { color: {$dark['muted']} !important; }",
        ]);

        return "@media (prefers-color-scheme: dark) { {$rules} }\n{$outlook}";
    }

    /**
     * What the `color-scheme` meta tags of the email say.
     *
     * @param  Theme  $theme
     */
    public static function colorScheme(array $theme): string
    {
        return match ($theme['mode']) {
            'auto' => 'light dark',
            'dark' => 'dark',
            default => BrandKit::isDark($theme['surface']) ? 'dark' : 'light',
        };
    }
}
