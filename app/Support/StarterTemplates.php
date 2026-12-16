<?php

namespace App\Support;

/**
 * The gallery: ten layouts to start a template from (Templates → Start from a template), each drawn
 * from a design (see TemplateDesign) that the Design panel of the template editor keeps changing
 * afterwards — colours, light, dark or automatic appearance, fonts, corners, logo, tagline, links.
 *
 * WHAT A TEMPLATE IS
 * The frame around a message: what comes before and after the text. The message goes where the
 * template says {{body}}; the other placeholders ({{organisation_name}}, {{organisation_address}},
 * {{unsubscribe_url}}, {{preferences_url}}, {{view_in_browser_url}}) are filled in when it is sent.
 * Tables and inline styles, a 600-pixel column: what Gmail, Outlook and Apple Mail all draw alike.
 * Gradients and shadows are extras: where a mail program does not draw them, a plain colour stands in.
 *
 * COLOURS
 * Seven colours: primary, secondary, and a background, surface and text for the light appearance and
 * for the dark one (see EmailTheme for how automatic switches between the two). What is worked out from
 * them — the ink on each colour, muted text, lines, a tint of the primary, readable links — always fits.
 *
 * AFTER IT IS ADDED
 * The template keeps its design next to its HTML. The Design panel draws the HTML again from it; the
 * HTML can still be changed by hand, and a comment at its top lists the colours and where each is used.
 * Each part is announced by a comment too (HEADER, BODY, FOOTER).
 *
 * ADDING A LAYOUT TO THE GALLERY
 * One entry in catalogue(), one arm in rows(), and — only if it should not start from the brand kit
 * alone — what it prefers in preferences(). Its name and description are translated in lang/*.json.
 */
