<?php

namespace App\Support;

use App\Models\CustomField;
use App\Models\Message;

/**
 * What is worth a look before a message goes out. Problems stop the sending; warnings are advice.
 *
 * Links are judged by their form only: the server never follows a link found in a message.
 */
final class MessageChecklist
{
    /** Gmail shows "[Message clipped]" and hides the rest — tracking pixel included — above this size. */
    public const int GMAIL_CLIP_BYTES = 102 * 1024;

    private const array MERGE_TAGS = ['body', 'name', 'email', 'unsubscribe_url', 'preferences_url', 'view_in_browser_url', 'organisation_name', 'organisation_address'];

    /**
     * @return list<array{key: string, level: 'ok'|'warning'|'problem', title: string, detail: string}>
     */
    public static function for(Message $message): array
    {
        $message->loadMissing(['template', 'senderIdentity']);
        $html = NewsletterHtml::compose($message);
        $everything = $message->subject.' '.$message->preheader.' '.$html.' '.$message->text_content;

        return [
            self::subject($message),
            self::preheader($message),
            self::sender($message),
            self::audience($message),
            self::unsubscribe($html),
            self::address($html),
            self::links($html),
            self::images($html),
            self::mergeTags($everything),
            self::size($html),
        ];
    }

    /**
     * @param  list<array{level: string}>  $items
     */
    public static function blocks(array $items): bool
    {
        return in_array('problem', array_column($items, 'level'), true);
    }

    /**
     * @return array{key: string, level: 'ok'|'warning'|'problem', title: string, detail: string}
     */
    private static function item(string $key, string $level, string $title, string $detail = ''): array
    {
        return ['key' => $key, 'level' => $level, 'title' => $title, 'detail' => $detail];
    }

    private static function subject(Message $message): array
    {
        $length = mb_strlen(trim((string) $message->subject));

        return match (true) {
            $length === 0 => self::item('subject', 'problem', __('The message has no subject.')),
            $length > 90 => self::item('subject', 'warning', __('The subject is long.'), __(':count characters: most mail programs show about 60, phones fewer.', ['count' => $length])),
            default => self::item('subject', 'ok', __('Subject'), __(':count characters.', ['count' => $length])),
        };
    }

    private static function preheader(Message $message): array
    {
        return trim((string) $message->preheader) === ''
            ? self::item('preheader', 'warning', __('No preheader.'), __('Mail programs will show the first words of the message after the subject.'))
            : self::item('preheader', 'ok', __('Preheader'), (string) $message->preheader);
    }

    private static function sender(Message $message): array
    {
        $identity = $message->senderIdentity;

        if ($identity === null) {
            return self::item('sender', 'ok', __('Sender'), trim(config('mail.from.name').' <'.config('mail.from.address').'>'));
        }

        return $identity->isVerified()
            ? self::item('sender', 'ok', __('Sender'), $identity->name.' <'.$identity->email.'>')
            : self::item('sender', 'problem', __('The sender address has not been confirmed.'), __('Open the link sent to :email, or choose another sender.', ['email' => $identity->email]));
    }

    private static function audience(Message $message): array
    {
        $count = $message->targetSubscribers()->count();

        return $count === 0
            ? self::item('audience', 'problem', __('Nobody would receive this message.'), __('No confirmed subscriber matches the audience.'))
            : self::item('audience', 'ok', __('Audience'), trans_choice('{1} :count recipient.|[2,*] :count recipients.', $count, ['count' => $count]));
    }

    private static function unsubscribe(string $html): array
    {
        return preg_match('/\{\{\s*(unsubscribe_url|preferences_url)\s*\}\}/', $html) === 1
            ? self::item('unsubscribe', 'ok', __('Unsubscribe link'), __('The content has a link to leave.'))
            : self::item('unsubscribe', 'warning', __('No unsubscribe link in the content.'), __('Mail programs get the one-click header anyway, but the law of most countries asks for a visible link: add {{unsubscribe_url}}.'));
    }

    private static function address(string $html): array
    {
        $address = Organisation::address();

        if ($address === '') {
            return self::item('address', 'warning', __('No postal address.'), __('Marketing emails must say who sends them and where they are: set the address in Settings, then add {{organisation_address}} to the template.'));
        }

        return str_contains($html, 'organisation_address') || str_contains(html_entity_decode(strip_tags($html)), $address)
            ? self::item('address', 'ok', __('Postal address'), $address)
            : self::item('address', 'warning', __('The postal address is not in the content.'), __('Add {{organisation_address}} to the template.'));
    }

