<?php

namespace App\Support;

/**
 * The plain-text part of an email, written from its HTML when nobody wrote one by hand.
 */
final class PlainText
{
    public static function fromHtml(string $html): string
    {
        $text = preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $text = preg_replace('#<!--.*?-->#s', '', $text) ?? $text;

        // A link keeps its address, unless the text already is the address.
        $text = preg_replace_callback('#<a\b[^>]*?href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is', function (array $match): string {
            $label = trim(html_entity_decode(strip_tags($match[3]), ENT_QUOTES | ENT_HTML5));
            $url = trim(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5));

            if ($url === '' || str_starts_with($url, '#')) {
                return $label;
            }

            $url = preg_replace('#^mailto:#i', '', $url) ?? $url;

            return $label === '' || $label === $url ? $url : $label.' ('.$url.')';
        }, $text) ?? $text;

        $text = preg_replace('#<img\b[^>]*?alt=(["\'])(.*?)\1[^>]*>#is', '$2', $text) ?? $text;
        $text = preg_replace('#<li\b[^>]*>#i', "\n- ", $text) ?? $text;
        $text = preg_replace('#<(br|hr)\b[^>]*>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</(p|div|h[1-6]|tr|table|ul|ol|blockquote|section|article|header|footer)>#i', "\n\n", $text) ?? $text;
        $text = preg_replace('#</(td|th)>#i', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = str_replace(["\r", "\u{00A0}", "\u{200C}", "\u{034F}"], ['', ' ', '', ''], $text);

        $lines = array_map(fn (string $line): string => trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line), explode("\n", $text));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }
}
