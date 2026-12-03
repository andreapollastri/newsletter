<?php

namespace App\Support;

use App\Models\Message;

/**
 * Builds newsletter email HTML. Shared by real sends, test sends and in-panel previews so all three
 * render exactly the same markup.
 */
class NewsletterHtml
{
    /**
     * Sample message body used when previewing a template on its own.
     */
    public const SAMPLE_BODY = '<h2>Your headline goes here</h2>'
        .'<p>This is sample content used to preview the template. When you send a message, its content replaces the <code>{{body}}</code> placeholder.</p>'
        .'<p><a href="https://example.com">A sample link</a></p>';

    /** Where "Powered by newsletter" leads. */
    public const string BADGE_URL = 'https://newsletter.web.ap.it';

    /**
     * "Powered by newsletter": a small mark on white at the very end of every email, linking to the
     * site of the project.
     *
     * It is not part of any template and there is no setting for it: it is written after the template
     * and the message have been put together, in everything that goes out and in every preview, so
     * that what is seen is what is sent. Its styles are inline and marked `!important`, so that the
     * styles of a template cannot hide it. The word is set in an italic serif every mail program has,
     * closed by a blue full stop: no picture to block, nothing to download.
     */
    public static function badge(): string
    {
        $important = fn (string $styles): string => implode(';', array_map(fn (string $style): string => "{$style} !important", explode(';', $styles)));

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="'.$important('display:table;visibility:visible;opacity:1;width:100%;max-height:none;margin:0').';">'
            .'<tr><td align="center" style="'.$important('display:table-cell;visibility:visible;padding:12px 12px 28px 12px;font-size:11px;line-height:16px').';">'
            .'<a href="'.self::BADGE_URL.'" target="_blank" rel="noopener" style="'.$important('display:inline-block;visibility:visible;opacity:1;background-color:#ffffff;border:1px solid #e5e7eb;border-radius:999px;padding:6px 14px 6px 13px;text-decoration:none;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:11px;line-height:16px;color:#6b7280').';">'
            .'Powered by&nbsp;<span style="'.$important('font-family:Georgia,Times New Roman,serif;font-style:italic;font-weight:700;font-size:14px;letter-spacing:-0.01em;color:#111827').';">newsletter</span>'
            .'<span style="'.$important('font-family:Georgia,Times New Roman,serif;font-weight:700;font-size:14px;color:#2563eb').';">.</span>'
            .'</a></td></tr></table>';
    }

    /**
     * The email with the mark at its end: inside the body when there is one, after everything otherwise.
     */
    public static function withBadge(string $html): string
    {
        $position = strripos($html, '</body>');

        return $position === false ? $html.self::badge() : substr($html, 0, $position).self::badge().substr($html, $position);
    }

    /** The same mark for the plain-text part. */
    public static function textBadge(): string
    {
        return 'Powered by newsletter: '.self::BADGE_URL;
    }

    /**
     * Merge the message body into its template ({{body}} placeholder, or appended when missing).
     */
    public static function compose(Message $message): string
    {
        $message->loadMissing('template');

        return static::mergeIntoTemplate($message->template?->html_content, (string) $message->html_content);
    }

    public static function mergeIntoTemplate(?string $templateHtml, string $body): string
    {
        if ($templateHtml === null || $templateHtml === '') {
            return $body;
        }

        if (str_contains($templateHtml, '{{body}}')) {
            return str_replace('{{body}}', $body, $templateHtml);
        }

        return $templateHtml.$body;
    }

    /**
     * Make relative image sources absolute so they load in mail clients (uploads live on the public disk).
     */
    public static function absolutizeImageSources(string $html): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');

        return preg_replace_callback(
            '/src=["\'](?!https?:\/\/|\/\/|data:|cid:)([^"\']+)["\']/i',
            function (array $matches) use ($baseUrl): string {
                $path = ltrim($matches[1], '/');

                if (! str_starts_with($path, 'storage/')) {
                    $path = 'storage/'.$path;
                }

                return 'src="'.$baseUrl.'/'.$path.'"';
            },
            $html,
        ) ?? $html;
    }

    /**
     * Replaces the merge tags: `{{name}}`, `{{email}}`, `{{unsubscribe_url}}`, `{{preferences_url}}`,
     * `{{view_in_browser_url}}`, `{{organisation_name}}`, `{{organisation_address}}` and `{{field.KEY}}`
     * for a custom field. A tag can carry what to write when the value is empty: `{{name|there}}`.
     *
     * Tags are replaced as text, nothing in them is evaluated. In HTML the values of custom fields and
     * the organisation's details are escaped; name and email are written as they are, as in 2.x. A
     * subject line and a plain-text part are plain text.
     *
     * @param  array<string, mixed>  $fields  values of the subscriber's custom fields, by key
     * @param  array{preferences_url?: string, view_in_browser_url?: string}  $links
     */
    public static function fillPlaceholders(string $content, string $name, string $email, string $unsubscribeUrl, array $fields = [], bool $html = true, array $links = []): string
    {
        $escape = fn (string $value): string => $html ? e($value) : $value;

        return preg_replace_callback(
            '/\{\{\s*(name|email|unsubscribe_url|preferences_url|view_in_browser_url|organisation_name|organisation_address|field\.[a-z][a-z0-9_]*)\s*(?:\|([^{}]*))?\}\}/',
            function (array $match) use ($name, $email, $unsubscribeUrl, $fields, $links, $escape): string {
                $value = match ($match[1]) {
                    'name' => $name,
                    'email' => $email,
                    'unsubscribe_url' => $unsubscribeUrl,
                    'preferences_url' => $links['preferences_url'] ?? $unsubscribeUrl,
                    'view_in_browser_url' => $links['view_in_browser_url'] ?? '#',
                    'organisation_name' => $escape(Organisation::name()),
                    'organisation_address' => $escape(Organisation::address()),
                    default => $escape(self::fieldText($fields[substr($match[1], 6)] ?? null)),
                };

                return $value !== '' ? $value : trim($match[2] ?? '');
            },
            $content,
        ) ?? $content;
    }

    /**
     * Writes the preheader — the line mail programs show after the subject — at the top of the body,
     * hidden from the message itself and followed by enough blanks to keep the first words of the
     * content out of the preview.
     */
    public static function withPreheader(string $html, ?string $preheader): string
    {
        $preheader = trim((string) $preheader);

        if ($preheader === '') {
            return $html;
        }

        $block = '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">'
            .e($preheader).str_repeat('&#847;&zwnj;&nbsp;', 60).'</div>';

        $withBlock = preg_replace('/<body\b[^>]*>/i', '$0'.$block, $html, 1, $count);

        return $count === 1 && $withBlock !== null ? $withBlock : $block.$html;
    }

    private static function fieldText(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? __('Yes') : __('No'),
            is_array($value) => implode(', ', array_filter($value, is_string(...))),
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * Full email for an in-panel preview, personalised with the given recipient details.
     */
    public static function preview(Message $message, string $name, string $email): string
    {
        return static::fillPlaceholders(
            static::withBadge(static::absolutizeImageSources(static::compose($message))),
            $name,
            $email,
            '#',
        );
    }
}
