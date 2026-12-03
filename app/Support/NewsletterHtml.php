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
            static::absolutizeImageSources(static::compose($message)),
            $name,
            $email,
            '#',
        );
    }
}
