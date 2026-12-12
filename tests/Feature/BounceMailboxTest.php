<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Jobs\ProcessMailboxBounces;
use App\Models\Bounce;
use App\Models\MailProvider;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Services\BounceMailboxReader;
use App\Services\ImapBounceDetector;
use App\Services\Mailboxes\ImapMailbox;
use App\Services\Mailboxes\Mailbox;
use App\Services\Mailboxes\MailboxException;
use App\Services\Mailboxes\MailboxMessage;
use App\Services\Mailboxes\Pop3Mailbox;
use App\Support\Settings;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Bounce mailboxes (IMAP or POP3): only bounces and complaints about our emails are recorded and
 * handled; everything else in the mailbox is left exactly as it was.
 */
class BounceMailboxTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> ids of the messages the reader handled */
    private array $handled = [];

    protected function tearDown(): void
    {
        BounceMailboxReader::openWith(null);

        parent::tearDown();
    }

    /**
     * The reader opens a mailbox holding these messages instead of connecting to a server.
     *
     * @param  array<string, string>  $messages  sources by id
     */
    private function mailboxWith(array $messages, array $state = ['next' => true]): void
    {
        $test = $this;

        BounceMailboxReader::openWith(fn (array $settings): Mailbox => new class($messages, $state, $test) implements Mailbox
        {
            /** @param array<string, string> $messages */
            public function __construct(private array $messages, private array $state, private BounceMailboxTest $test) {}

            public function newMessages(array $state, int $limit): iterable
            {
                foreach ($this->messages as $id => $source) {
                    yield new MailboxMessage((string) $id, $source);
                }
            }

            public function handled(MailboxMessage $message): void
            {
                $this->test->recordHandled($message->id);
            }

            public function state(): array
            {
                return $this->state;
            }

            public function count(): int
            {
                return count($this->messages);
            }

            public function close(): void {}
        });
    }

    public function recordHandled(string $id): void
    {
        $this->handled[] = $id;
    }

    /**
     * A delivery status notification as Postfix writes it, with the headers of the returned email.
     */
    private function dsn(string $recipient, string $status = '5.1.1', string $action = 'failed', string $returnedHeaders = ''): string
    {
        return "From: MAILER-DAEMON@mx.example.net (Mail Delivery System)\r\n"
            ."To: bounces@example.org\r\n"
            ."Subject: Undelivered Mail Returned to Sender\r\n"
            ."MIME-Version: 1.0\r\n"
            ."Content-Type: multipart/report; report-type=delivery-status; boundary=\"B1\"\r\n\r\n"
            ."--B1\r\nContent-Type: text/plain\r\n\r\nI'm sorry to have to inform you that your message could not be delivered.\r\n\r\n"
            ."--B1\r\nContent-Type: message/delivery-status\r\n\r\nReporting-MTA: dns; mx.example.net\r\n\r\nFinal-Recipient: rfc822; {$recipient}\r\nAction: {$action}\r\nStatus: {$status}\r\nDiagnostic-Code: smtp; 550 {$status} User unknown\r\n\r\n"
            ."--B1\r\nContent-Type: text/rfc822-headers\r\n\r\nFrom: News <news@example.org>\r\nTo: {$recipient}\r\nSubject: Our news\r\n{$returnedHeaders}\r\n"
            ."--B1--\r\n";
    }

    private function send(string $email, array $attributes = []): MessageSend
    {
        return MessageSend::factory()->sent()->create(['subscriber_id' => Subscriber::factory()->confirmed()->create(['email' => $email])] + $attributes);
    }

    private function readProvider(): MailProvider
    {
        $provider = MailProvider::factory()->bouncesByMailbox()->create();
        $this->app->call([new ProcessMailboxBounces($provider->id), 'handle']);

        return $provider->refresh();
    }

    public function test_a_bounce_is_matched_to_its_send_by_the_header_of_the_returned_email(): void
    {
        $send = $this->send('ada@example.com', ['opens_count' => 1]);
        $earlier = $this->send('grace@example.com');
        MessageSend::factory()->sent()->create(['subscriber_id' => $send->subscriber_id, 'sent_at' => now()->addMinute()]);

        $this->mailboxWith(['7' => $this->dsn('ada@example.com', returnedHeaders: "X-Newsletter-Send: {$send->id}\r\n")]);
        $provider = $this->readProvider();

        $this->assertSame(['7'], $this->handled);
        $this->assertDatabaseHas('bounces', ['message_send_id' => $send->id, 'type' => 'hard']);
        $this->assertSame(0, $send->refresh()->opens_count, 'the open was a machine reading the returned email');
        $this->assertSame(SubscriberStatus::Bounced, $send->subscriber->status);
        $this->assertSame(SubscriberStatus::Confirmed, $earlier->subscriber->refresh()->status);
        $this->assertSame(['next' => true], $provider->mailbox_state);
        $this->assertNotNull($provider->bounces_checked_at);
        $this->assertNull($provider->bounces_error);
    }

    public function test_only_the_failed_recipient_of_a_report_bounces(): void
    {
        $recipient = $this->send('recipient@example.com', ['opens_count' => 1]);
        $owner = Subscriber::factory()->confirmed()->create(['email' => 'owner@example.com']);
        $source = str_replace('From: News <news@example.org>', 'From: Owner <owner@example.com>', $this->dsn('recipient@example.com'))
            .'<img src="https://news.example.com/track/open/'.$recipient->id.'">';

        $this->mailboxWith(['1' => $source]);
        $this->readProvider();

        $this->assertSame(SubscriberStatus::Bounced, $recipient->subscriber->refresh()->status);
        $this->assertSame(SubscriberStatus::Confirmed, $owner->refresh()->status);
        $this->assertDatabaseHas('bounces', ['message_send_id' => $recipient->id, 'type' => 'hard']);
    }

    public function test_a_temporary_failure_is_recorded_and_keeps_the_person(): void
    {
        $send = $this->send('full@example.com');

        $this->mailboxWith(['1' => $this->dsn('full@example.com', '4.2.2')]);
        $this->readProvider();

        $this->assertDatabaseHas('bounces', ['message_send_id' => $send->id, 'type' => 'soft']);
        $this->assertSame(SubscriberStatus::Confirmed, $send->subscriber->refresh()->status);
    }

    public function test_delays_replies_and_bounces_of_other_emails_are_left_alone(): void
    {
        $send = $this->send('slow@example.com');

        $this->mailboxWith([
            'delay' => $this->dsn('slow@example.com', '4.4.1', 'delayed'),
            'reply' => "From: Slow <slow@example.com>\r\nTo: bounces@example.org\r\nSubject: Re: Our news\r\n\r\nThanks! Write to slow@example.com any time.\r\n",
            'someone-else' => $this->dsn('stranger@example.net'),
        ]);
        $this->readProvider();

        $this->assertSame([], $this->handled);
        $this->assertDatabaseCount('bounces', 0);
        $this->assertSame(SubscriberStatus::Confirmed, $send->subscriber->refresh()->status);
    }

    public function test_a_complaint_from_a_feedback_loop_unsubscribes_and_suppresses(): void
    {
        $send = $this->send('ada@example.com');
        $source = "From: feedback@fbl.example.net\r\nSubject: Abuse report\r\nMIME-Version: 1.0\r\n"
            ."Content-Type: multipart/report; report-type=feedback-report; boundary=\"F\"\r\n\r\n"
            ."--F\r\nContent-Type: text/plain\r\n\r\nThis is an email abuse report.\r\n"
            ."--F\r\nContent-Type: message/feedback-report\r\n\r\nFeedback-Type: abuse\r\nUser-Agent: FBL/1.0\r\nVersion: 1\r\n\r\n"
            ."--F\r\nContent-Type: text/rfc822-headers\r\n\r\nFrom: News <news@example.org>\r\nTo: redacted@example.com\r\nX-Newsletter-Send: {$send->id}\r\n\r\n"
            ."--F--\r\n";

        $this->mailboxWith(['1' => $source]);
        $this->readProvider();

        $this->assertSame(['1'], $this->handled);
        $this->assertNotNull($send->refresh()->complained_at);
        $this->assertSame(SubscriberStatus::Unsubscribed, $send->subscriber->refresh()->status);
    }

    public function test_the_bounce_of_a_confirmation_email_marks_the_address(): void
    {
        $pending = Subscriber::factory()->pending()->create(['email' => 'typo@exmaple.com']);

        $this->mailboxWith(['1' => $this->dsn('typo@exmaple.com', '5.1.2')]);
        $this->readProvider();

        $this->assertSame(SubscriberStatus::Bounced, $pending->refresh()->status);
        $this->assertDatabaseHas('bounces', ['email' => 'typo@exmaple.com', 'message_send_id' => null, 'type' => 'hard']);
    }

    public function test_a_mailbox_that_cannot_be_read_says_why_on_its_provider(): void
    {
        BounceMailboxReader::openWith(fn (array $settings): Mailbox => throw new MailboxException('POP3 PASS ***: -ERR authentication failed'));

        $provider = $this->readProvider();

        $this->assertSame('POP3 PASS ***: -ERR authentication failed', $provider->bounces_error);
    }

    public function test_the_mailbox_of_the_environment_is_read_when_it_is_switched_on(): void
    {
        $send = $this->send('ada@example.com');
        $this->mailboxWith(['1' => $this->dsn('ada@example.com')], ['uidvalidity' => 1, 'last_uid' => 1]);

        $this->app->call([new ProcessMailboxBounces, 'handle']);
        $this->assertSame(SubscriberStatus::Confirmed, $send->subscriber->refresh()->status, 'switched off');

        config(['newsletter.imap' => ['enabled' => true, 'host' => 'imap.example.org', 'username' => 'bounces', 'password' => 'secret']]);
        $this->app->call([new ProcessMailboxBounces, 'handle']);

        $this->assertSame(SubscriberStatus::Bounced, $send->subscriber->refresh()->status);
        $this->assertSame(['uidvalidity' => 1, 'last_uid' => 1], Settings::get(BounceMailboxReader::ENVIRONMENT_STATE));
    }

    public function test_the_command_reads_every_mailbox(): void
    {
        Queue::fake();
        $mailbox = MailProvider::factory()->bouncesByMailbox()->create(['name' => 'SMTP']);
        MailProvider::factory()->bouncesByWebhook()->create(['driver' => 'resend']);

        $this->artisan('newsletter:process-bounces')->expectsOutputToContain('Reading the bounce mailbox of SMTP.')->assertSuccessful();

        Queue::assertPushed(ProcessMailboxBounces::class, 1);
        Queue::assertPushed(ProcessMailboxBounces::class, fn (ProcessMailboxBounces $job): bool => $job->providerId === $mailbox->id);
    }

    public function test_the_command_says_when_there_is_nothing_to_read(): void
    {
        config(['newsletter.imap.enabled' => false]);

        $this->artisan('newsletter:process-bounces')->expectsOutputToContain('No bounce mailbox to read')->assertSuccessful();
    }

    public function test_imap_reads_only_what_arrived_after_the_last_read_and_marks_bounces_as_read(): void
    {
        $old = new FakeMessage(3, [], $this->dsn('ada@example.com'));
        $bounce = new FakeMessage(4, [], $this->dsn('ada@example.com'));
        $reply = new FakeMessage(5, [], "From: ada@example.com\r\nSubject: Hello\r\n\r\nHi\r\n");
        $fake = new FakeMailbox(folders: [new FakeFolder('inbox', messages: [$old, $bounce, $reply])]);

        $mailbox = new ImapMailbox(['after' => 'seen'], $fake);
        $read = iterator_to_array($mailbox->newMessages(['uidvalidity' => 0, 'last_uid' => 3], 10), false);

        $this->assertSame(['4', '5'], array_map(fn (MailboxMessage $message): string => $message->id, $read));
        $mailbox->handled($read[0]);

        $this->assertTrue($bounce->isSeen());
        $this->assertFalse($reply->isSeen());
        $this->assertSame(['uidvalidity' => 0, 'last_uid' => 5], $mailbox->state());
    }

    public function test_pop3_reads_new_messages_and_deletes_the_bounces_when_the_session_ends(): void
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $bounce = $this->dsn('ada@example.com');
        $dotted = preg_replace('/^\./m', '..', ".hidden line\r\n");

        fwrite($server, implode("\r\n", [
            '+OK POP3 ready',
            '+OK user',
            '+OK logged in',
            '+OK unique ids', '1 uid-old', '2 uid-bounce', '3 uid-reply', '.',
            '+OK sizes', '1 100', '2 '.strlen($bounce), '3 80', '.',
            '+OK message follows', rtrim($bounce, "\r\n"), '.',
            '+OK message follows', 'From: ada@example.com', 'Subject: Hello', '', rtrim((string) $dotted, "\r\n"), '.',
            '+OK marked for deletion',
            '+OK bye',
        ])."\r\n");

        $mailbox = new Pop3Mailbox(['username' => 'bounces', 'password' => 'p4ss', 'after' => 'delete'], $client);
        $read = iterator_to_array($mailbox->newMessages(['seen' => ['uid-old', 'uid-gone']], 10), false);

        $this->assertSame(['uid-bounce', 'uid-reply'], array_map(fn (MailboxMessage $message): string => $message->id, $read));
        $this->assertStringContainsString('Final-Recipient: rfc822; ada@example.com', $read[0]->source);
        $this->assertStringContainsString("\r\n.hidden line", $read[1]->source, 'dot-stuffing is undone');

        $mailbox->handled($read[0]);
        $this->assertSame(['seen' => ['uid-old', 'uid-bounce', 'uid-reply']], $mailbox->state());
        $mailbox->close();

        $commands = explode("\r\n", trim((string) stream_get_contents($server)));
        $this->assertSame(['USER bounces', 'PASS p4ss', 'UIDL', 'LIST', 'RETR 2', 'RETR 3', 'DELE 2', 'QUIT'], $commands);
    }

    public function test_the_detector_links_a_bounce_to_the_latest_send_or_to_the_tracking_link_of_the_returned_email(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create(['email' => 'bounce@example.com']);
        $original = MessageSend::factory()->sent()->create(['subscriber_id' => $subscriber->id, 'sent_at' => now()->subDay()]);
        $latest = MessageSend::factory()->sent()->create(['subscriber_id' => $subscriber->id, 'sent_at' => now()]);
        $foreign = MessageSend::factory()->sent()->create();
        $detector = app(ImapBounceDetector::class);

        $this->assertTrue($detector->isBounceLikely('Mail Delivery Failed', 'User unknown'));
        $this->assertSame('hard', $detector->detectBounceType('mailbox not found for bounce@example.com'));
        $this->assertSame([$subscriber->email], $detector->extractEmailAddresses('Failed: bounce@example.com mailer-daemon@example.com'));
        $this->assertSame($latest->id, $detector->resolveMessageSendId($subscriber));
        $this->assertSame($original->id, $detector->resolveMessageSendId($subscriber, 'Undelivered https://example.test/track/click/'.$original->id.'?url=abc'));
        $this->assertSame($latest->id, $detector->resolveMessageSendId($subscriber, '/track/open/'.$foreign->id), 'a link of somebody else is ignored');
        $this->assertSame(0, Bounce::query()->count());
    }
}
