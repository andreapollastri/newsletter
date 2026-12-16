<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * The block editor's content, and the HTML it becomes.
 *
 * The HTML is written here, on the server, with tables and inline styles only — the common ground of
 * mail programs, Outlook included. So what the editor previews is exactly what is stored and sent, the
 * browser never compiles anything, and blocks created outside the editor render the same way.
 *
 * Blocks are drawn with a theme (see EmailTheme): the design of the message's template, or the brand
 * kit. A heading, a button or a quote thus always fit the frame around them, light or dark; in an
 * automatic template they carry the classes that switch them to the dark colours.
 *
 * THE BLOCKS
 *   heading   a title, three sizes              text      rich text
 *   image     a picture, a link, a caption       button    a call to action: style, size, colour, width
 *   divider   a line, dashes, dots or a stroke   spacer    empty space
 *   columns   two rich texts side by side        hero      a large opening: background, title, button
 *   card      a picture, a title, a text, a link — a product, an article, an event
 *   quote     a quotation, a note or a statement on colour
 *   stats     up to four figures with their label
 *   coupon    a code to copy, with what it gives
 *   html      HTML written by hand, sent as it is
 */
final class EmailBlocks
{
    public const int MAX_BLOCKS = 80;

    public const array TYPES = ['heading', 'text', 'image', 'button', 'divider', 'spacer', 'columns', 'hero', 'card', 'quote', 'stats', 'coupon', 'html'];

    private const array ALIGNMENTS = ['left', 'center', 'right'];

    /** Links may also be a merge tag: it becomes an address when the message goes out. */
    private const string URL = '#^(https?://|mailto:|tel:)\S+$|^\{\{(unsubscribe_url|preferences_url|view_in_browser_url)\}\}$#i';

    /**
     * Blocks as the editor sends them, checked and put in the shape that is stored.
     *
     * @return list<array<string, mixed>>
     */
    public static function normalise(mixed $blocks): array
    {
        if (! is_array($blocks) || $blocks === [] || count($blocks) > self::MAX_BLOCKS) {
            throw ValidationException::withMessages(['blocks' => __('A message needs between 1 and :count blocks.', ['count' => self::MAX_BLOCKS])]);
        }

        return array_map(self::block(...), array_values($blocks), array_keys(array_values($blocks)));
    }

