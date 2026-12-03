<?php

namespace App\Services;

use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Support\NewsletterHtml;
use App\Support\NewsletterUrlUtm;
use App\Support\PlainText;
use App\Support\Tracking;
use Illuminate\Support\Facades\URL;

/**
 * Turns a message into the email one person receives: template, preheader, merge tags, tracking, the
 * plain-text part and, at the very end, the "Powered by newsletter" mark. The queue, the test send, the preview and "view in browser" all come here, so
 * they cannot drift apart.
 */
class MessageRenderer
{
    /**
     * The email for a recipient of a message being sent.
     */
    public function forSend(MessageSend $send): RenderedEmail
    {
        $message = $send->message;
        $subscriber = $send->subscriber;
        $unsubscribeUrl = route('unsubscribe', $subscriber->id).'?message_send='.$send->id;
        $links = ['preferences_url' => $subscriber->preferencesUrl(), 'view_in_browser_url' => self::viewInBrowserUrl($send)];
        $fields = $this->usesFields($message) ? $subscriber->fields() : [];

        $fill = fn (string $content, bool $html = true): string => NewsletterHtml::fillPlaceholders($content, $subscriber->name ?? '', $subscriber->email, $unsubscribeUrl, $fields, $html, $links);

        $html = $fill($this->content($message));
        $text = $this->text($message, $html, $fill, $unsubscribeUrl);
        $html = NewsletterHtml::withPreheader($html, $fill((string) $message->preheader, false));

        if (Tracking::appliesTo($subscriber)) {
            $html = $this->withTracking($html, $send, (string) ($message->campaign?->slug ?? ''));
        }

        return new RenderedEmail($fill($message->variantSubject($send->variant), false), $html, $text, $unsubscribeUrl, ...$this->sender($message));
    }

    /**
     * What "view in browser" shows: the same email, without the pixel and with its links untouched.
     */
    public function forBrowser(MessageSend $send): string
    {
        $subscriber = $send->subscriber;

        return NewsletterHtml::fillPlaceholders(
            $this->content($send->message),
            $subscriber->name ?? '',
            $subscriber->email,
            route('unsubscribe', $subscriber->id).'?message_send='.$send->id,
            $this->usesFields($send->message) ? $subscriber->fields() : [],
            true,
            ['preferences_url' => $subscriber->preferencesUrl(), 'view_in_browser_url' => '#'],
        );
    }

    /**
     * The email for a preview or a test: nobody's links, nothing tracked. With a subscriber, their
     * name, address and custom fields are used.
     */
    public function sample(Message $message, string $name, string $email, ?Subscriber $subscriber = null): RenderedEmail
    {
        $fields = $subscriber !== null && $this->usesFields($message) ? $subscriber->fields() : [];
        $fill = fn (string $content, bool $html = true): string => NewsletterHtml::fillPlaceholders($content, $subscriber?->name ?? $name, $subscriber?->email ?? $email, '#', $fields, $html);

        $html = $fill($this->content($message));
        $text = $this->text($message, $html, $fill, '#');

        return new RenderedEmail($fill($message->subject, false), NewsletterHtml::withPreheader($html, $fill((string) $message->preheader, false)), $text, '#', ...$this->sender($message));
    }

    public static function viewInBrowserUrl(MessageSend $send): string
    {
        return url(URL::signedRoute('messages.view', ['messageSend' => $send->id], absolute: false));
    }

    /**
     * Template and body together. The preheader is added after the plain-text part has been read
     * from it: it is a hint for the inbox, not content.
     */
    private function content(Message $message): string
    {
        return NewsletterHtml::withBadge(NewsletterHtml::absolutizeImageSources(NewsletterHtml::compose($message)));
    }

    private function usesFields(Message $message): bool
    {
        return str_contains($message->subject.$message->preheader.$message->html_content.$message->text_content.$message->template?->html_content, 'field.');
    }

    /**
     * The plain-text part: the one written by hand, or the HTML read as text. Either way it ends with
     * the way out when it does not already say it.
     *
     * @param  callable(string, bool): string  $fill
     */
    private function text(Message $message, string $html, callable $fill, string $unsubscribeUrl): string
    {
        $written = trim((string) $message->text_content);
        $text = $written !== '' ? $fill($written, false) : PlainText::fromHtml($html);

        if ($unsubscribeUrl !== '#' && ! str_contains($text, $unsubscribeUrl)) {
            $text .= "\n\n".__('Unsubscribe').': '.$unsubscribeUrl;
        }

        // Read from the HTML, the text already ends with the mark; written by hand, it gets it here.
        if (! str_contains($text, NewsletterHtml::BADGE_URL)) {
            $text .= "\n\n".NewsletterHtml::textBadge();
        }

        return $text;
    }

    /**
     * @return array{fromName: ?string, fromEmail: ?string, replyTo: ?string}
     */
    private function sender(Message $message): array
    {
        $identity = $message->senderIdentity;

        if ($identity === null || ! $identity->isVerified()) {
            return ['fromName' => null, 'fromEmail' => null, 'replyTo' => null];
        }

        return ['fromName' => $identity->name, 'fromEmail' => $identity->email, 'replyTo' => $identity->reply_to];
    }

    private function withTracking(string $html, MessageSend $send, string $campaignSlug): string
    {
        $pixel = '<img src="'.route('tracking.open', $send->id).'" width="1" height="1" style="display:none;" alt="" />';
        $html = str_contains($html, '</body>') ? str_replace('</body>', $pixel.'</body>', $html) : $html.$pixel;

        return preg_replace_callback(
            '/<a\s+([^>]*?)href=["\']([^"\']+)["\']([^>]*)>/i',
            function (array $match) use ($send, $campaignSlug): string {
                // Attribute values are HTML-encoded (e.g. "&amp;" between query parameters).
                $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);

                // Only http(s) links can be redirected; mailto:, tel: and #anchors stay untouched, and so
                // do the links that belong to the person: the way out, their preferences, the web copy.
                $own = str_starts_with($url, rtrim(url('/'), '/').'/') && preg_match('#/(preferences|view)/#', $url) === 1;

                // "Powered by newsletter" is not content of the message: its clicks are nobody's statistics.
                if (preg_match('#^https?://#i', $url) !== 1 || str_contains($url, '/track/') || str_contains($url, '/unsubscribe/') || $own || rtrim($url, '/') === NewsletterHtml::BADGE_URL) {
                    return $match[0];
                }

                $tracked = url(URL::signedRoute('tracking.click', [
                    'messageSend' => $send->id,
                    'url' => base64_encode(NewsletterUrlUtm::append($url, $campaignSlug, (string) $send->message_id)),
                ], absolute: false));

                return '<a '.$match[1].'href="'.e($tracked).'"'.$match[3].'>';
            },
            $html,
        ) ?? $html;
    }
}
