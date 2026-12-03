<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * The block editor's content, and the HTML it becomes.
 *
 * The HTML is written here, on the server, with tables and inline styles only — the common ground of
 * mail programs, Outlook included. So what the editor previews is exactly what is stored and sent, the
 * browser never compiles anything, and blocks created outside the editor render the same way.
 */
final class EmailBlocks
{
    public const int MAX_BLOCKS = 80;

    public const array TYPES = ['heading', 'text', 'image', 'button', 'divider', 'spacer', 'columns'];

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
        $text = fn (string $key, int $max): string => mb_substr(trim((string) (is_scalar($block[$key] ?? '') ? $block[$key] ?? '' : '')), 0, $max);
        $html = fn (mixed $value): string => is_string($value) && strlen($value) <= 100_000 ? $value : $fail(__('the text is too long.'));
        $align = in_array($block['align'] ?? null, self::ALIGNMENTS, true) ? $block['align'] : 'left';
        $url = function (string $key, bool $required) use ($text, $fail): string {
            $value = $text($key, 2000);

            if ($value === '') {
                return $required ? $fail(__('the address is missing.')) : '';
            }

            return preg_match(self::URL, $value) === 1 ? $value : $fail(__('":value" is not an address that works in an email. Start it with https://', ['value' => mb_substr($value, 0, 60)]));
        };