    /**
     * One block, checked. `$index` only serves to say which one is wrong.
     *
     * @return array<string, mixed>
     */
    public static function block(mixed $block, int $index = 0): array
    {
        $block = is_array($block) ? $block : [];
        $fail = fn (string $message): never => throw ValidationException::withMessages(['blocks' => __('Block :number: :problem', ['number' => $index + 1, 'problem' => $message])]);
        $text = fn (string $key, int $max, array $from = []): string => mb_substr(trim((string) (is_scalar(($from ?: $block)[$key] ?? '') ? ($from ?: $block)[$key] ?? '' : '')), 0, $max);
        $html = fn (mixed $value): string => is_string($value) && strlen($value) <= 100_000 ? $value : $fail(__('the text is too long.'));
        $choice = fn (string $key, array $options, string $default): string => in_array($block[$key] ?? null, $options, true) ? $block[$key] : $default;
        $align = $choice('align', self::ALIGNMENTS, 'left');
        $url = function (string $key, bool $required) use ($text, $fail): string {
            $value = $text($key, 2000);

            if ($value === '') {
                return $required ? $fail(__('the address is missing.')) : '';
            }

            return preg_match(self::URL, $value) === 1 ? $value : $fail(__('":value" is not an address that works in an email. Start it with https://', ['value' => mb_substr($value, 0, 60)]));
        };
        $required = fn (string $key, int $max, string $problem): string => $text($key, $max) !== '' ? $text($key, $max) : $fail($problem);
        // A label and where it leads: both or neither.
        $action = function () use ($text, $url): array {
            $label = $text('label', 120);

            return ['label' => $label, 'href' => $url('href', $label !== '')];
        };

        return match ($block['type'] ?? null) {
            'heading' => [
                'type' => 'heading',
                'text' => $required('text', 300, __('the heading is empty.')),
                'level' => in_array((int) ($block['level'] ?? 2), [1, 2, 3], true) ? (int) ($block['level'] ?? 2) : 2,
                'align' => $align,
            ],
            'text' => ['type' => 'text', 'html' => $html($block['html'] ?? '')],
            'image' => [
                'type' => 'image',
                'src' => $url('src', true),
                'alt' => $text('alt', 300),
                'href' => $url('href', false),
                'width' => max(10, min(100, (int) ($block['width'] ?? 100))),
                'align' => $choice('align', self::ALIGNMENTS, 'center'),
                'caption' => $text('caption', 300),
                'rounded' => (bool) ($block['rounded'] ?? false),
            ],
            'button' => [
                'type' => 'button',
                'label' => $required('label', 120, __('the button has no text.')),
                'href' => $url('href', true),
                'align' => $choice('align', self::ALIGNMENTS, 'center'),
                'style' => $choice('style', ['filled', 'outline'], 'filled'),
                'size' => $choice('size', ['small', 'medium', 'large'], 'medium'),
                'colour' => $choice('colour', ['primary', 'secondary'], 'primary'),
                'full' => (bool) ($block['full'] ?? false),
            ],
            'divider' => ['type' => 'divider', 'style' => $choice('style', ['line', 'dashed', 'dots', 'accent'], 'line')],
            'spacer' => ['type' => 'spacer', 'height' => max(8, min(96, (int) ($block['height'] ?? 24)))],
            'columns' => ['type' => 'columns', 'left' => $html($block['left'] ?? ''), 'right' => $html($block['right'] ?? '')],
            'hero' => (function () use ($block, $text, $url, $required, $action, $choice): array {
                $background = $choice('background', ['primary', 'secondary', 'gradient', 'tint', 'image'], 'gradient');

                return [
                    'type' => 'hero',
                    'kicker' => $text('kicker', 80),
                    'title' => $required('title', 200, __('the title is empty.')),
                    'text' => $text('text', 600),
                    ...$action(),
                    'background' => $background,
                    'image' => $url('image', $background === 'image'),
                    'align' => in_array($block['align'] ?? null, ['left', 'center'], true) ? $block['align'] : 'left',
                ];
            })(),
            'card' => [
                'type' => 'card',
                'image' => $url('image', false),
                'alt' => $text('alt', 300),
                'title' => $required('title', 200, __('the title is empty.')),
                'text' => $text('text', 1000),
                'meta' => $text('meta', 80),
                ...$action(),
                'layout' => $choice('layout', ['stacked', 'side'], 'stacked'),
            ],
            'quote' => [
                'type' => 'quote',
                'text' => $required('text', 1000, __('the quotation is empty.')),
                'author' => $text('author', 120),
                'role' => $text('role', 120),
                'style' => $choice('style', ['quote', 'note', 'highlight'], 'quote'),
            ],
            'stats' => (function () use ($block, $text, $fail): array {
                $items = array_values(array_filter(
                    array_map(fn (mixed $item): array => is_array($item) ? ['value' => $text('value', 20, $item + ['value' => '']), 'label' => $text('label', 60, $item + ['label' => ''])] : ['value' => '', 'label' => ''], is_array($block['items'] ?? null) ? array_values($block['items']) : []),
                    fn (array $item): bool => $item['value'] !== '',
                ));

                return ['type' => 'stats', 'items' => $items !== [] && count($items) <= 4 ? $items : $fail(__('write between one and four figures.'))];
            })(),
            'coupon' => [
                'type' => 'coupon',
                'code' => $required('code', 40, __('the code is missing.')),
                'title' => $text('title', 120),
                'text' => $text('text', 300),
                ...$action(),
            ],
            'html' => ['type' => 'html', 'html' => $html($block['html'] ?? '')],
            default => $fail(__('this kind of block does not exist.')),
        };
    }

