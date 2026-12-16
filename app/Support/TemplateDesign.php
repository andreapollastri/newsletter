<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The design of a template made in the gallery: what the Design panel of the template editor changes,
 * without touching any HTML. The template's HTML is drawn from it (StarterTemplates::html()), and the
 * blocks of the messages that use the template take its colours and fonts (theme()).
 *
 *   layout        which gallery layout draws the frame                     (StarterTemplates)
 *   mode          light, dark or auto: auto follows the reader's dark mode  (EmailTheme)
 *   colours       primary, secondary, and the light background, surface, text
 *   dark          the dark background, surface and text
 *   font          the text font; heading_font the font of headings and the name
 *   radius        the corners, 0–32 pixels
 *   logo_url      the logo (empty: the name of the organisation); logo_height its height
 *   tagline       a short line next to the name: "Weekly notes on coffee"
 *   show_web_link "View in browser" above the message
 *   social        links to the organisation's pages, by network
 *   footer_note   a few words above the address: why the reader gets this email
 *
 * A design is stored as it is given once checked; normalise() puts back what is missing or wrong in a
 * stored one, so that an older design keeps working when the design gains a new part.
 *
 * @phpstan-type Design array{layout: string, mode: string, colours: array{primary: string, secondary: string, background: string, surface: string, text: string}, dark: array{background: string, surface: string, text: string}, font: string, heading_font: string, radius: int, logo_url: string, logo_height: int, tagline: string, show_web_link: bool, social: array<string, string>, footer_note: string}
 */
final class TemplateDesign
{
    public const array COLOURS = ['primary', 'secondary', 'background', 'surface', 'text'];

    public const array DARK_COLOURS = ['background', 'surface', 'text'];

    /** Networks a footer links to, in the order they are shown. */
    public const array SOCIAL = ['website', 'instagram', 'facebook', 'linkedin', 'x', 'youtube', 'tiktok'];

    private const string HEX = '/^#[0-9a-fA-F]{6}$/';

    /**
     * Where a layout starts: the brand kit, then what the layout prefers (a dark appearance, a serif).
     *
     * @param  array{accent: string, secondary?: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}|null  $brand
     * @return Design
     */
    public static function defaults(string $layout, ?array $brand = null): array
    {
        $brand ??= BrandKit::get();
        $colours = [
            'primary' => $brand['accent'],
            'secondary' => $brand['secondary'] ?? BrandKit::DEFAULTS['secondary'],
            'background' => $brand['background'],
            'surface' => $brand['surface'],
            'text' => $brand['text'],
        ];

        $design = [
            'layout' => StarterTemplates::exists($layout) ? $layout : 'essential',
            'mode' => 'light',
            'colours' => $colours,
            'dark' => EmailTheme::darkFrom($colours['primary']),
            'font' => $brand['font'],
            'heading_font' => $brand['font'],
            'radius' => (int) $brand['radius'],
            'logo_url' => (string) $brand['logo_url'],
            'logo_height' => 40,
            'tagline' => '',
            'show_web_link' => true,
            'social' => [],
            'footer_note' => '',
        ];

        return array_replace_recursive($design, StarterTemplates::preferences($design['layout']));
    }

    /**
     * Validation rules for a design sent by the interface, under `$prefix`.
     *
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = 'design'): array
    {
        $colour = ['required', 'string', 'regex:'.self::HEX];
        $font = ['required', 'string', Rule::in(array_keys(BrandKit::FONTS))];

        return [
            $prefix => ['array'],
            "{$prefix}.layout" => ['required', 'string', Rule::in(array_keys(StarterTemplates::catalogue()))],
            "{$prefix}.mode" => ['required', 'string', Rule::in(EmailTheme::MODES)],
            "{$prefix}.colours" => ['required', 'array:'.implode(',', self::COLOURS)],
            ...array_combine(array_map(fn (string $key): string => "{$prefix}.colours.{$key}", self::COLOURS), array_fill(0, count(self::COLOURS), $colour)),
            "{$prefix}.dark" => ['required', 'array:'.implode(',', self::DARK_COLOURS)],
            ...array_combine(array_map(fn (string $key): string => "{$prefix}.dark.{$key}", self::DARK_COLOURS), array_fill(0, count(self::DARK_COLOURS), $colour)),
            "{$prefix}.font" => $font,
            "{$prefix}.heading_font" => $font,
            "{$prefix}.radius" => ['required', 'integer', 'min:0', 'max:32'],
            "{$prefix}.logo_url" => ['nullable', 'string', 'url:http,https', 'max:500'],
            "{$prefix}.logo_height" => ['required', 'integer', 'min:20', 'max:96'],
            "{$prefix}.tagline" => ['nullable', 'string', 'max:140'],
            "{$prefix}.show_web_link" => ['required', 'boolean'],
            "{$prefix}.social" => ['nullable', 'array:'.implode(',', self::SOCIAL)],
            "{$prefix}.social.*" => ['nullable', 'string', 'url:http,https', 'max:500'],
            "{$prefix}.footer_note" => ['nullable', 'string', 'max:400'],
        ];
    }

    /**
     * A design sent by the interface — or only some of it — completed from the defaults of its
     * layout, checked, and put in the shape that is stored.
     *
     * @param  array<string, mixed>  $input
     * @return Design
     */
    public static function validate(array $input, ?string $layout = null): array
    {
        $layout ??= is_string($input['layout'] ?? null) ? $input['layout'] : 'essential';
        // A list (the social links of an empty form arrive as []) replaces, never merges.
        $design = array_replace(self::defaults($layout), $input);
        foreach (['colours', 'dark'] as $group) {
            $design[$group] = array_replace(self::defaults($layout)[$group], is_array($input[$group] ?? null) ? $input[$group] : []);
        }
        $design['layout'] = $layout;

        Validator::make(['design' => $design], self::rules())->validate();

        return self::normalise($design);
    }

