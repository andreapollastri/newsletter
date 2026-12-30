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
use App\Models\User;
use App\Services\MailProviders;
use App\Support\MailDrivers;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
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

    public function test_every_saved_driver_builds_its_transport_from_its_own_settings(): void
    {
        $settings = [
            'key' => 're_test', 'secret' => 'secret', 'token' => 'token', 'account_id' => 'account',
            'region' => 'eu-west-1', 'host' => 'smtp.example.test', 'domain' => 'example.test',
        ];

        foreach (MailDrivers::ids() as $driver) {
            $provider = MailProvider::factory()->create(['driver' => $driver, 'settings' => $settings]);
            $this->assertInstanceOf(TransportInterface::class, app(MailProviders::class)->transport($provider), $driver);
        }
    }

    public function test_a_cancelled_transport_releases_its_credit_and_the_next_provider_gets_a_clean_message(): void
    {
        $cancelled = $this->createMock(TransportInterface::class);
        $cancelled->expects($this->once())->method('send')->willReturnCallback(function ($message) {
            $message->getHeaders()->addTextHeader('X-Resend-Email-ID', 'discarded');

            return null;
        });
        $first = $this->provider('First', [], $cancelled);
        $backup = $this->provider('Backup');
        $send = $this->sendTo('ada@example.com');

        $this->assertSame(0, $first->refresh()->credits_used);
        $this->assertSame($backup->id, $send->mail_provider_id);
        $this->assertNotSame('discarded', $send->provider_message_id);
    }

    public function test_a_provider_paused_or_disabled_after_selection_cannot_reserve_another_credit(): void
    {
        $provider = $this->provider('First');
        $providers = app(MailProviders::class);
        MailProvider::query()->whereKey($provider)->update(['paused_until' => now()->addMinute()]);
        $this->assertFalse($providers->reserve($provider));
        MailProvider::query()->whereKey($provider)->update(['paused_until' => null, 'sends' => false]);
        $this->assertFalse($providers->reserve($provider));
        $this->assertSame(0, $provider->refresh()->credits_used);
    }

    public function test_preview_does_not_claim_delivery_with_only_the_environment_log(): void
    {
        config(['newsletter.mailer' => 'log']);
        $this->actingAs(User::factory()->create())->post(route('messages.test', $this->message), ['test_email' => 'ada@example.com'])
            ->assertSessionHasErrors('test_email')->assertSessionMissing('success');
    }

    public function test_message_preview_uses_the_newsletter_chain_even_with_a_separate_environment_mailer(): void
    {
        config(['newsletter.mailer' => 'array']);
        $first = $this->provider('Resend', ['driver' => 'resend'], $this->failing('Domain not verified'));
        $backup = $this->provider('SMTP', ['credits' => 1]);

        $this->actingAs(User::factory()->create())->post(route('messages.test', $this->message), ['test_email' => 'ada@example.com'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(0, $first->refresh()->credits_used);
        $this->assertSame(1, $backup->refresh()->credits_used);
        $this->assertSame(1, $this->sentThrough($backup));
        $mail = $this->outboxes[$backup->id]->messages()->first()->getOriginalMessage();
        $this->assertSame('[TEST] News', $mail->getSubject());
        $this->assertSame('ada@example.com', $mail->getTo()[0]->getAddress());
        $this->assertDatabaseCount('message_sends', 0);
    }

    public function test_message_preview_does_not_silently_use_system_fallback_or_report_success_on_failure(): void
    {
        $environment = new ArrayTransport;
        Mail::extend('recording', fn (): ArrayTransport => $environment);
        config(['mail.mailers.recording' => ['transport' => 'recording'], MailProviders::ENVIRONMENT_DEFAULT => 'recording']);
        $this->provider('Resend', [], $this->failing());
        $this->provider('Empty', ['credits' => 0]);

        $this->actingAs(User::factory()->create())->post(route('messages.test', $this->message), ['test_email' => 'ada@example.com'])
            ->assertSessionHasErrors('test_email')->assertSessionMissing('success');
        $this->assertCount(0, $environment->messages());

        Settings::set('sending.environment_fallback', true);
        $this->post(route('messages.test', $this->message), ['test_email' => 'ada@example.com'])->assertSessionHas('success');
        $this->assertCount(1, $environment->messages());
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
        // The cache of a real installation: a store that does not increment what is not there yet.
        config(['cache.default' => 'database']);
        Settings::set('sending.strategy', MailProviders::ROUND_ROBIN);
        $first = $this->provider('First');
        $second = $this->provider('Second');

        foreach (range(1, 4) as $number) {
            $this->sendTo("person{$number}@example.com");
        }

        $this->assertSame(2, $this->sentThrough($first));
        $this->assertSame(2, $this->sentThrough($second));
    }

    public function test_sends_that_failed_while_the_providers_went_down_wait_with_the_others(): void
    {
        User::factory()->create();
        Settings::set('sending.pause_after', 1);
        $only = $this->provider('SMTP', [], $this->failing());

        $send = $this->sendTo('ada@example.com');
        $this->assertNotNull($send->failed_at, 'the provider failed: the queue will try the send again');
        $this->assertTrue($only->refresh()->isPaused());

        // The retry finds no provider: the send is no longer failed, it waits.
        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);

        $send->refresh();
        $this->assertNull($send->failed_at);
        $this->assertNull($send->sent_at);
        $this->assertStringContainsString('Connection could not be established', (string) $send->error_message);

        $notices = DB::table('notifications')->pluck('data')->map(fn (string $data): string => json_decode($data, true)['title'])->unique()->values()->all();
        $this->assertEqualsCanonicalizing(['Mail provider paused', 'Sending is waiting'], $notices);
    }

    public function test_a_provider_that_cannot_even_be_set_up_counts_as_failed(): void
    {
        $broken = MailProvider::factory()->create(['name' => 'Broken', 'driver' => 'smtp', 'position' => 1, 'settings' => ['host' => '', 'port' => 587]]);
        $backup = $this->provider('Backup');

        $send = $this->sendTo('ada@example.com');

        $this->assertSame($backup->id, $send->mail_provider_id);
        $this->assertSame(1, $broken->refresh()->consecutive_failures);
        $this->assertSame(0, $broken->credits_used);
    }

    public function test_the_job_fails_its_send_when_it_is_over_but_not_one_that_only_ran_out_of_attempts(): void
    {
        $send = MessageSend::factory()->create(['message_id' => $this->message->id]);
        $job = new SendNewsletterEmail($send->id);

        $job->failed(new MaxAttemptsExceededException('App\\Jobs\\SendNewsletterEmail has been attempted too many times.'));
        $this->assertNull($send->refresh()->failed_at, 'queued before 3.3 and released three times for the rate limits: still pending');

        $job->failed(new TimeoutExceededException('App\\Jobs\\SendNewsletterEmail has timed out.'));
        $this->assertNotNull($send->refresh()->failed_at);
        $this->assertSame([0, 3], [$job->tries, $job->maxExceptions]);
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

        // Postmark refuses a recipient it has seen bounce; any other refusal of its API is its own business.
        $this->assertInstanceOf(RecipientRejected::class, RecipientRejected::detect(new TransportException('Unable to send an email: You tried to send to recipient(s) that have been marked as inactive. Found inactive addresses: ada@example.com. (code 406).')));
        $this->assertNull(RecipientRejected::detect(new TransportException('Unable to send an email: The \'From\' address you supplied is not a Sender Signature on your account. (code 400).')));
    }

    public function test_with_no_provider_available_the_email_waits_without_failing(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $this->provider('SMTP', ['credits' => 1, 'credits_period' => MailProvider::DAY])->forceFill(['credits_used' => 1, 'credits_period_started_at' => now()->startOfDay()])->save();

        $send = $this->sendTo('ada@example.com');

        $this->assertNull($send->sent_at);
        $this->assertNull($send->failed_at);

        $this->app->call([new ProcessPendingEmails, 'handle']);
        Queue::assertNothingPushed();

        // Tomorrow the credits start again, and the waiting sends are queued — once.
        $this->travel(1)->days();
        $this->app->call([new ProcessPendingEmails, 'handle']);
        $this->app->call([new ProcessPendingEmails(now: true), 'handle']);
        Queue::assertPushed(SendNewsletterEmail::class, 1);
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
        config(['mail.mailers.recording' => ['transport' => 'recording'], MailProviders::ENVIRONMENT_DEFAULT => 'recording', 'mail.default' => MailProviders::MAILER]);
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