    /**
     * A little of everything, to show a template or the brand kit with something inside.
     *
     * @return list<array<string, mixed>>
     */
    public static function sample(): array
    {
        return [
            ['type' => 'hero', 'kicker' => __('New this month'), 'title' => __('Your headline goes here'), 'text' => __('A large opening in the colours of the template, with a button that is impossible to miss.'), 'label' => __('Call to action'), 'href' => 'https://example.com', 'background' => 'gradient', 'image' => '', 'align' => 'left'],
            ['type' => 'text', 'html' => '<p>'.e(__('This is sample content, to show how a message looks. Headings, texts, buttons and every other block take the colours and the fonts of the template.')).'</p>'],
            ['type' => 'stats', 'items' => [['value' => '12k', 'label' => __('Readers')], ['value' => '48%', 'label' => __('Open rate')], ['value' => '4.9', 'label' => __('Average rating')]]],
            ['type' => 'card', 'image' => '', 'alt' => '', 'title' => __('A story worth reading'), 'text' => __('Cards hold a picture, a title, a few lines and a link: for an article, a product or an event.'), 'meta' => __('Featured'), 'label' => __('Read more'), 'href' => 'https://example.com', 'layout' => 'stacked'],
            ['type' => 'quote', 'text' => __('The one email I open as soon as it arrives.'), 'author' => __('A happy reader'), 'role' => '', 'style' => 'quote'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>|null  $theme  What the blocks are drawn with: see EmailTheme. The brand kit when null.
     */
    public static function render(array $blocks, ?array $theme = null): string
    {
        $theme ??= EmailTheme::fromBrand();

        return implode("\n", array_map(fn (array $block): string => self::row(self::inner($block, $theme), (string) $block['type']), $blocks));
    }

    /**
     * Every block is a table of its own: nothing a mail program does to one can spill into the next.
     */
    private static function row(string $cell, string $type): string
    {
        $padding = match ($type) {
            'spacer', 'divider' => '0',
            'hero', 'card', 'quote', 'stats', 'coupon' => '0 0 24px 0',
            default => '0 0 16px 0',
        };

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;"><tr><td style="padding:'.$padding.';">'.$cell.'</td></tr></table>';
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $t
     */
    private static function inner(array $block, array $t): string
    {
        $font = e($t['font']);
        $headings = e($t['heading_font']);
        $prose = "font-family:{$font};font-size:16px;line-height:1.65;color:{$t['text']};";

        return match ($block['type']) {
            'heading' => sprintf(
                '<h%1$d class="nl-heading" style="margin:0;font-family:%2$s;font-size:%3$dpx;line-height:1.22;font-weight:700;letter-spacing:%4$s;color:%5$s;text-align:%6$s;">%7$s</h%1$d>',
                $block['level'], $headings, [1 => 32, 2 => 24, 3 => 19][$block['level']], $block['level'] === 3 ? '0' : '-0.015em', $t['heading'], $block['align'], e($block['text']),
            ),
            'text' => "<div class=\"nl-text\" style=\"{$prose}\">".self::fluidImages($block['html']).'</div>',
            'image' => self::image($block + ['caption' => '', 'rounded' => false], $t, $font),
            'button' => self::button($block + ['size' => 'medium', 'colour' => 'primary', 'full' => false], $t, $font),
            'divider' => self::divider((string) ($block['style'] ?? 'line'), $t),
            'spacer' => sprintf('<div style="height:%1$dpx;line-height:%1$dpx;font-size:0;">&nbsp;</div>', $block['height']),
            'columns' => self::columns([self::fluidImages($block['left']), self::fluidImages($block['right'])], fn (string $html): string => "<div class=\"nl-text\" style=\"padding:0 6px;{$prose}\">{$html}</div>"),
            'hero' => self::hero($block, $t, $font, $headings),
            'card' => self::card($block, $t, $font, $headings, $prose),
            'quote' => self::quote($block, $t, $font, $headings),
            'stats' => self::stats($block['items'], $t, $font, $headings),
            'coupon' => self::coupon($block, $t, $font, $headings),
            'html' => (string) $block['html'],
        };
    }

    /**
     * Cells side by side where there is room, one above the other where there is not, with no media
     * query (many mail programs drop the <style> it would need). The width is a calculation that turns
     * hugely negative above 460 pixels — so the minimum, the share of each cell, applies — and hugely
     * positive below — so the maximum, all of it, does. Outlook on Windows understands none of this and
     * reads the table written for it in the comments.
     *
     * @param  list<string>  $cells
     * @param  callable(string): string  $wrap
     * @param  list<int>|null  $shares  Percentages of each cell; equal when null.
     */
    private static function columns(array $cells, callable $wrap, ?array $shares = null): string
    {
        $shares ??= array_fill(0, count($cells), (int) floor(100 / count($cells)));
        $html = '<div style="font-size:0;text-align:center;">'
            .'<!--[if mso]><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><![endif]-->';

        foreach ($cells as $index => $cell) {
            $html .= "<!--[if mso]><td width=\"{$shares[$index]}%\" valign=\"top\"><![endif]-->"
                ."<div style=\"display:inline-block;vertical-align:top;width:100%;min-width:{$shares[$index]}%;max-width:100%;width:calc((460px - 100%) * 460);text-align:left;\">"
                .$wrap($cell).'</div>'
                .'<!--[if mso]></td><![endif]-->';
        }

        return $html.'<!--[if mso]></tr></table><![endif]--></div>';
    }

    /**
     * A picture placed inside a text never grows wider than the text, also where <style> is dropped.
     */
    private static function fluidImages(string $html): string
    {
        return (string) preg_replace('/<img(?![^>]*\bstyle=)/i', '<img style="max-width:100%;height:auto;border:0;"', $html);
    }

    /**
     * Plain text written in a field: escaped, its line breaks kept.
     */
    private static function lines(string $text): string
    {
        return nl2br(e($text), false);
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $t
     */
    private static function image(array $block, array $t, string $font): string
    {
        $radius = $block['rounded'] ? 'border-radius:'.(int) $t['radius'].'px;' : '';

        // 600 is the width starter templates give the content: the attribute keeps Outlook from
        // showing the picture at its natural size.
        $image = sprintf(
            '<img src="%s" alt="%s" width="%d" style="display:block;width:%d%%;max-width:100%%;height:auto;border:0;outline:none;text-decoration:none;%s%s">',
            e($block['src']), e($block['alt']), (int) round(600 * $block['width'] / 100), $block['width'],
            ['left' => 'margin:0 auto 0 0;', 'center' => 'margin:0 auto;', 'right' => 'margin:0 0 0 auto;'][$block['align']], $radius,
        );
        $image = $block['href'] === '' ? $image : '<a href="'.e($block['href']).'" style="text-decoration:none;">'.$image.'</a>';

        return $block['caption'] === '' ? $image : $image."<div class=\"nl-muted\" style=\"padding-top:8px;font-family:{$font};font-size:13px;line-height:1.5;color:{$t['muted']};text-align:{$block['align']};\">".e($block['caption']).'</div>';
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $t
     */
    private static function button(array $block, array $t, string $font): string
    {
        $colour = $block['colour'] === 'secondary' ? $t['secondary'] : $t['primary'];

        return $block['style'] === 'filled'
            ? self::action($block['label'], $block['href'], $colour, BrandKit::inkOn($colour), $colour, $t, $font, $block['size'], $block['align'], $block['full'])
            : self::action($block['label'], $block['href'], $t['surface'], EmailTheme::readable($colour, $t['surface']), $colour, $t, $font, $block['size'], $block['align'], $block['full'], 'nl-surface nl-outline');
    }

    /**
     * A button: a cell of colour holding a link, which every mail program draws. On a fill its label
     * keeps its colour in dark mode too (the important colour wins over the dark rules of the template);
     * an outlined one, on the surface, takes the colour of links instead.
     *
     * @param  array<string, mixed>  $t
     */
    private static function action(string $label, string $href, string $fill, string $ink, string $border, array $t, string $font, string $size = 'medium', string $align = 'left', bool $full = false, string $class = ''): string
    {
        [$padding, $fontSize] = ['small' => ['9px 18px', 14], 'medium' => ['13px 28px', 16], 'large' => ['17px 36px', 18]][$size] ?? ['13px 28px', 16];
        $radius = (int) $t['radius'];
        $classes = $class === '' ? '' : " class=\"{$class}\"";
        $outlined = str_contains($class, 'nl-surface');
        $colour = $outlined ? "color:{$ink};" : "color:{$ink};color:{$ink} !important;";

        return sprintf(
            '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="%1$s"%2$s style="border-collapse:separate;margin:%3$s;"><tr>'
            .'<td align="center"%4$s bgcolor="%5$s" style="border-radius:%6$dpx;background-color:%5$s;border:2px solid %7$s;">'
            .'<a href="%8$s"%15$s style="display:%9$s;padding:%10$s;font-family:%11$s;font-size:%12$dpx;line-height:1.25;font-weight:700;%13$stext-decoration:none;border-radius:%6$dpx;">%14$s</a>'
            .'</td></tr></table>',
            $full ? 'center' : $align, $full ? ' width="100%"' : '', $full ? '0' : ['left' => '0 auto 0 0', 'center' => '0 auto', 'right' => '0 0 0 auto'][$align] ?? '0 auto 0 0',
            $classes, $fill, $radius, $border, e($href), $full ? 'block' : 'inline-block', $padding, $font, $fontSize, $colour, e($label), $outlined ? ' class="nl-link"' : '',
        );
    }

    /**
     * @param  array<string, mixed>  $t
     */
    private static function divider(string $style, array $t): string
    {
        return match ($style) {
            'dashed' => "<div class=\"nl-line\" style=\"border-top:2px dashed {$t['line']};font-size:0;line-height:0;margin:12px 0 28px 0;\">&nbsp;</div>",
            'dots' => "<div class=\"nl-muted\" style=\"margin:6px 0 22px 0;text-align:center;font-family:Georgia,'Times New Roman',serif;font-size:20px;line-height:1;letter-spacing:14px;color:{$t['muted']};\">&bull;&bull;&bull;</div>",
            'accent' => "<table role=\"presentation\" align=\"center\" width=\"56\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" style=\"margin:10px auto 30px auto;\"><tr><td bgcolor=\"{$t['primary']}\" height=\"4\" style=\"height:4px;background-color:{$t['primary']};border-radius:2px;font-size:0;line-height:0;\">&nbsp;</td></tr></table>",
            default => "<div class=\"nl-line\" style=\"border-top:1px solid {$t['line']};font-size:0;line-height:0;margin:8px 0 24px 0;\">&nbsp;</div>",
        };
    }

    /**
     * A large opening: on the primary or secondary colour, a gradient of both, a tint, or a picture
     * darkened so that white text reads on it.
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $t
     */
    private static function hero(array $block, array $t, string $font, string $headings): string
    {
        $middle = BrandKit::mix($t['primary'], $t['secondary'], 0.5);
        [$fill, $image, $ink, $class] = match ($block['background']) {
            'primary' => [$t['primary'], '', $t['on_primary'], ''],
            'secondary' => [$t['secondary'], '', $t['on_secondary'], ''],
            'tint' => [$t['tint'], '', $t['heading'], 'nl-tint'],
            'image' => ['#111827', "background-image:linear-gradient(rgba(0,0,0,0.42),rgba(0,0,0,0.58)),url('".e($block['image'])."');background-size:cover;background-position:center;", '#ffffff', ''],
            default => [$t['primary'], "background-image:linear-gradient(135deg,{$t['primary']} 0%,{$middle} 55%,{$t['secondary']} 100%);", BrandKit::inkOn($middle), ''],
        };
        $soft = $block['background'] === 'image' ? '#ffffff' : BrandKit::mix($ink, $fill, 0.86);
        $tinted = $block['background'] === 'tint';
        $titleClass = $tinted ? 'nl-display nl-heading' : 'nl-display';
        $softClass = $tinted ? ' class="nl-text"' : '';
        $radius = (int) $t['radius'];

        $kicker = $block['kicker'] === '' ? '' : "<div{$softClass} style=\"padding-bottom:14px;font-family:{$font};font-size:12px;line-height:1.4;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:".($tinted ? $t['link'] : $soft).';">'.e($block['kicker']).'</div>';
        $text = $block['text'] === '' ? '' : "<div{$softClass} style=\"padding-top:14px;font-family:{$font};font-size:17px;line-height:1.6;color:{$soft};\">".self::lines($block['text']).'</div>';
        $button = $block['label'] === '' ? '' : '<div style="padding-top:26px;">'.($tinted
            ? self::action($block['label'], $block['href'], $t['primary'], $t['on_primary'], $t['primary'], $t, $font, 'large', $block['align'])
            : self::action($block['label'], $block['href'], $ink, $block['background'] === 'image' ? '#111827' : $fill, $ink, $t, $font, 'large', $block['align'])).'</div>';
        $background = $block['background'] === 'image' ? ' background="'.e($block['image']).'"' : '';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr>'
            .'<td align="'.$block['align'].'"'.($class === '' ? '' : " class=\"{$class}\"")." bgcolor=\"{$fill}\"{$background} style=\"background-color:{$fill};{$image}border-radius:{$radius}px;padding:52px 40px 54px 40px;text-align:{$block['align']};\">"
            .$kicker
            ."<div class=\"{$titleClass}\" style=\"font-family:{$headings};font-size:38px;line-height:1.1;font-weight:800;letter-spacing:-0.025em;color:{$ink};\">".e($block['title']).'</div>'
            .$text.$button
            .'</td></tr></table>';
    }

    /**
     * A picture above (or beside) a title, a few lines and a link.
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $t
     */
    private static function card(array $block, array $t, string $font, string $headings, string $prose): string
    {
        $radius = (int) $t['radius'];
        $side = $block['layout'] === 'side' && $block['image'] !== '';
        $picture = fn (string $corners, int $width): string => $block['image'] === '' ? '' : ($block['href'] !== '' ? '<a href="'.e($block['href']).'" style="text-decoration:none;">' : '')
            .'<img src="'.e($block['image']).'" alt="'.e($block['alt'])."\" width=\"{$width}\" style=\"display:block;width:100%;max-width:100%;height:auto;border:0;border-radius:{$corners};\">"
            .($block['href'] !== '' ? '</a>' : '');

        $content = ($block['meta'] === '' ? '' : "<div class=\"nl-link\" style=\"padding-bottom:8px;font-family:{$font};font-size:12px;line-height:1.4;font-weight:700;letter-spacing:0.12em;text-transform:uppercase;color:{$t['link']};\">".e($block['meta']).'</div>')
            ."<div class=\"nl-heading\" style=\"font-family:{$headings};font-size:21px;line-height:1.3;font-weight:700;color:{$t['heading']};\">".e($block['title']).'</div>'
            .($block['text'] === '' ? '' : "<div class=\"nl-text\" style=\"padding-top:8px;{$prose}font-size:15px;\">".self::lines($block['text']).'</div>')
            .($block['label'] === '' ? '' : "<div style=\"padding-top:16px;font-family:{$font};font-size:15px;line-height:1.4;font-weight:700;\"><a class=\"nl-link\" href=\"".e($block['href'])."\" style=\"color:{$t['link']};text-decoration:none;\">".e($block['label']).' &rarr;</a></div>');

        $frame = "<table role=\"presentation\" class=\"nl-surface nl-line\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" bgcolor=\"{$t['surface']}\" style=\"background-color:{$t['surface']};border:1px solid {$t['line']};border-radius:{$radius}px;border-collapse:separate;\">";

        if ($side) {
            $inner = max(0, $radius - 1).'px';

            return $frame.'<tr><td style="padding:0;">'.self::columns(
                [$picture("{$inner} 0 0 {$inner}", 236), '<div class="px" style="padding:22px 24px;text-align:left;">'.$content.'</div>'],
                fn (string $html): string => $html,
                [40, 60],
            ).'</td></tr></table>';
        }

        $corners = max(0, $radius - 1).'px '.max(0, $radius - 1).'px 0 0';

        return $frame
            .($block['image'] === '' ? '' : '<tr><td style="padding:0;line-height:0;">'.$picture($corners, 598).'</td></tr>')
            .'<tr><td class="px" style="padding:24px 26px 26px 26px;text-align:left;">'.$content.'</td></tr></table>';
    }

    /**
     * A quotation with who said it, a note on a tint, or a statement on the primary colour.
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $t
     */
    private static function quote(array $block, array $t, string $font, string $headings): string
    {
        $radius = (int) $t['radius'];
        $who = trim($block['author'].($block['author'] !== '' && $block['role'] !== '' ? ' · ' : '').$block['role']);

        return match ($block['style']) {
            'note' => "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" style=\"border-collapse:separate;\"><tr><td class=\"nl-tint\" bgcolor=\"{$t['tint']}\" style=\"background-color:{$t['tint']};border-left:4px solid {$t['primary']};border-radius:{$radius}px;padding:18px 22px;\">"
                ."<div class=\"nl-text\" style=\"font-family:{$font};font-size:15px;line-height:1.6;color:{$t['text']};\">".self::lines($block['text']).'</div>'
                .($who === '' ? '' : "<div class=\"nl-muted\" style=\"padding-top:8px;font-family:{$font};font-size:13px;line-height:1.4;font-weight:600;color:{$t['muted']};\">".e($who).'</div>')
                .'</td></tr></table>',
            'highlight' => "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" style=\"border-collapse:separate;\"><tr><td align=\"center\" bgcolor=\"{$t['primary']}\" style=\"background-color:{$t['primary']};border-radius:{$radius}px;padding:38px 34px;text-align:center;\">"
                ."<div style=\"font-family:{$headings};font-size:24px;line-height:1.35;font-weight:700;letter-spacing:-0.01em;color:{$t['on_primary']};\">".self::lines($block['text']).'</div>'
                .($who === '' ? '' : '<div style="padding-top:14px;font-family:'.$font.';font-size:14px;line-height:1.4;color:'.BrandKit::mix($t['on_primary'], $t['primary'], 0.8).';">— '.e($who).'</div>')
                .'</td></tr></table>',
            default => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="center" style="padding:8px 24px;text-align:center;">'
                ."<div style=\"font-family:Georgia,'Times New Roman',serif;font-size:64px;line-height:0.9;height:40px;color:{$t['primary']};\">&ldquo;</div>"
                ."<div class=\"nl-heading\" style=\"font-family:{$headings};font-size:21px;line-height:1.5;font-style:italic;color:{$t['heading']};\">".self::lines($block['text']).'</div>'
                .($block['author'] === '' ? '' : "<div style=\"padding-top:16px;font-family:{$font};font-size:14px;line-height:1.4;\"><strong class=\"nl-heading\" style=\"color:{$t['heading']};\">".e($block['author']).'</strong>'
                    .($block['role'] === '' ? '' : "<span class=\"nl-muted\" style=\"color:{$t['muted']};\"> · ".e($block['role']).'</span>').'</div>')
                .'</td></tr></table>',
        };
    }

    /**
     * Figures side by side on a tint, each with its label. Always in one row: a figure is short.
     *
     * @param  list<array{value: string, label: string}>  $items
     * @param  array<string, mixed>  $t
     */
    private static function stats(array $items, array $t, string $font, string $headings): string
    {
        $count = max(1, count($items));
        $size = [1 => 44, 2 => 40, 3 => 32, 4 => 26][$count] ?? 26;
        $width = (int) floor(100 / $count);
        $cells = '';

        foreach (array_values($items) as $index => $item) {
            $divider = $index === 0 ? '' : "border-left:1px solid {$t['line']};";
            $cells .= "<td align=\"center\" valign=\"top\" width=\"{$width}%\" class=\"nl-line\" style=\"padding:26px 10px;{$divider}text-align:center;\">"
                ."<div class=\"nl-link\" style=\"font-family:{$headings};font-size:{$size}px;line-height:1.1;font-weight:800;letter-spacing:-0.02em;color:{$t['link']};\">".e($item['value']).'</div>'
                .($item['label'] === '' ? '' : "<div class=\"nl-muted\" style=\"padding-top:6px;font-family:{$font};font-size:13px;line-height:1.4;color:{$t['muted']};\">".e($item['label']).'</div>')
                .'</td>';
        }

        return "<table role=\"presentation\" class=\"nl-tint\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" bgcolor=\"{$t['tint']}\" style=\"background-color:{$t['tint']};border-radius:".(int) $t['radius']."px;border-collapse:separate;\"><tr>{$cells}</tr></table>";
    }

    /**
     * A code to copy inside a dashed border, with what it gives and, if wanted, where to use it.
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $t
     */
    private static function coupon(array $block, array $t, string $font, string $headings): string
    {
        $radius = (int) $t['radius'];

        return "<table role=\"presentation\" class=\"nl-tint\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" bgcolor=\"{$t['tint']}\" style=\"background-color:{$t['tint']};border:2px dashed {$t['primary']};border-radius:{$radius}px;border-collapse:separate;\"><tr><td align=\"center\" style=\"padding:28px 24px;text-align:center;\">"
            .($block['title'] === '' ? '' : "<div class=\"nl-heading\" style=\"padding-bottom:14px;font-family:{$headings};font-size:20px;line-height:1.3;font-weight:700;color:{$t['heading']};\">".e($block['title']).'</div>')
            ."<span class=\"nl-surface nl-link\" style=\"display:inline-block;padding:12px 24px;background-color:{$t['surface']};border-radius:{$radius}px;font-family:'Courier New',Courier,monospace;font-size:26px;line-height:1.2;font-weight:700;letter-spacing:0.18em;color:{$t['link']};\">".e($block['code']).'</span>'
            .($block['text'] === '' ? '' : "<div class=\"nl-muted\" style=\"padding-top:12px;font-family:{$font};font-size:13px;line-height:1.5;color:{$t['muted']};\">".self::lines($block['text']).'</div>')
            .($block['label'] === '' ? '' : '<div style="padding-top:18px;">'.self::action($block['label'], $block['href'], $t['primary'], $t['on_primary'], $t['primary'], $t, $font, 'medium', 'center').'</div>')
            .'</td></tr></table>';
    }
}
