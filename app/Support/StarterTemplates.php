<?php

namespace App\Support;

/**
 * Six templates to start from, drawn with the brand kit. Tables and inline styles, a 600-pixel
 * column, a footer with the organisation's address and the links every newsletter needs.
 */
final class StarterTemplates
{
    /**
     * @return array<string, array{name: string, description: string}>
     */
    public static function catalogue(): array
    {
        return [
            'essential' => ['name' => __('Essential'), 'description' => __('A white card, your logo or name on top. Fits everything.')],
            'banner' => ['name' => __('Banner'), 'description' => __('A band in your colour opens the message.')],
            'announcement' => ['name' => __('Announcement'), 'description' => __('A large coloured opening for news and launches.')],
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
     * @param  array{accent: string, text: string, background: string, surface: string, font: string, radius: int, logo_url: string}|null  $brand
     */
    public static function html(string $key, ?array $brand = null): string
    {
        $brand ??= BrandKit::get();

        if ($key === 'midnight') {
            $brand = ['background' => '#0b1120', 'surface' => '#111827', 'text' => '#e5e7eb'] + $brand;
        }

        $font = BrandKit::fontStack($brand);
        $onAccent = BrandKit::inkOn($brand['accent']);
        $muted = $key === 'midnight' ? '#9ca3af' : '#6b7280';
        $line = $key === 'midnight' ? '#1f2937' : '#e5e7eb';
        $radius = (int) $brand['radius'];

        $identity = fn (string $colour, int $size = 20): string => $brand['logo_url'] !== ''
            ? '<img src="'.e($brand['logo_url']).'" alt="{{organisation_name}}" height="40" style="display:inline-block;height:40px;width:auto;max-width:240px;border:0;">'
            : "<span style=\"font-family:{$font};font-size:{$size}px;font-weight:700;color:{$colour};letter-spacing:-0.01em;\">{{organisation_name}}</span>";

        $body = fn (string $padding = '32px 32px 16px 32px'): string => "<tr><td style=\"padding:{$padding};font-family:{$font};font-size:16px;line-height:1.6;color:{$brand['text']};\">{{body}}</td></tr>";

        $footer = "<tr><td align=\"center\" style=\"padding:24px 32px 32px 32px;font-family:{$font};font-size:12px;line-height:1.6;color:{$muted};\">"
            .'{{organisation_name}}<br>{{organisation_address}}<br>'
            ."<a href=\"{{unsubscribe_url}}\" style=\"color:{$muted};text-decoration:underline;\">".e(__('Unsubscribe')).'</a> &nbsp;·&nbsp; '
            ."<a href=\"{{preferences_url}}\" style=\"color:{$muted};text-decoration:underline;\">".e(__('Preferences')).'</a> &nbsp;·&nbsp; '
            ."<a href=\"{{view_in_browser_url}}\" style=\"color:{$muted};text-decoration:underline;\">".e(__('View in browser')).'</a>'
            .'</td></tr>';

        $card = fn (string $rows, string $style = ''): string => "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" bgcolor=\"{$brand['surface']}\" style=\"background-color:{$brand['surface']};border-radius:{$radius}px;{$style}\">{$rows}</table>";

        $inside = match ($key) {
            'banner' => "<tr><td align=\"left\" bgcolor=\"{$brand['accent']}\" style=\"background-color:{$brand['accent']};padding:22px 32px;border-radius:{$radius}px {$radius}px 0 0;\">".$identity($onAccent).'</td></tr>'
                .'<tr><td>'.$card($body(), "border-radius:0 0 {$radius}px {$radius}px;").'</td></tr>'.$footer,
            'announcement' => "<tr><td align=\"center\" bgcolor=\"{$brand['accent']}\" style=\"background-color:{$brand['accent']};padding:56px 32px 88px 32px;border-radius:{$radius}px {$radius}px 0 0;\">".$identity($onAccent, 28).'</td></tr>'
                .'<tr><td style="padding:0 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:-48px;"><tr><td>'.$card($body('36px 32px 20px 32px'), "border:1px solid {$line};").'</td></tr></table></td></tr>'.$footer,
            'digest' => "<tr><td style=\"border-top:4px solid {$brand['accent']};font-size:0;line-height:0;\">&nbsp;</td></tr>"
                .'<tr><td>'.$card(
                    "<tr><td style=\"padding:24px 32px 20px 32px;border-bottom:1px solid {$line};\"><table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\"><tr>"
                    .'<td align="left">'.$identity($brand['text'])."</td><td align=\"right\" style=\"font-family:{$font};font-size:12px;\"><a href=\"{{view_in_browser_url}}\" style=\"color:{$muted};text-decoration:underline;\">".e(__('View in browser')).'</a></td>'
                    .'</tr></table></td></tr>'.$body('28px 32px 16px 32px'),
                    'border-radius:0;',
                ).'</td></tr>'.$footer,
            'letter' => $body('8px 8px 8px 8px')."<tr><td style=\"padding:8px 8px 0 8px;\"><div style=\"border-top:1px solid {$line};font-size:0;line-height:0;\">&nbsp;</div></td></tr>"
                ."<tr><td align=\"left\" style=\"padding:16px 8px 32px 8px;font-family:{$font};font-size:12px;line-height:1.6;color:{$muted};\">{{organisation_name}} · {{organisation_address}}<br>"
                ."<a href=\"{{unsubscribe_url}}\" style=\"color:{$muted};text-decoration:underline;\">".e(__('Unsubscribe')).'</a> &nbsp;·&nbsp; '
                ."<a href=\"{{preferences_url}}\" style=\"color:{$muted};text-decoration:underline;\">".e(__('Preferences')).'</a></td></tr>',
            default => '<tr><td align="center" style="padding:8px 32px 24px 32px;">'.$identity($brand['text']).'</td></tr>'
                .'<tr><td>'.$card($body(), $key === 'midnight' ? "border:1px solid {$line};" : '').'</td></tr>'.$footer,
        };

        $background = $key === 'letter' ? $brand['surface'] : $brand['background'];
        $width = $key === 'letter' ? 560 : 600;
        $scheme = $key === 'midnight' ? 'dark' : 'light';

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en" xmlns="http://www.w3.org/1999/xhtml">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="color-scheme" content="{$scheme}">
            <meta name="supported-color-schemes" content="{$scheme}">
            <title>{{organisation_name}}</title>
            <style>
            body { margin: 0; padding: 0; -webkit-text-size-adjust: 100%; }
            img { max-width: 100%; height: auto; }
            h1, h2, h3 { margin: 0 0 12px 0; line-height: 1.25; color: {$brand['text']}; }
            p { margin: 0 0 16px 0; }
            a { color: {$brand['accent']}; }
            @media (max-width: 620px) { .shell { width: 100% !important; } }
            </style>
            </head>
            <body style="margin:0;padding:0;background-color:{$background};">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{$background}" style="background-color:{$background};">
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
}
