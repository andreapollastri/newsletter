<?php

namespace App\Support;

/**
 * The gallery: twelve templates to start from (Templates → Start from a template).
 *
 * WHAT A TEMPLATE IS
 * The frame around a message: what comes before and after the text. The message goes where the
 * template says {{body}}; the other placeholders ({{organisation_name}}, {{organisation_address}},
 * {{unsubscribe_url}}, {{preferences_url}}, {{view_in_browser_url}}) are filled in when it is sent.
 * Tables and inline styles, a 600-pixel column: what Gmail, Outlook and Apple Mail all draw alike.
 *
 * COLOURS
 * Every template is drawn with five colours. They start from the brand kit (Content → Brand kit)
 * and can be changed one by one in the gallery before the template is added:
 *
 *   primary     buttons, links and the main coloured bands      (brand kit: "Primary")
 *   secondary   second bands, footers, small marks              (brand kit: "Secondary")
 *   background  what surrounds the message                      (brand kit: "Background")
 *   surface     what lies behind the text                       (brand kit: "Surface")
 *   text        headings and paragraphs                         (brand kit: "Text")
 *
 * Four more are worked out from those, so that they always fit: the ink on the primary and on the
 * secondary colour (black or white, whichever reads better), the muted tone of the small print and
 * the hairlines. See palette().
 *
 * AFTER IT IS ADDED
 * The template is ordinary HTML, saved with the templates and edited like any other. It opens with
 * a comment that lists its colours and where each is used: to change one later, search for its
 * value and replace it everywhere. Each part is announced by a comment too (HEADER, BODY, FOOTER).
 *
 * ADDING A TEMPLATE TO THE GALLERY
 * One entry in catalogue(), one arm in rows(), and — only if it should not start from the brand
 * kit — its own colours in PRESETS. Its name and description are translated in lang/*.json.
 */
final class StarterTemplates
{
    /** The colours a template is drawn with, in the order the gallery shows them. */
    public const array COLOURS = ['primary', 'secondary', 'background', 'surface', 'text'];

    /** Colours a template sets by itself instead of taking them from the brand kit. */
    private const array PRESETS = [
        'midnight' => ['background' => '#0b1120', 'surface' => '#111827', 'text' => '#e5e7eb'],
    ];