        return match ($block['type'] ?? null) {
            'heading' => [
                'type' => 'heading',
                'text' => $text('text', 300) !== '' ? $text('text', 300) : $fail(__('the heading is empty.')),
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
                'align' => in_array($block['align'] ?? null, self::ALIGNMENTS, true) ? $block['align'] : 'center',
            ],
            'button' => [
                'type' => 'button',
                'label' => $text('label', 120) !== '' ? $text('label', 120) : $fail(__('the button has no text.')),
                'href' => $url('href', true),
                'align' => in_array($block['align'] ?? null, self::ALIGNMENTS, true) ? $block['align'] : 'center',
                'style' => ($block['style'] ?? 'filled') === 'outline' ? 'outline' : 'filled',
            ],
            'divider' => ['type' => 'divider'],
            'spacer' => ['type' => 'spacer', 'height' => max(8, min(96, (int) ($block['height'] ?? 24)))],
            'columns' => ['type' => 'columns', 'left' => $html($block['left'] ?? ''), 'right' => $html($block['right'] ?? '')],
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
            ['type' => 'heading', 'text' => __('Your headline goes here'), 'level' => 1, 'align' => 'left'],
            ['type' => 'text', 'html' => '<p>'.e(__('This is sample content, to show how a message looks. Headings, text, images and buttons take the colours and the font of your brand kit.')).'</p>'],
            ['type' => 'button', 'label' => __('Call to action'), 'href' => 'https://example.com', 'align' => 'left', 'style' => 'filled'],
            ['type' => 'divider'],
            ['type' => 'columns', 'left' => '<p><strong>'.e(__('First column')).'</strong><br>'.e(__('Two columns sit side by side on a computer and one above the other on a phone.')).'</p>', 'right' => '<p><strong>'.e(__('Second column')).'</strong><br>'.e(__('Use them for two products, two articles, a picture and its text.')).'</p>'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  array{accent: string, text: string, surface?: string, font: string, radius: int}|null  $brand
     */
    public static function render(array $blocks, ?array $brand = null): string
    {
        $brand ??= BrandKit::get();

        return implode("\n", array_map(fn (array $block): string => self::row(self::inner($block, $brand), $block['type']), $blocks));
    }

    /**
     * Every block is a table of its own: nothing a mail program does to one can spill into the next.
     */
    private static function row(string $cell, string $type): string
    {
        $padding = in_array($type, ['spacer', 'divider'], true) ? '0' : '0 0 16px 0';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;"><tr><td style="padding:'.$padding.';">'.$cell.'</td></tr></table>';
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array{accent: string, text: string, surface?: string, font: string, radius: int}  $brand
     */
    private static function inner(array $block, array $brand): string
    {
        $font = e(BrandKit::fontStack($brand));
        $ink = e($brand['text']);
        $accent = e($brand['accent']);
        $prose = "font-family:{$font};font-size:16px;line-height:1.6;color:{$ink};";

        return match ($block['type']) {
            'heading' => sprintf(
                '<h%1$d style="margin:0;font-family:%2$s;font-size:%3$dpx;line-height:1.25;font-weight:700;color:%4$s;text-align:%5$s;">%6$s</h%1$d>',
                $block['level'], $font, [1 => 30, 2 => 24, 3 => 19][$block['level']], $ink, $block['align'], e($block['text']),
            ),
            'text' => "<div style=\"{$prose}\">".self::fluidImages($block['html']).'</div>',
            'image' => self::image($block),
            'button' => self::button($block, $brand, $font, $accent),
            'divider' => '<div style="border-top:1px solid #e5e7eb;font-size:0;line-height:0;margin:8px 0 24px 0;">&nbsp;</div>',
            'spacer' => sprintf('<div style="height:%1$dpx;line-height:%1$dpx;font-size:0;">&nbsp;</div>', $block['height']),
            'columns' => self::columns($block, $prose),
        };
    }

    /**
     * Two cells side by side where there is room, one above the other where there is not, with no
     * media query (many mail programs drop the <style> it would need). The width is a calculation
     * that turns hugely negative above 460 pixels — so the minimum, half, applies — and hugely
     * positive below — so the maximum, all of it, does. Outlook on Windows understands none of
     * this and reads the table written for it in the comments.
     *
     * @param  array<string, mixed>  $block
     */
    private static function columns(array $block, string $prose): string
    {
        // The same small padding on both sides of both cells: side by side or stacked, they line up
        // with each other. (A negative margin would align them with the other blocks, but Gmail removes it.)
        $cell = fn (string $html): string => '<div style="display:inline-block;vertical-align:top;width:100%;min-width:50%;max-width:100%;width:calc((460px - 100%) * 460);text-align:left;">'
            ."<div style=\"padding:0 6px;{$prose}\">".self::fluidImages($html).'</div></div>';

        return '<div style="font-size:0;text-align:center;">'
            .'<!--[if mso]><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td width="50%" valign="top"><![endif]-->'
            .$cell($block['left'])
            .'<!--[if mso]></td><td width="50%" valign="top"><![endif]-->'
            .$cell($block['right'])
            .'<!--[if mso]></td></tr></table><![endif]-->'
            .'</div>';
    }

    /**
     * A picture placed inside a text never grows wider than the text, also where <style> is dropped.
     */
    private static function fluidImages(string $html): string
    {
        return (string) preg_replace('/<img(?![^>]*\bstyle=)/i', '<img style="max-width:100%;height:auto;border:0;"', $html);
    }

    /**
     * @param  array<string, mixed>  $block
     */
    private static function image(array $block): string
    {
        // 600 is the width starter templates give the content: the attribute keeps Outlook from
        // showing the picture at its natural size.
        $image = sprintf(
            '<img src="%s" alt="%s" width="%d" style="display:block;width:%d%%;max-width:100%%;height:auto;border:0;outline:none;text-decoration:none;%s">',
            e($block['src']), e($block['alt']), (int) round(600 * $block['width'] / 100), $block['width'],
            ['left' => 'margin:0 auto 0 0;', 'center' => 'margin:0 auto;', 'right' => 'margin:0 0 0 auto;'][$block['align']],
        );

        return $block['href'] === '' ? $image : '<a href="'.e($block['href']).'" style="text-decoration:none;">'.$image.'</a>';
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array{accent: string, text: string, surface?: string, font: string, radius: int}  $brand
     */
    private static function button(array $block, array $brand, string $font, string $accent): string
    {
        $filled = $block['style'] === 'filled';
        $ink = $filled ? BrandKit::inkOn($brand['accent']) : $accent;
        $radius = (int) $brand['radius'];

        return sprintf(
            '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="%1$s" style="border-collapse:separate;margin:%2$s;"><tr>'
            .'<td align="center" bgcolor="%3$s" style="border-radius:%4$dpx;background-color:%3$s;border:2px solid %5$s;">'
            .'<a href="%6$s" style="display:inline-block;padding:11px 24px;font-family:%7$s;font-size:16px;line-height:1.25;font-weight:600;color:%8$s;text-decoration:none;border-radius:%4$dpx;">%9$s</a>'
            .'</td></tr></table>',
            $block['align'], ['left' => '0 auto 0 0', 'center' => '0 auto', 'right' => '0 0 0 auto'][$block['align']],
            $filled ? $accent : e($brand['surface'] ?? '#ffffff'), $radius, $accent, e($block['href']), $font, $ink, e($block['label']),
        );
    }
}
