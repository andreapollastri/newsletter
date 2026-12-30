<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Jobs\ProcessPendingEmails;
use App\Jobs\SendNewsletterEmail;
use App\Mail\NewsletterMail;
use App\Mail\RecordProviderMessageId;
use App\Mail\SenderVerification;
use App\Models\Activity;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\SenderIdentity;
use App\Models\Subscriber;
use App\Models\Template;
use App\Models\User;
use App\Support\MessageChecklist;
use App\Support\PlainText;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * What 3.0 adds around a message: preheader, sender, plain text, the links of the person, the
 * checklist before sending, and stopping a message that is going out.
 */
class MessageSendingExtrasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_an_email_carries_preheader_sender_plain_text_and_the_links_of_the_person(): void
    {
        Mail::fake();
        Settings::setMany(['organisation.name' => 'Acme <Ltd>', 'organisation.address' => 'Via Roma 1, Milano']);

        $sender = SenderIdentity::create(['name' => 'Ada from Acme', 'email' => 'ada@acme.test', 'reply_to' => 'replies@acme.test', 'verified_at' => now()]);
        $template = Template::factory()->create(['html_content' => '<html><body class="mail">{{body}}<p>{{organisation_name}} · {{organisation_address}} · <a href="{{preferences_url}}">Preferences</a> · <a href="{{view_in_browser_url}}">Web</a> · <a href="{{unsubscribe_url}}">Leave</a></p></body></html>']);
        $message = Message::factory()->ready()->create([
            'template_id' => $template->id,
            'subject' => 'News for {{name}}',
            'preheader' => 'Three things <this> week',
            'html_content' => '<h1>Hello {{name}}</h1><p>Read <a href="https://example.com/post?a=1&amp;b=2">the post</a>.</p>',
            'sender_identity_id' => $sender->id,
        ]);
        $subscriber = Subscriber::factory()->confirmed()->create(['name' => 'Grace', 'email' => 'grace@example.com']);
        $send = MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => $subscriber->id]);

        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);

        $mail = Mail::sent(NewsletterMail::class)->sole();
        $mail->assertFrom('ada@acme.test', 'Ada from Acme');
        $mail->assertHasReplyTo('replies@acme.test');
        $this->assertSame('News for Grace', $mail->emailSubject);
        $this->assertSame($send->id, $mail->sendId);

        $html = $mail->htmlContent;
        $this->assertMatchesRegularExpression('/<body class="mail"><div style="display:none[^>]*>Three things &lt;this&gt; week/', $html);
        $this->assertStringContainsString('Acme &lt;Ltd&gt; · Via Roma 1, Milano', $html);
        $this->assertStringContainsString('href="'.e($subscriber->preferencesUrl()).'"', $html);
        $this->assertStringContainsString('/view/'.$send->id.'?signature=', $html);
        $this->assertStringContainsString('/track/click/'.$send->id, $html, 'links to other sites are tracked');
        $this->assertSame(1, substr_count($html, '/track/click/'), 'the links of the person are left as they are');

        $text = (string) $mail->textContent;
        $this->assertStringContainsString("Hello Grace\n\nRead the post (https://example.com/post?a=1&b=2).", $text);
        $this->assertStringContainsString('Acme <Ltd> · Via Roma 1, Milano', $text);
        $this->assertStringContainsString("/unsubscribe/{$subscriber->id}?message_send={$send->id}", $text);
        $this->assertStringNotContainsString('/track/', $text);
        $this->assertStringNotContainsString('Three things', $text, 'the preheader is a hint for the inbox, not content');
    }

    public function test_a_plain_text_part_written_by_hand_is_used_and_always_says_how_to_leave(): void
    {
        Mail::fake();
        $message = Message::factory()->ready()->create(['html_content' => '<p>Hi</p>', 'text_content' => "Hi {{name|there}},\nplain words only."]);
        $send = MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => Subscriber::factory()->confirmed()->create(['name' => null])]);

        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);

        $text = (string) Mail::sent(NewsletterMail::class)->sole()->textContent;
        $this->assertStringStartsWith("Hi there,\nplain words only.", $text);
        $this->assertStringContainsString("/unsubscribe/{$send->subscriber_id}", $text);
    }

    public function test_plain_text_is_read_from_html_without_styles_and_with_addresses(): void
    {
        $text = PlainText::fromHtml('<html><head><style>p{color:red}</style><title>T</title></head><body><h1>Title</h1><p>One&nbsp;&amp; two<br>three</p><ul><li>First</li><li><a href="https://a.example">https://a.example</a></li></ul><img src="x.png" alt="A chart"><a href="mailto:hi@a.example">Write</a><script>alert(1)</script></body></html>');

        $this->assertSame("Title\n\nOne & two\nthree\n\n- First\n- https://a.example\n\nA chartWrite (hi@a.example)", $text);
    }

    public function test_someone_who_asked_not_to_be_tracked_gets_no_pixel_and_untouched_links(): void
    {
        Mail::fake();
        $message = Message::factory()->ready()->create(['html_content' => '<p><a href="https://example.com/a">A</a></p>']);
        $send = MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => Subscriber::factory()->confirmed()->create(['do_not_track' => true])]);

        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);

        $html = Mail::sent(NewsletterMail::class)->sole()->htmlContent;
        $this->assertStringContainsString('href="https://example.com/a"', $html);
        $this->assertStringNotContainsString('/track/', $html);
    }

    public function test_a_send_never_goes_out_twice_and_not_at_all_while_the_message_is_paused(): void
    {
        Mail::fake();
        $message = Message::factory()->create(['status' => MessageStatus::Paused]);
        $send = MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => Subscriber::factory()->confirmed()->create()]);

        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);
        Mail::assertNothingSent();
        $this->assertNull($send->refresh()->sent_at);

        $message->update(['status' => MessageStatus::Sending]);
        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);
        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);

        Mail::assertSentCount(1);
        $this->assertSame(MessageStatus::Sent, $message->refresh()->status);
    }

    public function test_the_id_given_by_the_provider_is_kept_with_the_send(): void
    {
        $send = MessageSend::factory()->create();
        $email = (new Email)->from('a@example.com')->to('b@example.com')->subject('S')->html('<p>x</p>');
        $email->getHeaders()->addTextHeader(NewsletterMail::SEND_HEADER, $send->id);

        $sent = new SentMessage(new SymfonySentMessage($email, new Envelope(new Address('a@example.com'), [new Address('b@example.com')])));
        (new RecordProviderMessageId)->handle(new MessageSent($sent));
        $fromTransport = $send->refresh()->provider_message_id;
        $this->assertNotEmpty($fromTransport);
        $this->assertStringNotContainsString('<', $fromTransport);

        // Resend and Amazon SES write their own id in a header: that one wins.
        $email->getHeaders()->addTextHeader('X-Resend-Email-ID', 'resend-id-1');
        (new RecordProviderMessageId)->handle(new MessageSent($sent));
        $this->assertSame('resend-id-1', $send->refresh()->provider_message_id);
    }

    public function test_a_message_going_out_can_be_paused_resumed_and_stopped(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $message = Message::factory()->create(['status' => MessageStatus::Sending]);
        $sent = MessageSend::factory()->sent()->create(['message_id' => $message->id]);
        $pending = MessageSend::factory()->count(2)->create(['message_id' => $message->id]);

        $this->post("/messages/{$message->id}/pause")->assertSessionHas('success');
        $this->assertSame(MessageStatus::Paused, $message->refresh()->status);
        $this->assertNotNull($message->paused_at);

        // The scheduler leaves a paused message alone.
        $this->app->call([new ProcessPendingEmails, 'handle']);
        Queue::assertNothingPushed();
        $this->post("/messages/{$message->id}/pause")->assertSessionHas('error');

        $this->post("/messages/{$message->id}/resume")->assertSessionHas('success');
        $this->assertSame([MessageStatus::Sending, null], [$message->refresh()->status, $message->paused_at]);
        Queue::assertPushed(SendNewsletterEmail::class, 2);
        Queue::assertPushed(SendNewsletterEmail::class, fn (SendNewsletterEmail $job): bool => $job->messageSendId === $pending[0]->id);

        $this->post("/messages/{$message->id}/cancel")->assertSessionHas('success');
        $message->refresh();
        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertNotNull($message->cancelled_at);
        $this->assertSame([$sent->id], $message->sends()->pluck('id')->all(), 'who had not received it yet never will');

        $this->assertSame(['messages.paused', 'messages.resumed', 'messages.cancelled'], Activity::query()->whereIn('event', ['messages.paused', 'messages.resumed', 'messages.cancelled'])->orderBy('id')->pluck('event')->all());
    }

    public function test_a_message_stopped_before_anyone_received_it_is_a_draft_again(): void
    {
        $message = Message::factory()->create(['status' => MessageStatus::Sending]);
        MessageSend::factory()->create(['message_id' => $message->id]);
        MessageSend::factory()->failed()->create(['message_id' => $message->id]);

        $this->post("/messages/{$message->id}/cancel")->assertSessionHas('success');

        $this->assertSame(MessageStatus::Draft, $message->refresh()->status);
        $this->assertSame(0, $message->sends()->count());
    }

    public function test_pausing_and_stopping_need_the_right_to_send(): void
    {
        $message = Message::factory()->create(['status' => MessageStatus::Sending]);
        $this->actingAs(User::factory()->editor()->create());

        foreach (['pause', 'resume', 'cancel'] as $action) {
            $this->post("/messages/{$message->id}/{$action}")->assertForbidden();
        }

        $this->assertSame(MessageStatus::Sending, $message->refresh()->status);
    }

    public function test_the_checklist_tells_problems_from_advice(): void
    {
        $template = Template::factory()->create(['html_content' => '<html><body>{{body}}</body></html>']);
        $message = Message::factory()->create([
            'template_id' => $template->id,
            'subject' => 'Hello',
            'html_content' => '<p><a href="#">Nowhere</a> <a href="/relative">Relative</a> <a href="http://example.com">Plain</a> <img src="a.png"> {{first_name}} {{field.city}}</p>',
        ]);

        $items = collect(MessageChecklist::for($message))->keyBy('key');

        $this->assertSame(
            ['subject' => 'ok', 'preheader' => 'warning', 'sender' => 'ok', 'audience' => 'problem', 'unsubscribe' => 'warning', 'address' => 'warning', 'links' => 'warning', 'images' => 'warning', 'merge_tags' => 'warning', 'size' => 'ok'],
            $items->map(fn (array $item): string => $item['level'])->all(),
        );
        $this->assertSame('{{first_name}}, {{field.city}}', $items['merge_tags']['detail']);
        $this->assertStringContainsString(
            trans_choice('{1} :count link still leads to example.com.|[2,*] :count links still lead to example.com.', 1, ['count' => 1]),
            $items['links']['detail'],
            'the sample address of a ready-made section',
        );
        $this->assertTrue(MessageChecklist::blocks($items->all()));

        Subscriber::factory()->confirmed()->create();
        Settings::set('organisation.address', 'Via Roma 1, Milano');
        $template->update(['html_content' => '<html><body>{{body}}<p>{{organisation_address}} <a href="{{unsubscribe_url}}">Leave</a></p></body></html>']);
        $message->update(['preheader' => 'Soon', 'html_content' => '<p><a href="https://acme.test/news">Fine</a> <img src="a.png" alt="A"> '.str_repeat('x', MessageChecklist::GMAIL_CLIP_BYTES).'</p>']);

        $items = collect(MessageChecklist::for($message->fresh()))->keyBy('key');

        $this->assertSame(['size'], $items->filter(fn (array $item): bool => $item['level'] !== 'ok')->keys()->all());
        $this->assertFalse(MessageChecklist::blocks($items->all()));
    }

    public function test_the_composer_saves_the_new_parts_and_shows_the_checklist(): void
    {
        $sender = SenderIdentity::create(['name' => 'Ada', 'email' => 'ada@acme.test', 'verified_at' => now()]);
        $unconfirmed = SenderIdentity::create(['name' => 'Bob', 'email' => 'bob@acme.test']);
        $message = Message::factory()->withTemplate()->create();
        $payload = ['campaign_id' => $message->campaign_id, 'template_id' => $message->template_id, 'subject' => 'S', 'html_content' => '<p>x</p>', 'status' => 'draft'];

        $this->put("/messages/{$message->id}", $payload + ['sender_identity_id' => $unconfirmed->id])->assertSessionHasErrors('sender_identity_id');

        $this->put("/messages/{$message->id}", $payload + ['preheader' => ' Soon ', 'sender_identity_id' => $sender->id, 'text_content' => 'Plain'])->assertSessionHasNoErrors();
        $this->assertSame(['Soon', $sender->id, 'Plain'], [$message->refresh()->preheader, $message->sender_identity_id, $message->text_content]);

        $this->get("/messages/{$message->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->where('message.preheader', 'Soon')
            ->where('message.sender_identity_id', $sender->id)
            ->has('senders', 1)
            ->has('checklist', 10)
            ->where('checklist.2.detail', 'Ada <ada@acme.test>'));

        $this->postJson('/messages/plain-text', ['template_id' => $message->template_id, 'html_content' => '<p>Hello <b>there</b></p>'])->assertOk()->assertJsonPath('text', fn (string $text): bool => str_contains($text, 'Hello there'));
    }

    public function test_a_message_whose_sender_is_no_longer_confirmed_is_not_sent(): void
    {
        Queue::fake();
        Subscriber::factory()->confirmed()->create();
        $sender = SenderIdentity::create(['name' => 'Ada', 'email' => 'ada@acme.test']);
        $message = Message::factory()->ready()->create(['sender_identity_id' => $sender->id]);

        $this->post("/messages/{$message->id}/send")->assertSessionHas('error');

        $this->assertSame(MessageStatus::Ready, $message->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_a_sender_address_can_be_used_once_its_mailbox_has_confirmed_it(): void
    {
        Mail::fake();

        $this->post('/senders', ['name' => 'Ada from Acme', 'email' => 'Ada@Acme.test', 'reply_to' => ''])->assertSessionHasNoErrors();

        $sender = SenderIdentity::query()->sole();
        $this->assertSame(['ada@acme.test', false], [$sender->email, $sender->isVerified()]);

        $link = null;
        Mail::assertSent(SenderVerification::class, function (SenderVerification $mail) use (&$link): bool {
            $link = $mail->content()->with['url'];

            return $mail->hasTo('ada@acme.test');
        });

        auth()->logout();
        $this->get(preg_replace('/signature=[a-f0-9]+/', 'signature=forged', $link))->assertOk()->assertViewHas('verified', false);
        $this->assertFalse($sender->refresh()->isVerified());

        $this->get($link)->assertOk()->assertViewHas('verified', true);
        $this->assertTrue($sender->refresh()->isVerified());
        $this->assertNull($sender->verification_token);
    }

    public function test_changing_the_address_of_a_sender_asks_to_confirm_it_again_and_senders_are_for_administrators(): void
    {
        Mail::fake();
        $sender = SenderIdentity::create(['name' => 'Ada', 'email' => 'ada@acme.test', 'verified_at' => now()]);

        $this->put("/senders/{$sender->id}", ['name' => 'Ada L.', 'email' => 'ada@acme.test'])->assertSessionHasNoErrors();
        $this->assertTrue($sender->refresh()->isVerified());
        Mail::assertNothingSent();

        $this->put("/senders/{$sender->id}", ['name' => 'Ada L.', 'email' => 'new@acme.test'])->assertSessionHasNoErrors();
        $this->assertFalse($sender->refresh()->isVerified());
        Mail::assertSent(SenderVerification::class, fn (SenderVerification $mail): bool => $mail->hasTo('new@acme.test'));

        $this->post('/senders', ['name' => "Eve\r\nBcc: x@example.com", 'email' => 'eve@acme.test'])->assertSessionHasErrors('name');

        $this->actingAs(User::factory()->manager()->create());
        $this->get('/senders')->assertForbidden();
        $this->post('/senders', ['name' => 'Eve', 'email' => 'eve@acme.test'])->assertForbidden();
        $this->delete("/senders/{$sender->id}")->assertForbidden();
    }
}