    /**
     * A stored design, with what is missing or not as it should be taken from the defaults of its
     * layout: a design edited by hand in the database never ends up inside a style.
     *
     * @param  array<array-key, mixed>  $design
     * @return Design
     */
    public static function normalise(array $design): array
    {
        $layout = is_string($design['layout'] ?? null) && StarterTemplates::exists($design['layout']) ? $design['layout'] : 'essential';
        $defaults = self::defaults($layout);
        $colour = fn (mixed $value, string $fallback): string => is_string($value) && preg_match(self::HEX, $value) === 1 ? strtolower($value) : $fallback;
        $text = fn (mixed $value, int $max): string => is_string($value) ? mb_substr(trim($value), 0, $max) : '';
        $url = fn (mixed $value): string => is_string($value) && preg_match('#^https?://[^\s"\'<>]+$#i', $value) === 1 ? mb_substr($value, 0, 500) : '';
        $font = fn (mixed $value, string $fallback): string => is_string($value) && isset(BrandKit::FONTS[$value]) ? $value : $fallback;

        $colours = is_array($design['colours'] ?? null) ? $design['colours'] : [];
        $dark = is_array($design['dark'] ?? null) ? $design['dark'] : [];
        $social = is_array($design['social'] ?? null) ? $design['social'] : [];

        return [
            'layout' => $layout,
            'mode' => in_array($design['mode'] ?? null, EmailTheme::MODES, true) ? $design['mode'] : $defaults['mode'],
            'colours' => array_combine(self::COLOURS, array_map(fn (string $key): string => $colour($colours[$key] ?? null, $defaults['colours'][$key]), self::COLOURS)),
            'dark' => array_combine(self::DARK_COLOURS, array_map(fn (string $key): string => $colour($dark[$key] ?? null, $defaults['dark'][$key]), self::DARK_COLOURS)),
            'font' => $font($design['font'] ?? null, $defaults['font']),
            'heading_font' => $font($design['heading_font'] ?? null, $defaults['heading_font']),
            'radius' => is_numeric($design['radius'] ?? null) ? max(0, min(32, (int) $design['radius'])) : $defaults['radius'],
            'logo_url' => array_key_exists('logo_url', $design) ? $url($design['logo_url']) : $defaults['logo_url'],
            'logo_height' => is_numeric($design['logo_height'] ?? null) ? max(20, min(96, (int) $design['logo_height'])) : $defaults['logo_height'],
            'tagline' => $text($design['tagline'] ?? '', 140),
            'show_web_link' => array_key_exists('show_web_link', $design) ? (bool) $design['show_web_link'] : $defaults['show_web_link'],
            'social' => array_filter(array_map(fn (string $network): string => $url($social[$network] ?? null), array_combine(self::SOCIAL, self::SOCIAL)), fn (string $link): bool => $link !== ''),
            'footer_note' => $text($design['footer_note'] ?? '', 400),
        ];
    }

    /**
     * The theme of a design: what the template and the blocks inside it are drawn with.
     *
     * @param  Design  $design
     * @return array<string, mixed>
     */
    public static function theme(array $design): array
    {
        return EmailTheme::make(
            $design['mode'],
            $design['colours'],
            $design['dark'],
            BrandKit::fontStack(['font' => $design['font']]),
            BrandKit::fontStack(['font' => $design['heading_font']]),
            $design['radius'],
            strtolower(BrandKit::get()['surface']),
        );
    }

    /**
     * What the interface needs to offer the choices of a design.
     *
     * @return array{layouts: list<array{key: string, name: string, description: string}>, fonts: list<array{key: string, stack: string}>, social: list<string>, modes: list<string>, brand: array{colours: array<string, string>, dark: array<string, string>}}
     */
    public static function options(): array
    {
        $brand = self::defaults('essential');

        return [
            'layouts' => collect(StarterTemplates::catalogue())->map(fn (array $layout, string $key): array => ['key' => $key] + $layout)->values()->all(),
            'fonts' => collect(BrandKit::FONTS)->map(fn (string $stack, string $key): array => ['key' => $key, 'stack' => $stack])->values()->all(),
            'social' => self::SOCIAL,
            'modes' => EmailTheme::MODES,
            // The colours a design takes back with "Brand kit".
            'brand' => ['colours' => $brand['colours'], 'dark' => $brand['dark']],
        ];
    }
}
