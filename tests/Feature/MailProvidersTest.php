<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Jobs\ProcessPendingEmails;
use App\Jobs\SendNewsletterEmail;
use App\Mail\RecipientRejected;
use App\Mail\SignInCode;
use App\Models\MailProvider;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Services\MailProviders;
use App\Services\MessageCompletionService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;
use Throwable;

/**
 * Newsletters leave through the providers of Administration → Mail providers: in their order, as long
 * as they have credits, and through the next one when one fails.
 */
class MailProvidersTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, ArrayTransport> */
    private array $outboxes = [];

    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();

        $this->message = Message::factory()->ready()->create(['subject' => 'News', 'html_content' => '<p>Hello</p>']);
    }

    /**
     * A provider whose emails stay in memory, where the test can count them.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function provider(string $name, array $attributes = [], ?TransportInterface $transport = null): MailProvider
    {
        $provider = MailProvider::factory()->create(['name' => $name, 'position' => count($this->outboxes) + 1] + $attributes);
        $this->outboxes[$provider->id] = new ArrayTransport;

        app(MailProviders::class)->replaceTransport($provider, $transport ?? $this->outboxes[$provider->id]);

        return $provider;
    }

    private function failing(string $error = 'Connection could not be established with host "smtp.example.test".'): TransportInterface
    {
        return new class($error) implements TransportInterface
        {
            public int $calls = 0;

            public function __construct(private readonly string $error) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->calls++;

                throw new TransportException($this->error);
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        };
    }

    private function sendTo(string $email): MessageSend
    {
        $send = MessageSend::factory()->create([
            'message_id' => $this->message->id,
            'subscriber_id' => Subscriber::factory()->confirmed()->create(['email' => $email]),
        ]);

        try {
            $this->app->call([new SendNewsletterEmail($send->id), 'handle']);
        } catch (Throwable) {
            // A send that failed everywhere is retried by the queue; the test looks at what is left.
        }

        return $send->refresh();
    }

    private function sentThrough(MailProvider $provider): int
    {
        return $this->outboxes[$provider->id]->messages()->count();
    }

    public function test_the_first_provider_takes_every_email_until_its_credits_run_out_then_the_next_one_takes_over(): void
    {
        $smtp = $this->provider('SMTP', ['credits' => 2]);
        $resend = $this->provider('Resend', ['credits' => 300]);

        $sends = array_map(fn (int $number): MessageSend => $this->sendTo("person{$number}@example.com"), [1, 2, 3, 4]);

        $this->assertSame(2, $this->sentThrough($smtp));
        $this->assertSame(2, $this->sentThrough($resend));
        $this->assertSame([$smtp->id, $smtp->id, $resend->id, $resend->id], array_map(fn (MessageSend $send): ?int => $send->mail_provider_id, $sends));
        $this->assertSame(2, $smtp->refresh()->credits_used);
        $this->assertSame(0, $smtp->creditsLeft());
        $this->assertSame(298, $resend->refresh()->creditsLeft());
    }

    public function test_a_failing_provider_hands_the_same_email_to_the_next_one_and_is_paused_after_failures_in_a_row(): void
    {
        Settings::set('sending.pause_after', 2);
        $failing = $this->failing();
        $ses = $this->provider('SES', [], $failing);
        $smtp = $this->provider('SMTP');

        $first = $this->sendTo('ada@example.com');

        $this->assertNotNull($first->sent_at, 'the email went out through the next provider');
        $this->assertNull($first->failed_at);
        $this->assertSame($smtp->id, $first->mail_provider_id);
        $this->assertSame(0, $ses->refresh()->credits_used, 'a failed attempt uses no credit');
        $this->assertSame(1, $ses->consecutive_failures);
        $this->assertStringContainsString('Connection could not be established', (string) $ses->last_error);
        $this->assertFalse($ses->isPaused());

        $this->sendTo('grace@example.com');
        $this->assertTrue($ses->refresh()->isPaused(), 'paused after two failures in a row');

        $this->sendTo('linus@example.com');
        $this->assertSame(2, $failing->calls, 'a paused provider is not tried');
        $this->assertSame(3, $this->sentThrough($smtp));

        $this->travel(16)->minutes();
        $this->sendTo('margaret@example.com');
        $this->assertSame(3, $failing->calls, 'tried again once the pause is over');
    }

    public function test_taking_turns_spreads_the_emails(): void
    {
        Settings::set('sending.strategy', MailProviders::ROUND_ROBIN);
        $first = $this->provider('First');
        $second = $this->provider('Second');

        foreach (range(1, 4) as $number) {
            $this->sendTo("person{$number}@example.com");
        }

        $this->assertSame(2, $this->sentThrough($first));
        $this->assertSame(2, $this->sentThrough($second));
    }

    public function test_an_address_refused_by_the_server_is_a_bounce_and_no_other_provider_is_tried(): void
    {
        $refusing = new class implements TransportInterface
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <nobody@example.com>: Recipient address rejected: User unknown".', 550);
            }

            public function __toString(): string
            {
                return 'refusing://';
            }
        };
        $smtp = $this->provider('SMTP', [], $refusing);
        $backup = $this->provider('Backup');

        $send = $this->sendTo('nobody@example.com');

        $this->assertNull($send->sent_at);
        $this->assertNotNull($send->failed_at);
        $this->assertSame(0, $this->sentThrough($backup));
        $this->assertSame(0, $smtp->refresh()->consecutive_failures, 'the provider did its job');
        $this->assertSame(SubscriberStatus::Bounced, $send->subscriber->refresh()->status);
        $this->assertDatabaseHas('bounces', ['message_send_id' => $send->id, 'type' => 'hard']);
    }

    public function test_only_answers_about_the_address_count_as_a_refused_address(): void
    {
        $rcpt = fn (string $reply): UnexpectedResponseException => new UnexpectedResponseException('Expected response code "250/251/252" but got code "'.substr($reply, 0, 3).'", with message "'.$reply.'".');

        $this->assertInstanceOf(RecipientRejected::class, RecipientRejected::detect($rcpt('550 5.1.1 User unknown')));
        $this->assertInstanceOf(RecipientRejected::class, RecipientRejected::detect($rcpt('550 No such user here')));
        $this->assertNull(RecipientRejected::detect($rcpt('554 5.7.1 <ada@example.com>: Relay access denied')));
        $this->assertNull(RecipientRejected::detect($rcpt('550 Recipient address rejected: Access denied')));
        $this->assertNull(RecipientRejected::detect($rcpt('452 4.2.2 Mailbox full')));
        $this->assertNull(RecipientRejected::detect(new TransportException('Expected response code "235" but got code "535", with message "535 5.7.8 Authentication failed".')));
    }

    public function test_with_no_provider_available_the_email_waits_without_failing(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $this->provider('SMTP', ['credits' => 1, 'credits_period' => MailProvider::DAY])->forceFill(['credits_used' => 1, 'credits_period_started_at' => now()->startOfDay()])->save();

        $send = $this->sendTo('ada@example.com');

        $this->assertNull($send->sent_at);
        $this->assertNull($send->failed_at);

        (new ProcessPendingEmails)->handle(app(MessageCompletionService::class), app(MailProviders::class));
        Queue::assertNothingPushed();

        // Tomorrow the credits start again, and the waiting sends are queued.
        $this->travel(1)->days();
        (new ProcessPendingEmails)->handle(app(MessageCompletionService::class), app(MailProviders::class));
        Queue::assertPushed(SendNewsletterEmail::class, fn (SendNewsletterEmail $job): bool => $job->messageSendId === $send->id);
    }

    public function test_the_mailer_of_the_environment_is_the_last_resort_only_when_allowed(): void
    {
        $environment = new ArrayTransport;
        Mail::extend('recording', fn (): ArrayTransport => $environment);
        config(['mail.mailers.recording' => ['transport' => 'recording'], 'newsletter.mailer' => 'recording']);
        $this->provider('SES', [], $this->failing());

        $refused = $this->sendTo('ada@example.com');
        $this->assertNull($refused->sent_at);
        $this->assertNotNull($refused->failed_at);
        $this->assertStringContainsString('SES: Connection could not be established', (string) $refused->error_message);

        Settings::set('sending.environment_fallback', true);
        $rescued = $this->sendTo('grace@example.com');

        $this->assertNotNull($rescued->sent_at);
        $this->assertNull($rescued->mail_provider_id);
        $this->assertSame(1, $environment->messages()->count());
    }

    public function test_the_emails_of_the_application_always_have_the_environment_behind_the_providers(): void
    {
        $environment = new ArrayTransport;
        Mail::extend('recording', fn (): ArrayTransport => $environment);
        config(['mail.mailers.recording' => ['transport' => 'recording'], 'newsletter.environment_mailer' => 'recording', 'mail.default' => MailProviders::MAILER]);
        $this->provider('SES', [], $this->failing());

        Mail::to('ada@example.com')->send(new SignInCode('123456', 10));

        $this->assertSame(1, $environment->messages()->count());
    }

    public function test_without_providers_newsletters_leave_as_before(): void
    {
        Mail::fake();

        $send = $this->sendTo('ada@example.com');

        $this->assertNotNull($send->sent_at);
        $this->assertNull($send->mail_provider_id);
        $this->assertNull(app(MailProviders::class)->newsletterMailer());
    }

    public function test_a_provider_that_only_reads_bounces_sends_nothing(): void
    {
        $reading = $this->provider('Bounces', ['sends' => false]);
        $sending = $this->provider('SMTP');

        $this->sendTo('ada@example.com');

        $this->assertSame(0, $this->sentThrough($reading));
        $this->assertSame(1, $this->sentThrough($sending));
    }
}