    private static function links(string $html): array
    {
        preg_match_all('/<a\b[^>]*?href=(["\'])(.*?)\1/is', $html, $matches);

        $links = array_map(fn (string $href): string => trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5)), $matches[2]);
        $empty = count(array_filter($links, fn (string $href): bool => $href === '' || $href === '#'));
        $relative = count(array_filter($links, fn (string $href): bool => $href !== '' && $href !== '#' && preg_match('/^(https?:|mailto:|tel:|sms:|\{\{|#.)/i', $href) !== 1));
        $insecure = count(array_filter($links, fn (string $href): bool => stripos($href, 'http://') === 0));
        // The sample address of the ready-made sections of the block editor, left where a real one should be.
        $placeholder = count(array_filter($links, fn (string $href): bool => preg_match('#^https?://(www\.)?example\.(com|org|net)(/|$|\?)#i', $href) === 1));

        $notes = array_filter([
            $empty > 0 ? trans_choice('{1} :count link goes nowhere.|[2,*] :count links go nowhere.', $empty, ['count' => $empty]) : null,
            $relative > 0 ? trans_choice('{1} :count link has no full address.|[2,*] :count links have no full address.', $relative, ['count' => $relative]) : null,
            $insecure > 0 ? trans_choice('{1} :count link is not HTTPS.|[2,*] :count links are not HTTPS.', $insecure, ['count' => $insecure]) : null,
            $placeholder > 0 ? trans_choice('{1} :count link still leads to example.com.|[2,*] :count links still lead to example.com.', $placeholder, ['count' => $placeholder]) : null,
        ]);

        return $notes !== []
            ? self::item('links', 'warning', __('Some links need a look.'), implode(' ', $notes))
            : self::item('links', 'ok', __('Links'), trans_choice('{0} No links.|{1} :count link, well formed.|[2,*] :count links, all well formed.', count($links), ['count' => count($links)]));
    }

    private static function images(string $html): array
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $matches);

        $withoutAlt = count(array_filter($matches[0], fn (string $tag): bool => preg_match('/\balt\s*=/i', $tag) !== 1));

        return $withoutAlt > 0
            ? self::item('images', 'warning', __('Images without a description.'), trans_choice('{1} :count image has no alt text: who cannot see images gets nothing.|[2,*] :count images have no alt text: who cannot see images gets nothing.', $withoutAlt, ['count' => $withoutAlt]))
            : self::item('images', 'ok', __('Images'), trans_choice('{0} No images.|{1} :count image, described.|[2,*] :count images, all described.', count($matches[0]), ['count' => count($matches[0])]));
    }

    private static function mergeTags(string $content): array
    {
        preg_match_all('/\{\{\s*([^{}|]+?)\s*(?:\|[^{}]*)?\}\}/', $content, $matches);

        $fields = CustomField::query()->pluck('key')->map(fn (string $key): string => 'field.'.$key)->all();
        $unknown = array_values(array_unique(array_filter($matches[1], fn (string $tag): bool => ! in_array($tag, [...self::MERGE_TAGS, ...$fields], true))));

        return $unknown !== []
            ? self::item('merge_tags', 'warning', __('Merge tags that will not be replaced.'), implode(', ', array_map(fn (string $tag): string => '{{'.$tag.'}}', array_slice($unknown, 0, 8))))
            : self::item('merge_tags', 'ok', __('Merge tags'), trans_choice('{0} None used.|{1} :count used, known.|[2,*] :count used, all known.', count(array_unique($matches[1])), ['count' => count(array_unique($matches[1]))]));
    }

    private static function size(string $html): array
    {
        $bytes = strlen($html);
        $size = number_format($bytes / 1024, 0).' KB';

        return $bytes > self::GMAIL_CLIP_BYTES
            ? self::item('size', 'warning', __('The message is heavy.'), __(':size: Gmail cuts messages above 102 KB and hides the rest, the unsubscribe link included.', ['size' => $size]))
            : self::item('size', 'ok', __('Size'), $size);
    }
}
