<?php

namespace Tests\Feature\Admin;

use App\Jobs\ProcessMailboxBounces;
use App\Jobs\ProcessPendingEmails;
use App\Models\MailProvider;
use App\Models\MessageSend;
use App\Models\User;
use App\Services\BounceMailboxReader;
use App\Services\Mailboxes\Mailbox;
use App\Services\Mailboxes\MailboxMessage;
use App\Services\MailProviders;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Administration → Mail providers: the providers, their order, their credits and their bounces.
 */
class MailProvidersSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        BounceMailboxReader::openWith(null);

        parent::tearDown();
    }

    private function administrator(): User
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function smtp(array $overrides = []): array
    {
        return array_replace_recursive([
            'name' => 'Our server',
            'driver' => 'smtp',
            'sends' => true,
            'settings' => ['host' => 'smtp.example.test', 'port' => '587', 'security' => 'starttls', 'username' => 'newsletter', 'password' => 'smtp-password'],
            'credits' => 1000,
            'credits_period' => 'total',
            'bounces' => 'mailbox',
            'bounce' => ['protocol' => 'imap', 'host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'bounces@example.test', 'password' => 'imap-password', 'folder' => 'INBOX', 'after' => 'move', 'move_to' => 'Bounces'],
        ], $overrides);
    }

    public function test_only_people_who_manage_the_settings_get_in_after_confirming_who_they_are(): void
    {
        $this->actingAs(User::factory()->manager()->create())->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/settings/sending')->assertForbidden();
        $provider = MailProvider::factory()->create(['driver' => 'resend']);
        $this->getJson(route('settings.sending.usage', $provider))->assertForbidden();
        $provider->delete();
        $this->post('/settings/sending/providers', $this->smtp())->assertForbidden();

        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => null]);
        $this->get('/settings/sending')->assertRedirect();

        $this->administrator();
        $this->get('/settings/sending')->assertInertia(fn (Assert $page) => $page
            ->component('settings/sending')
            ->has('providers', 0)
            ->has('drivers', 10)
            ->where('options.strategy', 'failover'));
    }

    public function test_a_provider_is_saved_with_its_credentials_encrypted_and_never_shown_again(): void
    {
        $this->administrator();

        $this->post('/settings/sending/providers', $this->smtp())->assertSessionHasNoErrors();
        $this->post('/settings/sending/providers', $this->smtp(['name' => 'Resend', 'driver' => 'resend', 'settings' => ['key' => 're_secret'], 'credits' => 300, 'bounces' => 'webhook', 'bounce' => ['secret' => 'whsec_c2VjcmV0']]))->assertSessionHasNoErrors();

        [$smtp, $resend] = MailProvider::query()->orderBy('position')->get()->all();

        $this->assertSame([1, 2], [$smtp->position, $resend->position]);
        $this->assertSame('smtp-password', $smtp->settings['password']);
        $this->assertSame('imap-password', $smtp->bounce_settings['password']);
        $this->assertSame('Bounces', $smtp->bounce_settings['move_to']);
        $this->assertTrue($smtp->bounce_settings['validate_cert']);
        $this->assertSame(587, $smtp->settings['port']);
        $this->assertStringNotContainsString('smtp-password', (string) DB::table('mail_providers')->where('id', $smtp->id)->value('settings'));
        $this->assertSame('whsec_c2VjcmV0', $resend->webhookSecret());

        $this->get('/settings/sending')->assertInertia(fn (Assert $page) => $page
            ->has('providers', 2)
            ->where('providers.0.settings.host', 'smtp.example.test')
            ->missing('providers.0.settings.password')
            ->where('providers.0.saved_secrets', ['password'])
            ->missing('providers.0.bounce.password')
            ->where('providers.0.bounce.validate_cert', 'yes')
            ->where('providers.0.mailbox_password_saved', true)
            ->where('providers.1.webhook_url', $resend->webhookUrl())
            ->where('providers.1.webhook_secret_saved', true)
            ->missing('providers.1.bounce.secret'));
    }

    public function test_an_empty_secret_keeps_the_saved_one(): void
    {
        $this->administrator();
        $this->post('/settings/sending/providers', $this->smtp());
        $provider = MailProvider::query()->sole();

        $this->put("/settings/sending/providers/{$provider->id}", $this->smtp(['name' => 'Renamed', 'settings' => ['password' => ''], 'bounce' => ['password' => '']]))->assertSessionHasNoErrors();

        $provider->refresh();
        $this->assertSame('Renamed', $provider->name);
        $this->assertSame('smtp-password', $provider->settings['password']);
        $this->assertSame('imap-password', $provider->bounce_settings['password']);
    }

    public function test_what_was_read_of_a_mailbox_is_forgotten_only_when_the_mailbox_changes(): void
    {
        $this->administrator();
        $this->post('/settings/sending/providers', $this->smtp());
        $provider = MailProvider::query()->sole();
        $provider->forceFill(['mailbox_state' => ['uidvalidity' => 7, 'last_uid' => 120]])->save();

        $this->put("/settings/sending/providers/{$provider->id}", $this->smtp(['credits' => 500, 'bounce' => ['password' => '', 'after' => 'delete']]))->assertSessionHasNoErrors();
        $this->assertEquals(['uidvalidity' => 7, 'last_uid' => 120], $provider->refresh()->mailbox_state);

        $this->put("/settings/sending/providers/{$provider->id}", $this->smtp(['bounce' => ['password' => '', 'username' => 'other@example.test']]))->assertSessionHasNoErrors();
        $this->assertNull($provider->refresh()->mailbox_state);
    }

    public function test_a_server_with_a_self_signed_certificate_can_be_used(): void
    {
        $this->administrator();

        $this->post('/settings/sending/providers', $this->smtp(['settings' => ['verify_peer' => 'no'], 'bounce' => ['validate_cert' => 'no']]))->assertSessionHasNoErrors();

        $provider = MailProvider::query()->sole();
        $this->assertFalse($provider->mailerConfig()['verify_peer']);
        $this->assertFalse($provider->bounce_settings['validate_cert']);
        $this->assertTrue(MailProvider::factory()->smtp()->make()->mailerConfig()['verify_peer']);
    }

    public function test_a_change_that_may_let_waiting_emails_leave_queues_them_again_at_once(): void
    {
        Queue::fake();
        $this->administrator();
        $provider = MailProvider::factory()->paused()->create();

        $this->post("/settings/sending/providers/{$provider->id}/resume");
        Queue::assertNotPushed(ProcessPendingEmails::class);

        ProcessPendingEmails::expectWaitingSends();
        $this->post("/settings/sending/providers/{$provider->id}/resume");
        Queue::assertPushed(ProcessPendingEmails::class, fn (ProcessPendingEmails $job): bool => $job->now);
    }

    public function test_the_fields_of_each_service_are_checked(): void
    {
        $this->administrator();

        $this->post('/settings/sending/providers', $this->smtp(['settings' => ['host' => '']]))->assertSessionHasErrors('settings.host');
        $this->post('/settings/sending/providers', $this->smtp(['driver' => 'ses', 'settings' => ['key' => 'AKIA', 'secret' => '', 'region' => 'eu-south-1']]))->assertSessionHasErrors('settings.secret');
        $this->post('/settings/sending/providers', $this->smtp(['bounces' => 'webhook']))->assertSessionHasErrors('bounces');
        $this->post('/settings/sending/providers', $this->smtp(['bounce' => ['after' => 'move', 'move_to' => '']]))->assertSessionHasErrors('bounce.move_to');
        $this->post('/settings/sending/providers', $this->smtp(['bounce' => ['protocol' => 'pop3', 'after' => 'seen']]))->assertSessionHasErrors('bounce.after');
        $this->post('/settings/sending/providers', $this->smtp(['driver' => 'carrier-pigeon']))->assertSessionHasErrors('driver');

        $this->assertSame(0, MailProvider::query()->count());
    }

    public function test_the_order_and_the_way_providers_are_used_can_be_changed(): void
    {
        $this->administrator();
        $first = MailProvider::factory()->create(['position' => 1]);
        $second = MailProvider::factory()->create(['position' => 2]);

        $this->put('/settings/sending/order', ['ids' => [$second->id, $first->id]])->assertSessionHas('success');
        $this->assertSame([$second->id, $first->id], app(MailProviders::class)->sending()->modelKeys());

        $this->put('/settings/sending', ['strategy' => 'round_robin', 'pause_after' => 5, 'pause_minutes' => 30, 'environment_fallback' => true, 'system_emails' => false])->assertSessionHas('success');

        Settings::flush();
        $this->assertSame(MailProviders::ROUND_ROBIN, MailProviders::strategy());
        $this->assertSame(5, MailProviders::pauseAfter());
        $this->assertSame(30, MailProviders::pauseMinutes());
        $this->assertTrue(Settings::bool('sending.environment_fallback'));
    }

    public function test_a_paused_provider_can_be_resumed_its_credits_counted_again_and_its_webhook_moved(): void
    {
        $this->administrator();
        $provider = MailProvider::factory()->withCredits(100, used: 100)->paused()->bouncesByWebhook()->create(['driver' => 'resend']);
        $oldUrl = $provider->webhookUrl();

        $this->post("/settings/sending/providers/{$provider->id}/resume")->assertSessionHas('success');
        $this->post("/settings/sending/providers/{$provider->id}/credits")->assertSessionHas('success');
        $this->post("/settings/sending/providers/{$provider->id}/webhook")->assertSessionHas('success');

        $provider->refresh();
        $this->assertFalse($provider->isPaused());
        $this->assertSame(100, $provider->creditsLeft());
        $this->assertNotSame($oldUrl, $provider->webhookUrl());
    }

    public function test_resend_usage_is_cached_separately_from_local_credits_and_only_email_counts_are_returned(): void
    {
        $this->administrator();
        $provider = MailProvider::factory()->withCredits(500, used: 7)->create(['driver' => 'resend', 'settings' => ['key' => 're_private']]);
        $daily = ['used' => 12, 'limit' => null, 'sent' => 10, 'received' => 2, 'resets_at' => '2026-07-29T00:00:00.000Z'];
        $monthly = ['used' => 120, 'limit' => 3000, 'sent' => 110, 'received' => 10, 'resets_at' => '2026-08-01T00:00:00.000Z'];
        Http::fake(['https://api.resend.com/usage' => Http::response([
            'emails' => ['daily' => $daily + ['private' => 'secret'], 'monthly' => $monthly],
            'contacts' => ['used' => 999],
        ])]);

        $url = route('settings.sending.usage', $provider);
        $this->getJson($url)->assertExactJson(['status' => 'ok', 'emails' => ['daily' => $daily, 'monthly' => $monthly]]);
        $this->getJson($url)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer re_private'));
        $this->assertSame(7, $provider->refresh()->credits_used);
    }

    public function test_usage_handles_restricted_keys_key_rotation_and_invalid_responses(): void
    {
        $this->administrator();
        Http::fakeSequence()->push(['message' => 'sensitive'], 403)->push(['emails' => []])->pushFailedConnection();
        $provider = MailProvider::factory()->create(['driver' => 'resend', 'settings' => ['key' => 're_one']]);
        $url = route('settings.sending.usage', $provider);
        $this->getJson($url)->assertExactJson(['status' => 'denied']);
        $provider->update(['settings' => ['key' => 're_two']]);
        $this->getJson($url)->assertExactJson(['status' => 'unavailable']);
        $this->travel(61)->seconds();
        $this->getJson($url)->assertExactJson(['status' => 'unavailable']);
        $this->getJson(route('settings.sending.usage', MailProvider::factory()->smtp()->create()))->assertNotFound();
        Http::assertSentCount(3);
    }

    public function test_a_test_email_goes_out_through_that_provider_alone(): void
    {
        $admin = $this->administrator();
        $provider = MailProvider::factory()->create(['name' => 'Log']);

        $this->post("/settings/sending/providers/{$provider->id}/test")
            ->assertSessionHas('success', "Test email sent to {$admin->email} through Log.");

        $broken = MailProvider::factory()->smtp('127.0.0.1')->create(['name' => 'Broken', 'settings' => ['host' => '127.0.0.1', 'port' => 1, 'security' => 'none']]);

        $this->post("/settings/sending/providers/{$broken->id}/test")->assertSessionHas('error');
        $this->assertSame(0, $broken->refresh()->consecutive_failures, 'a test does not count as a failure');
    }

    public function test_the_mailbox_can_be_checked_and_read_at_once(): void
    {
        Queue::fake();
        $this->administrator();
        $provider = MailProvider::factory()->bouncesByMailbox()->create();

        BounceMailboxReader::openWith(fn (array $settings): Mailbox => new class implements Mailbox
        {
            public function newMessages(array $state, int $limit): iterable
            {
                return [new MailboxMessage('1', '')];
            }

            public function source(MailboxMessage $message): ?string
            {
                return null;
            }

            public function handled(MailboxMessage $message): void {}

            public function state(): ?array
            {
                return null;
            }

            public function count(): int
            {
                return 42;
            }

            public function close(): void {}
        });

        $this->post("/settings/sending/providers/{$provider->id}/mailbox")->assertSessionHas('success', 'The mailbox answers: it holds 42 messages. Its bounces are being read now.');
        Queue::assertPushed(ProcessMailboxBounces::class, fn (ProcessMailboxBounces $job): bool => $job->providerId === $provider->id);
    }

    public function test_the_page_of_a_message_says_which_providers_carried_it_only_to_who_manages_them(): void
    {
        $provider = MailProvider::factory()->create(['name' => 'Resend']);
        $send = MessageSend::factory()->sent()->create(['mail_provider_id' => $provider->id]);
        MessageSend::factory()->sent()->create(['message_id' => $send->message_id]);

        $this->administrator();
        $this->get("/messages/{$send->message_id}")->assertInertia(fn (Assert $page) => $page->where('providers', [['name' => 'Resend', 'sent' => 1]]));

        $this->actingAs(User::factory()->manager()->create());
        $this->get("/messages/{$send->message_id}")->assertInertia(fn (Assert $page) => $page->where('providers', []));
    }

    public function test_removing_a_provider_keeps_the_emails_it_sent(): void
    {
        $this->administrator();
        $provider = MailProvider::factory()->create();
        $send = MessageSend::factory()->sent()->create(['mail_provider_id' => $provider->id]);

        $this->delete("/settings/sending/providers/{$provider->id}")->assertSessionHas('success');

        $this->assertModelMissing($provider);
        $this->assertNull($send->refresh()->mail_provider_id);
        $this->assertNotNull($send->sent_at);
    }
}
