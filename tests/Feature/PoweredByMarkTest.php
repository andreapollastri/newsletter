<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Template;
use App\Models\User;
use App\Services\MessageRenderer;
use App\Support\NewsletterHtml;
use App\Support\StarterTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Powered by newsletter" closes every email: it is written when the email is put together, not in
 * the templates, so no template or message can leave it out.
 */
class PoweredByMarkTest extends TestCase
{
    use RefreshDatabase;

    private function send(?string $template, string $body, array $message = []): MessageSend
    {
        $message = Message::factory()->create($message + [
            'template_id' => $template === null ? null : Template::factory()->create(['html_content' => $template])->id,
            'html_content' => $body,
        ]);

        return MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed])->id]);
    }

    public function test_what_goes_out_ends_with_the_mark_linked_to_the_site_and_not_counted_as_a_click(): void
    {
        $send = $this->send('<html><body><div>{{body}}</div><a href="{{unsubscribe_url}}">Leave</a></body></html>', '<p>Hello <a href="https://example.com/offer">the offer</a></p>');

        $email = app(MessageRenderer::class)->forSend($send);

        // Inside the body, after everything the template wrote; the tracking pixel is the only thing behind it.
        $this->assertStringContainsString('Leave</a>'.NewsletterHtml::badge(), $email->html);
        $this->assertSame(1, substr_count($email->html, 'Powered by'));
        $this->assertStringContainsString('<a href="https://newsletter.web.ap.it" target="_blank"', $email->html);
        // The link of the message is counted; the mark's is nobody's statistic.
        $this->assertStringContainsString('/track/click/', $email->html);
        $this->assertStringNotContainsString('https://example.com/offer"', $email->html);
        $this->assertSame(1, substr_count($email->html, '/track/click/'));

        // The plain-text part says it too, read from the HTML.
        $this->assertStringContainsString('newsletter.web.ap.it', $email->text);
    }

    public function test_no_template_and_no_message_can_leave_it_out(): void
    {
        $renderer = app(MessageRenderer::class);

        // A template without a body, one without the placeholder, a message with no template at all,
        // a plain-text part written by hand: the mark is there every time, once.
        foreach ([
            ['<table><tr><td>{{body}}</td></tr></table>', '<p>Hi</p>', []],
            ['<html><body><p>Fixed layout</p></body></html>', '<p>Hi</p>', []],
            [null, '<p>Only a message</p>', []],
            [null, '<p>Hi</p>', ['text_content' => 'Hi, written by hand.']],
            // A template that tries to hide what follows: the styles of the mark are inline and marked important.
            ['<html><head><style>table,a,span{display:none}</style></head><body>{{body}}</body></html>', '<p>Hi</p>', []],
        ] as [$template, $body, $attributes]) {
            $email = $renderer->forSend($this->send($template, $body, $attributes));

            $this->assertSame(1, substr_count($email->html, NewsletterHtml::badge()), (string) $template);
            $this->assertStringContainsString('newsletter.web.ap.it', $email->text);
        }

        // Written by hand, the plain-text part gets the line after what was written.
        $handwritten = $renderer->forSend($this->send(null, '<p>Hi</p>', ['text_content' => 'Hi, written by hand.']))->text;
        $this->assertStringStartsWith('Hi, written by hand.', $handwritten);
        $this->assertStringEndsWith('Powered by newsletter: https://newsletter.web.ap.it', $handwritten);

        $this->assertStringContainsString('display:inline-block !important', NewsletterHtml::badge());
        $this->assertStringContainsString('visibility:visible !important', NewsletterHtml::badge());
    }

    public function test_the_web_copy_the_test_send_and_the_previews_show_what_is_sent(): void
    {
        $this->actingAs(User::factory()->create());
        $send = $this->send('<html><body>{{body}}</body></html>', '<p>Hi</p>');
        $renderer = app(MessageRenderer::class);

        $this->assertStringContainsString(NewsletterHtml::badge().'</body>', $renderer->forBrowser($send));
        $this->assertStringContainsString(NewsletterHtml::badge().'</body>', $renderer->sample($send->message, 'Ada', 'ada@example.com')->html);
        $this->assertStringContainsString(NewsletterHtml::badge(), $this->get("/messages/{$send->message_id}/preview")->getContent());
        $this->assertStringContainsString(NewsletterHtml::badge(), $this->postJson('/templates/preview', ['html_content' => '<p>{{body}}</p>'])->getContent());
        $this->get('/templates/create')->assertInertia(fn ($page) => $page->where('badge', NewsletterHtml::badge()));
    }

    public function test_the_gallery_templates_do_not_carry_it_themselves_so_it_is_never_there_twice(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (array_keys(StarterTemplates::catalogue()) as $key) {
            $this->assertStringNotContainsString('newsletter.web.ap.it', StarterTemplates::html($key), $key);
            $this->assertSame(1, substr_count($this->get("/templates/starters/{$key}/preview")->getContent(), 'Powered by'), $key);
        }
    }
}