final class StarterTemplates
{
    /**
     * @return array<string, array{name: string, description: string}>
     */
    public static function catalogue(): array
    {
        return [
            'essential' => ['name' => __('Essential'), 'description' => __('A clean card with a stroke of colour on top. Fits everything.')],
            'aurora' => ['name' => __('Aurora'), 'description' => __('A gradient of your two colours opens the message, with your tagline in large letters.')],
            'spotlight' => ['name' => __('Spotlight'), 'description' => __('Your colour all around, the message on a floating card in the middle.')],
            'editorial' => ['name' => __('Editorial'), 'description' => __('A masthead between rules, serif headings: a magazine in the inbox.')],
            'poster' => ['name' => __('Poster'), 'description' => __('Thick outlines, a hard shadow and a coloured header: impossible to miss.')],
            'duo' => ['name' => __('Duo'), 'description' => __('Your second colour opens and closes, the first one underlines.')],
            'digest' => ['name' => __('Digest'), 'description' => __('A sober header with the link to the web copy: for periodic issues.')],
            'frame' => ['name' => __('Frame'), 'description' => __('A thick border in your colour around the whole message.')],
            'letter' => ['name' => __('Letter'), 'description' => __('Almost only text, like an email written by a person.')],
            'neon' => ['name' => __('Neon'), 'description' => __('Dark by design: a glowing line of colour and luminous details.')],
        ];
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::catalogue());
    }

    /**
     * What a layout prefers over the brand kit when it is picked.
     *
     * @return array<string, mixed>
     */
    public static function preferences(string $layout): array
    {
        return match ($layout) {
            'editorial' => ['heading_font' => 'georgia', 'radius' => 0],
            'poster' => ['radius' => 0],
            'neon' => ['mode' => 'dark'],
            'letter' => ['show_web_link' => false],
            default => [],
        };
    }

    /**
     * The HTML of a template: a layout drawn with its defaults, or a whole design.
     *
     * @param  string|array<string, mixed>  $design
     */
    public static function html(string|array $design): string
    {
        $design = TemplateDesign::normalise(is_string($design) ? TemplateDesign::defaults($design) : $design);
        $theme = TemplateDesign::theme($design);
        $key = $design['layout'];

        $page = match ($key) {
            'spotlight' => ['colour' => $theme['primary'], 'class' => ''],
            'letter' => ['colour' => $theme['surface'], 'class' => 'nl-surface'],
            default => ['colour' => $theme['background'], 'class' => 'nl-bg'],
        };
        $width = $key === 'letter' ? 560 : 600;
        $scheme = EmailTheme::colorScheme($theme);
        $name = self::catalogue()[$key]['name'];
        $font = $theme['font'];
        $headings = $theme['heading_font'];
        $inside = self::rows($key, $design, $theme);
        $dark = EmailTheme::darkCss($theme);
        $appearance = ['light' => 'light', 'dark' => 'dark', 'auto' => 'automatic: light, dark where the reader uses dark mode'][$theme['mode']];
        $darkColours = $theme['dark'] === null ? '' : "\n    dark background {$theme['dark']['background']}   dark surface {$theme['dark']['surface']}   dark text {$theme['dark']['text']}";

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en" xmlns="http://www.w3.org/1999/xhtml">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="x-apple-disable-message-reformatting">
            <meta name="color-scheme" content="{$scheme}">
            <meta name="supported-color-schemes" content="{$scheme}">
            <title>{{organisation_name}}</title>
            <!--
              {$name} — a template from the gallery. Change its design in the Design panel of the
              template editor: the HTML is drawn again from it. Changes made here by hand are kept
              until the design is applied again.

              APPEARANCE. {$appearance}
              COLOURS
                primary       {$theme['primary']}   bands, links, buttons
                on primary    {$theme['on_primary']}   text over the primary colour
                secondary     {$theme['secondary']}   second bands, footers, small marks
                on secondary  {$theme['on_secondary']}   text over the secondary colour
                background    {$page['colour']}   around the message
                surface       {$theme['surface']}   behind the text
                text          {$theme['text']}   headings and paragraphs
                muted         {$theme['muted']}   small print on the surface
                line          {$theme['line']}   borders and rules{$darkColours}

              FONTS. Text: {$font}. Headings: {$headings}.
              CORNERS. {$theme['radius']}px (search for "border-radius").

              PLACEHOLDERS, each written between double curly brackets: body (the message),
              organisation_name, organisation_address, unsubscribe_url, preferences_url,
              view_in_browser_url. Keep the body and the unsubscribe link.
            -->
            <style>
            body { margin: 0; padding: 0; -webkit-text-size-adjust: 100%; }
            table { border-collapse: collapse; }
            img { max-width: 100%; height: auto; border: 0; }
            h1, h2, h3 { margin: 0 0 12px 0; line-height: 1.25; color: {$theme['heading']}; font-family: {$headings}; }
            p { margin: 0 0 16px 0; }
            a { color: {$theme['link']}; }
            @media (max-width: 620px) {
              .shell { width: 100% !important; }
              .px { padding-left: 22px !important; padding-right: 22px !important; }
              .nl-display { font-size: 30px !important; }
            }
            {$dark}
            </style>
            </head>
            <body class="{$page['class']}" style="margin:0;padding:0;background-color:{$page['colour']};">
            <table role="presentation" class="{$page['class']}" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{$page['colour']}" style="background-color:{$page['colour']};">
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
     * The rows of the column: header, body and footer of each layout.
     *
     * @param  array<string, mixed>  $design  A normalised design: see TemplateDesign.
     * @param  array<string, mixed>  $t  Its theme: see EmailTheme.
     */
    private static function rows(string $key, array $design, array $t): string
    {
        $font = $t['font'];
        $headings = $t['heading_font'];
        $r = (int) $t['radius'];
        $auto = $t['dark'] !== null;
        $brand = BrandKit::get();
        // The colours a logo was drawn for: over any other colour it sits on a small plate.
        $plates = [strtolower($brand['surface']), strtolower($brand['background'])];

        // The logo, or the name of the organisation written in `$ink`. `$themed`: the colour behind
        // it changes in dark mode, so automatic gives the logo a plate there.
        $logo = function (string $ink, int $size, string $behind, bool $themed = false, string $class = '') use ($design, $headings, $r, $plates, $t, $auto): string {
            if ($design['logo_url'] === '') {
                $classes = $class === '' ? '' : " class=\"{$class}\"";

                return "<span{$classes} style=\"font-family:{$headings};font-size:{$size}px;line-height:1.15;font-weight:700;color:{$ink};letter-spacing:-0.015em;\">{{organisation_name}}</span>";
            }

            $height = $design['logo_height'];
            $image = '<img src="'.e($design['logo_url'])."\" alt=\"{{organisation_name}}\" height=\"{$height}\" style=\"display:inline-block;vertical-align:middle;height:{$height}px;width:auto;max-width:260px;border:0;\">";

            if (! in_array(strtolower($behind), $plates, true)) {
                return "<span style=\"display:inline-block;background-color:{$t['plate']};border-radius:{$r}px;padding:8px 14px;line-height:0;\">{$image}</span>";
            }

            return $themed && $auto ? "<span class=\"nl-plate\" style=\"display:inline-block;line-height:0;\">{$image}</span>" : $image;
        };

        $tagline = fn (string $ink, string $style = 'font-size:14px;line-height:1.5;', string $class = ''): string => $design['tagline'] === ''
            ? ''
            : '<div'.($class === '' ? '' : " class=\"{$class}\"")." style=\"padding-top:8px;font-family:{$font};{$style}color:{$ink};\">".e($design['tagline']).'</div>';

        $link = fn (string $url, string $label, string $colour): string => "<a href=\"{{{$url}}}\" style=\"color:{$colour};text-decoration:underline;\">".e($label).'</a>';

        // "View in browser" above the message, when the design asks for it.
        $topbar = fn (string $ink, string $class = 'nl-quiet'): string => ! $design['show_web_link'] ? '' : "<tr><td align=\"right\" class=\"{$class}\" style=\"padding:0 6px 14px 6px;font-family:{$font};font-size:12px;line-height:1.4;color:{$ink};\">".$link('view_in_browser_url', __('View in browser'), $ink).'</td></tr>';

        // Where the message goes.
        $body = fn (string $padding = '40px 40px 24px 40px'): string => "\n<!-- BODY: the message goes where the body placeholder is -->\n"
            ."<tr><td class=\"nl-text px\" style=\"padding:{$padding};font-family:{$font};font-size:16px;line-height:1.65;color:{$t['text']};\">{{body}}</td></tr>";

        // Who sends, links to its pages, and the links every newsletter needs.
        $footer = function (string $ink, string $behind, string $align = 'center', string $padding = '28px 32px 36px 32px', ?string $fill = null, string $style = '', string $class = 'nl-quiet') use ($design, $font, $link): string {
            $classes = $class === '' ? '' : " class=\"{$class}\"";
            $pills = '';
            if ($design['social'] !== []) {
                $border = BrandKit::mix($ink, $behind, 0.35);
                $labels = ['website' => __('Website'), 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'x' => 'X', 'youtube' => 'YouTube', 'tiktok' => 'TikTok'];
                $pills = '<div style="padding:0 0 14px 0;">'.implode('', array_map(
                    fn (string $network, string $url): string => '<a href="'.e($url)."\" style=\"display:inline-block;margin:0 3px 6px 3px;padding:5px 12px;border:1px solid {$border};border-radius:999px;font-family:{$font};font-size:12px;line-height:1.4;font-weight:600;color:{$ink};text-decoration:none;\">".e($labels[$network]).'</a>',
                    array_keys($design['social']),
                    $design['social'],
                )).'</div>';
            }
            $note = $design['footer_note'] === '' ? '' : '<p style="margin:0 0 12px 0;">'.nl2br(e($design['footer_note'])).'</p>';

            return "\n<!-- FOOTER: who sends, and the links every newsletter needs -->\n"
                ."<tr><td align=\"{$align}\"{$classes}".($fill === null ? '' : " bgcolor=\"{$fill}\"").' style="'.($fill === null ? '' : "background-color:{$fill};")."{$style}padding:{$padding};font-family:{$font};font-size:12px;line-height:1.6;color:{$ink};\">"
                .$pills.$note
                .'<strong>{{organisation_name}}</strong><br>{{organisation_address}}<br><br>'
                .$link('unsubscribe_url', __('Unsubscribe'), $ink).' &nbsp;·&nbsp; '
                .$link('preferences_url', __('Preferences'), $ink).' &nbsp;·&nbsp; '
                .$link('view_in_browser_url', __('View in browser'), $ink)
                .'</td></tr>';
        };

        // The card the text sits on.
        $card = fn (string $rows, string $style = '', string $class = ''): string => "<table role=\"presentation\" class=\"nl-surface{$class}\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" bgcolor=\"{$t['surface']}\" style=\"background-color:{$t['surface']};border-radius:{$r}px;border-collapse:separate;{$style}\">{$rows}</table>";

        // A band of colour; a rule when it is only a few pixels tall.
        $band = fn (string $colour, string $content, string $padding, string $align = 'left', string $style = ''): string => "<tr><td align=\"{$align}\" class=\"px\" bgcolor=\"{$colour}\" style=\"background-color:{$colour};padding:{$padding};{$style}\">{$content}</td></tr>";
        $rule = fn (string $colour, int $height, string $class = ''): string => '<tr><td'.($class === '' ? '' : " class=\"{$class}\"")." bgcolor=\"{$colour}\" height=\"{$height}\" style=\"background-color:{$colour};height:{$height}px;font-size:0;line-height:0;\">&nbsp;</td></tr>";
        $inset = fn (string $rows, string $padding): string => "<tr><td class=\"px\" style=\"padding:{$padding};\"><table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\">{$rows}</table></td></tr>";

        $rgba = function (string $hex, float $alpha): string {
            [$red, $green, $blue] = array_map(hexdec(...), str_split(ltrim($hex, '#'), 2));

            return "rgba({$red},{$green},{$blue},{$alpha})";
        };

        $header = "<!-- HEADER: the logo, or the name of the organisation -->\n";

        return $header.match ($key) {
            // A gradient of the two colours, the tagline written large over it, then the card.
            'aurora' => (function () use ($t, $r, $headings, $design, $topbar, $logo, $card, $body, $footer): string {
                $middle = BrandKit::mix($t['primary'], $t['secondary'], 0.5);
                $ink = BrandKit::inkOn($middle);
                $title = $design['tagline'] === '' ? '' : "<div class=\"nl-display\" style=\"padding-top:28px;font-family:{$headings};font-size:38px;line-height:1.1;font-weight:700;letter-spacing:-0.02em;color:{$ink};\">".e($design['tagline']).'</div>';

                return $topbar($t['quiet'])
                    ."<tr><td align=\"left\" class=\"px\" bgcolor=\"{$t['primary']}\" style=\"background-color:{$t['primary']};background-image:linear-gradient(135deg,{$t['primary']} 0%,{$middle} 55%,{$t['secondary']} 100%);padding:48px 40px 52px 40px;border-radius:{$r}px {$r}px 0 0;\">"
                    .$logo($ink, 24, $middle).$title
                    ."<div style=\"padding-top:22px;line-height:0;font-size:0;\"><span style=\"display:inline-block;width:44px;height:4px;border-radius:2px;background-color:{$ink};opacity:0.55;\">&nbsp;</span></div>"
                    .'</td></tr>'
                    .'<tr><td>'.$card($body('40px 40px 24px 40px'), "border-radius:0 0 {$r}px {$r}px;").'</td></tr>'
                    .$footer($t['quiet'], $t['background']);
            })(),

            // The primary colour all around; the card floats in the middle with a soft shadow.
            'spotlight' => (function () use ($t, $rgba, $topbar, $logo, $tagline, $card, $body, $footer): string {
                $soft = BrandKit::mix($t['on_primary'], $t['primary'], 0.78);

                return $topbar($soft, '')
                    .'<tr><td align="center" class="px" style="padding:8px 32px 30px 32px;">'.$logo($t['on_primary'], 28, $t['primary']).$tagline($soft, 'font-size:15px;line-height:1.5;').'</td></tr>'
                    .'<tr><td>'.$card($body('42px 42px 26px 42px'), 'box-shadow:0 24px 60px '.$rgba('#000000', 0.22).';').'</td></tr>'
                    .$footer($soft, $t['primary'], class: '');
            })(),

            // A masthead between rules, like the head of a magazine.
            'editorial' => (function () use ($t, $font, $design, $logo, $link, $card, $body, $footer, $inset, $rule): string {
                $kicker = "font-family:{$font};font-size:11px;line-height:1.4;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:{$t['muted']};";
                $top = '<tr><td class="px" style="padding:24px 44px 0 44px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
                    ."<td align=\"left\" class=\"nl-muted\" style=\"{$kicker}\">".e($design['tagline']).'</td>'
                    ."<td align=\"right\" class=\"nl-muted\" style=\"{$kicker}\">".($design['show_web_link'] ? $link('view_in_browser_url', __('View in browser'), $t['muted']) : '').'</td>'
                    .'</tr></table></td></tr>';

                return '<tr><td>'.$card(
                    $top
                    .$inset($rule($t['heading'], 4, 'nl-ink'), '14px 44px 0 44px')
                    .'<tr><td align="center" class="px" style="padding:28px 44px 24px 44px;">'.$logo($t['heading'], 46, $t['surface'], true, 'nl-heading').'</td></tr>'
                    .$inset("<tr><td class=\"nl-ink-line\" height=\"3\" style=\"height:3px;border-top:1px solid {$t['heading']};border-bottom:1px solid {$t['heading']};font-size:0;line-height:0;\">&nbsp;</td></tr>", '0 44px')
                    .$body('36px 44px 20px 44px')
                    .$inset($rule($t['heading'], 4, 'nl-ink'), '0 44px')
                    .$footer($t['muted'], $t['surface'], 'center', '24px 44px 38px 44px', class: 'nl-muted'),
                ).'</td></tr>';
            })(),

            // Thick outlines, a coloured header with the tagline on a pill, a hard shadow.
            'poster' => (function () use ($t, $r, $font, $design, $topbar, $logo, $card, $body, $footer): string {
                $ink = $t['heading'];
                $pill = $design['tagline'] === '' ? '' : "<span style=\"display:inline-block;padding:6px 12px;background-color:{$t['secondary']};color:{$t['on_secondary']};border:2px solid {$ink};border-radius:999px;font-family:{$font};font-size:12px;line-height:1.3;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;\">".e($design['tagline']).'</span>';
                $header = "<tr><td class=\"px nl-ink-line\" bgcolor=\"{$t['primary']}\" style=\"background-color:{$t['primary']};padding:22px 32px;border-bottom:3px solid {$ink};border-radius:".max(0, $r - 3).'px '.max(0, $r - 3).'px 0 0;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
                    .'<td align="left" valign="middle">'.$logo($t['on_primary'], 24, $t['primary']).'</td>'
                    .'<td align="right" valign="middle">'.$pill.'</td>'
                    .'</tr></table></td></tr>';

                return $topbar($t['quiet'])
                    .'<tr><td style="padding:0 8px 8px 0;">'.$card($header.$body('36px 32px 22px 32px'), "border:3px solid {$ink};box-shadow:8px 8px 0 {$t['secondary']};", ' nl-ink-line').'</td></tr>'
                    .$footer($t['quiet'], $t['background']);
            })(),

            // The secondary colour opens and closes, the primary underlines.
            'duo' => (function () use ($t, $r, $topbar, $logo, $tagline, $band, $rule, $card, $body, $footer): string {
                $soft = BrandKit::mix($t['on_secondary'], $t['secondary'], 0.72);

                return $topbar($t['quiet'])
                    .$band($t['secondary'], $logo($t['on_secondary'], 22, $t['secondary']).$tagline($soft), '28px 40px', 'left', "border-radius:{$r}px {$r}px 0 0;")
                    .$rule($t['primary'], 5)
                    .'<tr><td>'.$card($body('38px 40px 22px 40px'), 'border-radius:0;').'</td></tr>'
                    .$footer($soft, $t['secondary'], 'center', '28px 40px 32px 40px', $t['secondary'], "border-radius:0 0 {$r}px {$r}px;", '');
            })(),

            // A stroke of colour on top, name and "view in browser" on one line, the issue on a tint.
            'digest' => (function () use ($t, $font, $design, $logo, $link, $card, $body, $footer): string {
                $web = $design['show_web_link'] ? "<td align=\"right\" class=\"nl-muted\" style=\"font-family:{$font};font-size:12px;color:{$t['muted']};\">".$link('view_in_browser_url', __('View in browser'), $t['muted']).'</td>' : '';
                $issue = $design['tagline'] === '' ? '' : "<tr><td class=\"px nl-tint nl-link\" bgcolor=\"{$t['tint']}\" style=\"background-color:{$t['tint']};padding:11px 36px;font-family:{$font};font-size:12px;line-height:1.4;font-weight:700;letter-spacing:0.12em;text-transform:uppercase;color:{$t['link']};\">".e($design['tagline']).'</td></tr>';

                return '<tr><td>'.$card(
                    "<tr><td class=\"px nl-line\" style=\"padding:24px 36px 20px 36px;border-bottom:1px solid {$t['line']};\"><table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\"><tr>"
                    .'<td align="left">'.$logo($t['heading'], 20, $t['surface'], true, 'nl-heading').'</td>'.$web
                    .'</tr></table></td></tr>'.$issue.$body('32px 36px 20px 36px'),
                    "border-top:5px solid {$t['primary']};",
                ).'</td></tr>'
                    .$footer($t['quiet'], $t['background']);
            })(),

            // Everything inside a thick border of the primary colour; a small secondary mark under the name.
            'frame' => (function () use ($t, $r, $topbar, $logo, $tagline, $rule, $body, $footer, $inset): string {
                return $topbar($t['quiet'])
                    ."<tr><td class=\"nl-surface\" bgcolor=\"{$t['surface']}\" style=\"background-color:{$t['surface']};border:8px solid {$t['primary']};border-radius:{$r}px;\">"
                    .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'
                    .'<tr><td align="center" class="px" style="padding:40px 32px 0 32px;">'.$logo($t['heading'], 26, $t['surface'], true, 'nl-heading').$tagline($t['muted'], 'font-size:14px;line-height:1.5;', 'nl-muted').'</td></tr>'
                    ."<tr><td align=\"center\" style=\"padding:18px 0 0 0;\"><table role=\"presentation\" width=\"48\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\">{$rule($t['secondary'], 4)}</table></td></tr>"
                    .$body('32px 40px 16px 40px')
                    .$inset($rule($t['line'], 1, 'nl-rule'), '0 40px')
                    .$footer($t['muted'], $t['surface'], 'center', '22px 32px 34px 32px', class: 'nl-muted')
                    .'</table></td></tr>';
            })(),

            // Almost only text: a small letterhead, a hairline, a short footer.
            'letter' => (function () use ($t, $font, $design, $logo, $link, $rule, $body, $inset): string {
                $social = $design['social'] === [] ? '' : implode(' &nbsp;·&nbsp; ', array_map(
                    fn (string $network, string $url): string => '<a href="'.e($url)."\" style=\"color:{$t['muted']};text-decoration:underline;\">".e(['website' => __('Website'), 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'x' => 'X', 'youtube' => 'YouTube', 'tiktok' => 'TikTok'][$network]).'</a>',
                    array_keys($design['social']),
                    $design['social'],
                )).'<br>';
                $note = $design['footer_note'] === '' ? '' : nl2br(e($design['footer_note'])).'<br>';

                return '<tr><td align="left" class="px" style="padding:0 8px 28px 8px;">'.$logo($t['heading'], 17, $t['surface'], true, 'nl-heading').'</td></tr>'
                    .$body('0 8px 8px 8px')
                    .$inset($rule($t['line'], 1, 'nl-rule'), '8px 8px 0 8px')
                    ."\n<!-- FOOTER: who sends, and the links every newsletter needs -->\n"
                    ."<tr><td align=\"left\" class=\"nl-muted px\" style=\"padding:16px 8px 32px 8px;font-family:{$font};font-size:12px;line-height:1.6;color:{$t['muted']};\">{$note}{$social}{{organisation_name}} · {{organisation_address}}<br>"
                    .$link('unsubscribe_url', __('Unsubscribe'), $t['muted']).' &nbsp;·&nbsp; '.$link('preferences_url', __('Preferences'), $t['muted']).' &nbsp;·&nbsp; '.$link('view_in_browser_url', __('View in browser'), $t['muted']).'</td></tr>';
            })(),

            // Dark by design: a glowing line of colour on top of the card, a luminous tagline.
            'neon' => (function () use ($t, $r, $font, $design, $rgba, $topbar, $logo, $card, $body, $footer): string {
                $glow = BrandKit::mix('#ffffff', $t['primary'], 0.45);
                $tagline = $design['tagline'] === '' ? '' : "<tr><td class=\"px nl-link\" style=\"padding:12px 40px 0 40px;font-family:{$font};font-size:12px;line-height:1.4;font-weight:700;letter-spacing:0.18em;text-transform:uppercase;color:{$t['link']};\">".e($design['tagline']).'</td></tr>';

                return $topbar($t['quiet'])
                    .'<tr><td>'.$card(
                        "<tr><td bgcolor=\"{$t['primary']}\" height=\"4\" style=\"height:4px;background-color:{$t['primary']};background-image:linear-gradient(90deg,{$t['primary']} 0%,{$glow} 50%,{$t['primary']} 100%);border-radius:{$r}px {$r}px 0 0;font-size:0;line-height:0;\">&nbsp;</td></tr>"
                        .'<tr><td align="left" class="px" style="padding:36px 40px 0 40px;">'.$logo($t['heading'], 22, $t['surface'], true, 'nl-heading').'</td></tr>'
                        .$tagline
                        .$body('30px 40px 26px 40px'),
                        "border:1px solid {$t['line']};box-shadow:0 0 0 1px ".$rgba($t['primary'], 0.25).',0 24px 70px '.$rgba($t['primary'], 0.28).';',
                        ' nl-line',
                    ).'</td></tr>'
                    .$footer($t['quiet'], $t['background']);
            })(),

            // Essential: the name above a card topped by a stroke of the primary colour.
            default => $topbar($t['quiet'])
                .'<tr><td align="center" class="px" style="padding:4px 32px 26px 32px;">'.$logo($t['on_background'], 24, $t['background'], true, 'nl-on-bg').$tagline($t['quiet'], 'font-size:14px;line-height:1.5;', 'nl-quiet').'</td></tr>'
                .'<tr><td>'.$card($body(), "border-top:4px solid {$t['primary']};").'</td></tr>'
                .$footer($t['quiet'], $t['background']),
        };
    }
}