    /**
     * @return array<string, array{name: string, description: string}>
     */
    public static function catalogue(): array
    {
        return [
            'essential' => ['name' => __('Essential'), 'description' => __('A white card, your logo or name on top. Fits everything.')],
            'banner' => ['name' => __('Banner'), 'description' => __('A band in your colour opens the message.')],
            'announcement' => ['name' => __('Announcement'), 'description' => __('A large coloured opening for news and launches.')],
            'spotlight' => ['name' => __('Spotlight'), 'description' => __('Your colour all around, the message on a card in the middle.')],
            'duo' => ['name' => __('Duo'), 'description' => __('Both your colours: one opens and closes, the other underlines.')],
            'contrast' => ['name' => __('Contrast'), 'description' => __('A light card on your second colour, with a stroke of the first.')],
            'frame' => ['name' => __('Frame'), 'description' => __('A thick border in your colour around the whole message.')],
            'ribbon' => ['name' => __('Ribbon'), 'description' => __('A coloured edge down the left side, like a bookmark.')],
            'masthead' => ['name' => __('Masthead'), 'description' => __('Your name between two rules, like the head of a newspaper.')],
            'digest' => ['name' => __('Digest'), 'description' => __('A sober header with the link to the web copy: for periodic issues.')],
            'letter' => ['name' => __('Letter'), 'description' => __('Almost only text, like an email written by a person.')],
            'midnight' => ['name' => __('Midnight'), 'description' => __('Dark background, light text.')],
        ];
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::catalogue());
    }

    /**
     * The colours a template starts from: the brand kit, except where the template sets its own.
     *
     * @param  array{accent: string, secondary: string, background: string, surface: string, text: string}|null  $brand
     * @return array{primary: string, secondary: string, background: string, surface: string, text: string}
     */
    public static function colours(string $key, ?array $brand = null): array
    {
        $brand ??= BrandKit::get();

        return (self::PRESETS[$key] ?? []) + [
            'primary' => $brand['accent'],
            'secondary' => $brand['secondary'] ?? BrandKit::DEFAULTS['secondary'],
            'background' => $brand['background'],
            'surface' => $brand['surface'],
            'text' => $brand['text'],
        ];
    }

    /**
     * What is kept of colours typed by hand: the five names, six-digit hexadecimal values only.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<string, string>
     */
    public static function onlyColours(array $input): array
    {
        return array_map(
            strtolower(...),
            array_filter(
                array_intersect_key($input, array_flip(self::COLOURS)),
                fn (mixed $value): bool => is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1,
            ),
        );
    }

    /**
     * The five colours plus what is worked out from them.
     *
     * @param  array{primary: string, secondary: string, background: string, surface: string, text: string}  $colours
     * @return array<string, string>
     */
    private static function palette(array $colours): array
    {
        $onBackground = BrandKit::inkOn($colours['background']);

        return $colours + [
            // Black or white, whichever reads better on the colour.
            'on_primary' => BrandKit::inkOn($colours['primary']),
            'on_secondary' => BrandKit::inkOn($colours['secondary']),
            'on_background' => $onBackground,
            // Small print: the text colour let through at 60% over what lies behind it.
            'muted' => BrandKit::mix($colours['text'], $colours['surface'], 0.6),
            'quiet' => BrandKit::mix($onBackground, $colours['background'], 0.6),
            // Hairlines and borders: the text colour at 14% over the surface.
            'line' => BrandKit::mix($colours['text'], $colours['surface'], 0.14),
        ];
    }

    /**
     * The HTML of a template.
     *
     * @param  array{accent: string, secondary?: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}|null  $brand
     * @param  array<string, string>  $colours  Colours chosen in the gallery; the others come from colours().
     */
    public static function html(string $key, ?array $brand = null, array $colours = []): string
    {
        $brand ??= BrandKit::get();
        $c = self::palette(self::onlyColours($colours) + self::colours($key, $brand));
        $font = BrandKit::fontStack($brand);
        $radius = (int) $brand['radius'];

        // Templates without a card sit on the surface colour and are a little narrower.
        $plain = in_array($key, ['letter', 'masthead'], true);
        $page = match (true) {
            $plain => $c['surface'],
            $key === 'spotlight' => $c['primary'],
            $key === 'contrast' => $c['secondary'],
            default => $c['background'],
        };
        $width = $plain ? 560 : 600;
        $scheme = BrandKit::isDark($c['surface']) ? 'dark' : 'light';
        $name = self::catalogue()[$key]['name'] ?? $key;
        $inside = self::rows($key, $c, $font, $radius, (string) $brand['logo_url'], [strtolower($brand['surface']), strtolower($brand['background'])]);

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en" xmlns="http://www.w3.org/1999/xhtml">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="color-scheme" content="{$scheme}">
            <meta name="supported-color-schemes" content="{$scheme}">
            <title>{{organisation_name}}</title>
            <!--
              {$name} — a template from the gallery. It is yours: change whatever you like.

              COLOURS. To change one, search for its value and replace it everywhere in this file.
                primary       {$c['primary']}   bands, links, buttons
                on primary    {$c['on_primary']}   text over the primary colour
                secondary     {$c['secondary']}   second bands, footers, small marks
                on secondary  {$c['on_secondary']}   text over the secondary colour
                background    {$page}   around the message
                surface       {$c['surface']}   behind the text
                text          {$c['text']}   headings and paragraphs
                muted         {$c['muted']}   small print on the surface
                quiet         {$c['quiet']}   small print on the background
                line          {$c['line']}   borders and rules

              FONT. {$font}
              CORNERS. {$radius}px (search for "border-radius").

              PLACEHOLDERS, each written between double curly brackets: body (the message),
              organisation_name, organisation_address, unsubscribe_url, preferences_url,
              view_in_browser_url. Keep the body and the unsubscribe link.
            -->
            <style>
            body { margin: 0; padding: 0; -webkit-text-size-adjust: 100%; }
            img { max-width: 100%; height: auto; }
            h1, h2, h3 { margin: 0 0 12px 0; line-height: 1.25; color: {$c['text']}; }
            p { margin: 0 0 16px 0; }
            a { color: {$c['primary']}; }
            @media (max-width: 620px) { .shell { width: 100% !important; } }
            </style>
            </head>
            <body style="margin:0;padding:0;background-color:{$page};">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{$page}" style="background-color:{$page};">
            <tr><td align="center" style="padding:32px 12px;">
            <table role="presentation" class="shell" width="{$width}" cellpadding="0" cellspacing="0" border="0" style="width:{$width}px;max-width:100%;">
            {$inside}
            </table>
            </td></tr>
            </table>
            </body>
            </html>
            HTML;
    }

    /**
     * The rows of the 600-pixel column: header, body and footer of each template.
     *
     * @param  array<string, string>  $c  The palette: see palette().
     * @param  list<string>  $plate  The surface and background of the brand kit: what its logo was drawn for.
     */
    private static function rows(string $key, array $c, string $font, int $radius, string $logo, array $plate): string
    {
        // The logo of the brand kit, or the name of the organisation written in `$ink`. A logo is drawn
        // for the colours of the brand kit: over any other colour (`$behind`) it sits on a small plate
        // of the kit's surface colour, so that it stays readable whatever the band underneath.
        $identity = function (string $ink, int $size, string $behind) use ($logo, $plate, $font, $radius): string {
            if ($logo === '') {
                return "<span style=\"font-family:{$font};font-size:{$size}px;font-weight:700;color:{$ink};letter-spacing:-0.01em;\">{{organisation_name}}</span>";
            }

            $image = '<img src="'.e($logo).'" alt="{{organisation_name}}" height="40" style="display:inline-block;vertical-align:middle;height:40px;width:auto;max-width:240px;border:0;">';

            return in_array(strtolower($behind), $plate, true)
                ? $image
                : "<span style=\"display:inline-block;background-color:{$plate[0]};border-radius:{$radius}px;padding:8px 14px;line-height:0;\">{$image}</span>";
        };

        // Where the message goes.
        $body = fn (string $padding = '32px 32px 16px 32px'): string => "\n<!-- BODY: the message goes where the body placeholder is -->\n"
            ."<tr><td style=\"padding:{$padding};font-family:{$font};font-size:16px;line-height:1.6;color:{$c['text']};\">{{body}}</td></tr>";

        $link = fn (string $url, string $label, string $colour): string => "<a href=\"{{{$url}}}\" style=\"color:{$colour};text-decoration:underline;\">".e($label).'</a>';

        // Who sends, and the links every newsletter needs.
        $footer = fn (string $colour, string $align = 'center', string $padding = '24px 32px 32px 32px', ?string $fill = null, string $style = ''): string => "\n<!-- FOOTER: who sends, and the links every newsletter needs -->\n"
            ."<tr><td align=\"{$align}\"".($fill === null ? '' : " bgcolor=\"{$fill}\"").' style="'.($fill === null ? '' : "background-color:{$fill};")."{$style}padding:{$padding};font-family:{$font};font-size:12px;line-height:1.6;color:{$colour};\">"
            .'{{organisation_name}}<br>{{organisation_address}}<br>'
            .$link('unsubscribe_url', __('Unsubscribe'), $colour).' &nbsp;·&nbsp; '
            .$link('preferences_url', __('Preferences'), $colour).' &nbsp;·&nbsp; '
            .$link('view_in_browser_url', __('View in browser'), $colour)
            .'</td></tr>';

        // The card the text sits on.
        $card = fn (string $rows, string $style = ''): string => "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" bgcolor=\"{$c['surface']}\" style=\"background-color:{$c['surface']};border-radius:{$radius}px;{$style}\">{$rows}</table>";

        // A band of colour, or a rule when it is only a few pixels tall.
        $band = fn (string $colour, string $content, string $padding, string $align = 'left', string $style = ''): string => "<tr><td align=\"{$align}\" bgcolor=\"{$colour}\" style=\"background-color:{$colour};padding:{$padding};{$style}\">{$content}</td></tr>";
        $rule = fn (string $colour, int $height): string => "<tr><td bgcolor=\"{$colour}\" height=\"{$height}\" style=\"background-color:{$colour};height:{$height}px;font-size:0;line-height:0;\">&nbsp;</td></tr>";

        $header = "<!-- HEADER: the logo of the brand kit, or the name of the organisation -->\n";

        return $header.match ($key) {
            // A band in the primary colour, then the card.
            'banner' => $band($c['primary'], $identity($c['on_primary'], 20, $c['primary']), '22px 32px', 'left', "border-radius:{$radius}px {$radius}px 0 0;")
                .'<tr><td>'.$card($body(), "border-radius:0 0 {$radius}px {$radius}px;").'</td></tr>'
                .$footer($c['quiet']),

            // A tall opening in the primary colour, closed by a stroke of the secondary.
            'announcement' => $band($c['primary'], $identity($c['on_primary'], 30, $c['primary']), '64px 32px', 'center', "border-radius:{$radius}px {$radius}px 0 0;")
                .$rule($c['secondary'], 6)
                .'<tr><td>'.$card($body('36px 32px 20px 32px'), "border-radius:0 0 {$radius}px {$radius}px;").'</td></tr>'
                .$footer($c['quiet']),

            // The primary colour all around (see $page in html()): name and footer are written on it.
            'spotlight' => '<tr><td align="center" style="padding:16px 32px 28px 32px;">'.$identity($c['on_primary'], 24, $c['primary']).'</td></tr>'
                .'<tr><td>'.$card($body('36px 32px 20px 32px')).'</td></tr>'
                .$footer(BrandKit::mix($c['on_primary'], $c['primary'], 0.78)),

            // The secondary colour opens and closes, the primary underlines.
            'duo' => $band($c['secondary'], $identity($c['on_secondary'], 20, $c['secondary']), '24px 32px', 'left', "border-radius:{$radius}px {$radius}px 0 0;")
                .$rule($c['primary'], 5)
                .'<tr><td>'.$card($body(), 'border-radius:0;').'</td></tr>'
                .$footer(BrandKit::mix($c['on_secondary'], $c['secondary'], 0.72), 'center', '24px 32px 28px 32px', $c['secondary'], "border-radius:0 0 {$radius}px {$radius}px;"),

            // The secondary colour all around; the card is topped by a stroke of the primary.
            'contrast' => '<tr><td align="left" style="padding:8px 4px 24px 4px;">'.$identity($c['on_secondary'], 22, $c['secondary']).'</td></tr>'
                .'<tr><td>'.$card($body(), "border-top:6px solid {$c['primary']};").'</td></tr>'
                .$footer(BrandKit::mix($c['on_secondary'], $c['secondary'], 0.72), 'left', '24px 4px 32px 4px'),

            // Everything inside a thick border in the primary colour; a small secondary mark under the name.
            'frame' => "<tr><td bgcolor=\"{$c['surface']}\" style=\"background-color:{$c['surface']};border:8px solid {$c['primary']};border-radius:{$radius}px;\">"
                .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'
                .'<tr><td align="center" style="padding:36px 32px 0 32px;">'.$identity($c['text'], 24, $c['surface']).'</td></tr>'
                ."<tr><td align=\"center\" style=\"padding:16px 0 0 0;\"><table role=\"presentation\" width=\"40\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\">{$rule($c['secondary'], 4)}</table></td></tr>"
                .$body('28px 32px 12px 32px')
                ."<tr><td style=\"padding:0 32px;\"><table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\">{$rule($c['line'], 1)}</table></td></tr>"
                .$footer($c['muted'], 'center', '20px 32px 28px 32px')
                .'</table></td></tr>',

            // A card with an edge in the primary colour down its left side.
            'ribbon' => '<tr><td>'.$card(
                '<tr><td align="left" style="padding:28px 32px 0 32px;">'.$identity($c['text'], 20, $c['surface']).'</td></tr>'.$body('20px 32px 16px 32px'),
                "border-left:6px solid {$c['primary']};",
            ).'</td></tr>'
                .$footer($c['quiet'], 'left', '24px 8px 32px 8px'),

            // No card: the name between two rules, like the head of a newspaper.
            'masthead' => $rule($c['text'], 3)
                .'<tr><td align="center" style="padding:26px 8px 22px 8px;">'.$identity($c['text'], 30, $c['surface']).'</td></tr>'
                .$rule($c['line'], 1)
                ."<tr><td align=\"center\" style=\"padding:10px 8px;font-family:{$font};font-size:12px;\">".$link('view_in_browser_url', __('View in browser'), $c['muted']).'</td></tr>'
                .$rule($c['line'], 1)
                .$body('32px 8px 16px 8px')
                .$rule($c['text'], 3)
                .$footer($c['muted'], 'center', '20px 8px 32px 8px'),

            // A rule in the primary colour, then name and "view in browser" on one line.
            'digest' => $rule($c['primary'], 4)
                .'<tr><td>'.$card(
                    "<tr><td style=\"padding:24px 32px 20px 32px;border-bottom:1px solid {$c['line']};\"><table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\"><tr>"
                    .'<td align="left">'.$identity($c['text'], 20, $c['surface'])."</td><td align=\"right\" style=\"font-family:{$font};font-size:12px;\">".$link('view_in_browser_url', __('View in browser'), $c['muted']).'</td>'
                    .'</tr></table></td></tr>'.$body('28px 32px 16px 32px'),
                    'border-radius:0;',
                ).'</td></tr>'
                .$footer($c['quiet']),

            // Almost only text: no header at all, a hairline, a short footer.
            'letter' => $body('8px 8px 8px 8px')
                ."<tr><td style=\"padding:8px 8px 0 8px;\"><table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\">{$rule($c['line'], 1)}</table></td></tr>"
                ."\n<!-- FOOTER: who sends, and the links every newsletter needs -->\n"
                ."<tr><td align=\"left\" style=\"padding:16px 8px 32px 8px;font-family:{$font};font-size:12px;line-height:1.6;color:{$c['muted']};\">{{organisation_name}} · {{organisation_address}}<br>"
                .$link('unsubscribe_url', __('Unsubscribe'), $c['muted']).' &nbsp;·&nbsp; '.$link('preferences_url', __('Preferences'), $c['muted']).'</td></tr>',

            // Essential and Midnight: the name above a card. Midnight's dark colours come from PRESETS.
            default => '<tr><td align="center" style="padding:8px 32px 24px 32px;">'.$identity($c['on_background'], 20, $c['background']).'</td></tr>'
                .'<tr><td>'.$card($body(), $key === 'midnight' ? "border:1px solid {$c['line']};" : '').'</td></tr>'
                .$footer($c['quiet']),
        };
    }
}
