<?php

namespace Tests\Feature\Upgrade;

use App\Enums\MessageStatus;
use App\Jobs\SendNewsletterEmail;
use App\Mail\SignInCode;
use App\Models\Campaign;
use App\Models\Consent;
use App\Models\ContentVersion;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\Suppression;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\NewsletterReportingService;
use App\Support\NewsletterHtml;
use App\Support\Permissions;
use App\Support\SendingQueue;
use App\Support\Settings;
use App\Support\Timezones;
use App\Support\Upgrade\TimezoneConversion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;

/**
 * An installation of 2.3.1 is upgraded by `php artisan migrate` alone (that is all its self-updater
 * runs) and nothing is lost: same rows, same moments, same permissions, same sign-in, same emails.
 */
class UpgradeFrom23Test extends UpgradeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->installVersion2();
        $this->upgrade();
    }

    public function test_no_row_is_lost_and_every_moment_is_the_same_in_utc(): void
    {
        $this->assertRowCountsAreUnchanged();
        $this->assertEveryInstantIsUnchanged();

        // Hand-checked, on both sides of both changes of 2026 (Rome: UTC+1 in winter, UTC+2 in summer).
        $at = fn (string $email): string => (string) DB::table('subscribers')->where('email', $email)->value('created_at');
        $this->assertSame('2026-01-15 11:00:00', $at('anna@example.test'));
        $this->assertSame('2026-03-29 00:30:00', $at('bruno@example.test'));
        $this->assertSame('2026-03-29 01:30:00', DB::table('subscribers')->where('email', 'carla@example.test')->value('confirmed_at'));
        $this->assertSame('2026-07-15 10:00:00', $at('dario@example.test'));
        $this->assertSame('2026-10-24 23:30:00', DB::table('subscribers')->where('email', 'dario@example.test')->value('unsubscribed_at'));
        // 02:30 on the night clocks go back happened twice: read as the first one (summer time).
        $this->assertSame('2026-10-25 00:30:00', $at('fabio@example.test'));
        $this->assertSame('2026-10-25 02:30:00', $at('gaia@example.test'));
    }

    public function test_the_installation_keeps_reading_the_same_clock(): void
    {
        $this->assertSame('2.x', Settings::get('installation.origin'));
        $this->assertSame('Europe/Rome', Timezones::organisation());
        $this->assertSame('UTC', config('app.timezone'));

        $summary = Settings::get('upgrade.timezone');
        $this->assertSame('Europe/Rome', $summary['from']);
        $this->assertGreaterThan(40, $summary['rows']);
    }

    public function test_everyone_keeps_the_role_they_had(): void
    {
        $roles = User::query()->with('roles')->orderBy('id')->get()->mapWithKeys(fn (User $user): array => [$user->email => $user->roleName()])->all();

        $this->assertSame([
            'ada@example.test' => Permissions::ADMINISTRATOR,
            'marco@example.test' => Permissions::MANAGER,
            'elena@example.test' => Permissions::EDITOR,
            'paula@example.test' => Permissions::ADMINISTRATOR,
        ], $roles);

        $editor = User::query()->where('email', 'elena@example.test')->firstOrFail();
        $manager = User::query()->where('email', 'marco@example.test')->firstOrFail();

        $this->assertTrue($editor->can('messages.create'));
        $this->assertFalse($editor->can('subscribers.view'));
        $this->assertFalse($editor->can('dashboard.view'));
        $this->assertTrue($manager->can('subscribers.delete'));
        $this->assertTrue($manager->can('messages.send'));
        $this->assertFalse($manager->can('users.manage'));
        $this->assertEquals(['Administrator' => 2, 'Manager' => 1, 'Editor' => 1], Settings::get('upgrade.roles'));
    }

    public function test_the_same_password_signs_in(): void
    {
        $this->post('/login', ['email' => 'elena@example.test', 'password' => $this->fixture['credentials']['password']])->assertRedirect('/');

        $this->assertAuthenticatedAs(User::query()->where('email', 'elena@example.test')->firstOrFail());
        // 2.x: an Editor lands on the campaigns.
        $this->get('/')->assertRedirect('/campaigns');
        $this->get('/campaigns')->assertOk()->assertInertia(fn (Assert $page) => $page->has('campaigns.data', 2)->where('timezone', 'Europe/Rome'));
    }

    public function test_the_same_authenticator_app_keeps_working(): void
    {
        $ada = User::query()->where('email', 'ada@example.test')->firstOrFail();

        $this->assertTrue($ada->hasEnabledTwoFactorAuthentication());
        $this->assertFalse($ada->two_factor_setup_required);
        // The recovery codes of 2.x were stored as hashes: they could not be carried over, new ones were made.
        $this->assertCount(8, $ada->recoveryCodes());

        $this->post('/login', ['email' => 'ada@example.test', 'password' => $this->fixture['credentials']['password']])->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($this->fixture['credentials']['totp_secret'])])->assertRedirect('/');
        $this->assertAuthenticatedAs($ada);
    }

    public function test_people_who_received_codes_by_email_keep_receiving_them(): void
    {
        Mail::fake();
        $marco = User::query()->where('email', 'marco@example.test')->firstOrFail();

        $this->assertTrue($marco->usesEmailCodes());
        $this->assertFalse($marco->two_factor_setup_required);
        $this->assertFalse($marco->hasEnabledTwoFactorAuthentication());
        $this->assertEquals(['moved' => ['ada@example.test'], 'setup_required' => ['marco@example.test']], Settings::get('upgrade.two_factor'));

        $this->post('/login', ['email' => 'marco@example.test', 'password' => $this->fixture['credentials']['password']])->assertRedirect('/email-code');
        $code = Mail::sent(SignInCode::class)->first()->code;
        $this->post('/email-code', ['code' => $code])->assertRedirect('/');
        $this->get('/')->assertOk();
    }

    public function test_messages_keep_their_status_schedule_and_audience(): void
    {
        $statuses = Message::query()->pluck('status', 'subject')->map->value->all();

        $this->assertSame('sent', $statuses['Spring release']);
        $this->assertSame('draft', $statuses['Draft by the editor']);
        $this->assertSame('ready', $statuses['Scheduled for next June']);
        $this->assertSame('sending', $statuses['Going out now']);

        foreach ($this->fixture['audiences'] as $messageId => $emails) {
            $this->assertSame($emails, Message::query()->findOrFail($messageId)->targetSubscribers()->orderBy('email')->pluck('email')->all());
        }
    }

    public function test_a_scheduled_message_goes_out_at_the_same_moment(): void
    {
        Queue::fake();
        $message = Message::query()->where('subject', 'Scheduled for next June')->firstOrFail();

        // 2.x: 15 June 2027 at 09:00 in Rome, which is 07:00 UTC.
        $this->assertTrue($message->scheduled_at->equalTo(Carbon::parse('2027-06-15 09:00:00', 'Europe/Rome')));

        $this->travelTo(Carbon::parse('2027-06-15 06:59:30', 'UTC'));
        $this->artisan('newsletter:send-scheduled')->assertSuccessful();
        $this->assertSame(MessageStatus::Ready, $message->fresh()->status);

        $this->travelTo(Carbon::parse('2027-06-15 07:00:30', 'UTC'));
        $this->artisan('newsletter:send-scheduled')->assertSuccessful();
        $this->assertSame(MessageStatus::Sending, $message->fresh()->status);

        // Anna and Bruno carry "news"; Carla too; Anna also carries the excluded "vip".
        Queue::assertPushed(SendNewsletterEmail::class, 2);
    }

    public function test_existing_templates_and_messages_render_byte_for_byte_as_before_plus_the_mark(): void
    {
        $this->assertNotEmpty($this->fixture['rendered']);

        foreach ($this->fixture['rendered'] as $messageId => $expected) {
            $message = Message::query()->with('template')->findOrFail($messageId);

            $this->assertSame($expected['composed'], NewsletterHtml::compose($message), $expected['subject']);
            // What 2.x rendered, closed by the "Powered by newsletter" mark every email carries since 3.1.
            $this->assertSame(NewsletterHtml::withBadge($expected['preview']), NewsletterHtml::preview($message, 'Ada', 'ada@example.test'), $expected['subject']);
        }

        foreach ($this->fixture['tables']['templates'] as $template) {
            $this->assertSame($template['html_content'], DB::table('templates')->where('id', $template['id'])->value('html_content'));
            $this->assertSame(
                json_decode($template['placeholders'], true),
                json_decode(DB::table('templates')->where('id', $template['id'])->value('placeholders'), true),
            );
        }
    }

    public function test_templates_and_drafts_start_their_history_with_what_they_contained(): void
    {
        foreach ($this->fixture['tables']['templates'] as $template) {
            $version = ContentVersion::query()->where('subject_type', 'template')->where('subject_id', $template['id'])->sole();
            $this->assertSame(1, $version->number);
            $this->assertSame($template['html_content'], $version->snapshot['html_content']);
            $this->assertSame($template['name'], $version->snapshot['name']);
            $this->assertNull($version->user_id);
        }

        $drafts = collect($this->fixture['tables']['messages'])->where('status', 'draft');
        $this->assertGreaterThan(0, $drafts->count(), 'the fixture has drafts');

        foreach ($drafts as $message) {
            $version = ContentVersion::query()->where('subject_type', 'message')->where('subject_id', $message['id'])->sole();
            $model = Message::query()->findOrFail($message['id']);

            $this->assertSame($message['subject'], $version->snapshot['subject']);
            $this->assertSame($message['html_content'], $version->snapshot['html_content']);
            $this->assertEquals(array_filter($model->versionSnapshot(), fn ($part) => $part !== null), array_filter($version->snapshot, fn ($part) => $part !== null));
            $this->assertNull($model->recordVersion(), 'saving the draft unchanged adds no version');
        }

        // Messages that already went out are their own record.
        $this->assertSame($drafts->count(), ContentVersion::query()->where('subject_type', 'message')->count());
    }

    public function test_people_who_subscribed_before_get_a_consent_without_invented_proof(): void
    {
        $subscribers = collect($this->fixture['tables']['subscribers']);
        $confirmedOnce = $subscribers->whereNotNull('confirmed_at');
        $this->assertGreaterThan(0, $confirmedOnce->count());

        $this->assertSame($confirmedOnce->count(), Consent::query()->count());

        foreach ($confirmedOnce as $row) {
            $consent = Consent::query()->where('subscriber_id', $row['id'])->sole();
            $subscriber = Subscriber::withTrashed()->findOrFail($row['id']);

            $this->assertSame('legacy', $consent->source);
            $this->assertFalse($consent->proof_captured);
            $this->assertNull($consent->ip_address);
            $this->assertTrue($consent->granted_at->equalTo($subscriber->confirmed_at));
            $this->assertSame($row['status'] === 'confirmed', $consent->revoked_at === null, "consent of a {$row['status']} subscriber");
        }

        $this->assertSame(0, Suppression::query()->count());
        $this->assertSame(64, strlen((string) Settings::get('privacy.suppression_key')));
    }

    public function test_nothing_of_the_old_panel_is_left_in_the_database(): void
    {
        foreach (['imports', 'exports', 'failed_import_rows'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is gone");
        }

        foreach (['app_authentication_secret', 'app_authentication_recovery_codes', 'has_email_authentication'] as $column) {
            $this->assertFalse(Schema::hasColumn('users', $column), "users.{$column} is gone");
        }

        // Its notifications are ordinary ones now, with what people read and nothing else.
        $this->assertSame([SystemNotification::class], DB::table('notifications')->distinct()->pluck('type')->all());
        $notification = DB::table('notifications')->where('data', 'like', '%Sending completed%')->sole();
        $this->assertEquals(
            ['title' => 'Sending completed', 'body' => '"Spring release" was sent to 3 recipients.', 'status' => 'success', 'url' => null],
            json_decode($notification->data, true),
        );
    }

    public function test_files_exported_by_the_old_panel_are_deleted_and_the_check_says_so_first(): void
    {
        Storage::fake('local');
        $this->installVersion2();
        Storage::disk('local')->put('filament_exports/7/subscribers.csv', "email\nada@example.test\n");
        Storage::disk('local')->put('livewire-tmp/upload.csv', 'x');
        Storage::disk('local')->put('backups/kept.zip', 'x');
        DB::table('imports')->insert(['file_name' => 'people.csv', 'file_path' => 'x', 'importer' => 'x', 'total_rows' => 1, 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('newsletter:upgrade', ['--check' => true])
            ->expectsOutputToContain('failed_import_rows')
            ->expectsOutputToContain('filament_exports')
            ->assertSuccessful();
        Storage::disk('local')->assertExists('filament_exports/7/subscribers.csv');
        $this->assertSame(1, DB::table('imports')->count(), 'the check changes nothing');

        $this->upgrade();

        Storage::disk('local')->assertMissing('filament_exports/7/subscribers.csv');
        Storage::disk('local')->assertMissing('livewire-tmp/upload.csv');
        Storage::disk('local')->assertExists('backups/kept.zip');
    }

    public function test_reports_give_the_numbers_version_2_gave(): void
    {
        $service = app(NewsletterReportingService::class);
        $sorted = function (array $report): array {
            usort($report['by_message'], fn (array $a, array $b): int => $a['message_id'] <=> $b['message_id']);

            return $report;
        };

        foreach ($this->fixture['reports'] as $name => $report) {
            $user = User::query()->where('email', $report['user'])->firstOrFail();

            $this->assertSame(
                $sorted($report['result']),
                $sorted($service->build($user, $report['campaign_id'], Carbon::parse($report['from']), Carbon::parse($report['to']))),
                $name,
            );
        }

        // The send of 25 October at 01:30 in Rome is 23:30 UTC on the 24th: it still belongs to the 25th.
        $autumn = $this->fixture['reports']['autumn-admin']['result'];
        $this->assertSame([['date' => '2026-10-25', 'sends' => 1]], $autumn['timeseries']);
    }

    public function test_api_tokens_keep_working_with_the_access_they_had(): void
    {
        $tokens = $this->fixture['credentials']['tokens'];

        $this->withToken($tokens['api'])->getJson('/api/user')->assertOk()->assertJsonPath('email', 'ada@example.test');
        $this->app['auth']->forgetGuards();
        $this->withToken($tokens['wildcard'])->getJson('/api/tags')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($tokens['mcp'])->getJson('/api/user')->assertForbidden();
    }

    public function test_sending_stays_on_the_queue_the_workers_listen_on(): void
    {
        $this->assertSame('newsletters', SendingQueue::name());
        $this->assertSame('newsletters', DB::table('jobs')->value('queue'));

        Queue::fake();
        SendNewsletterEmail::dispatch(DB::table('message_sends')->value('id'));
        Queue::assertPushedOn('newsletters', SendNewsletterEmail::class);
    }

    public function test_administrators_are_told_what_changed_and_old_notices_are_still_there(): void
    {
        $ada = User::query()->where('email', 'ada@example.test')->firstOrFail();
        $this->actingAs($ada)->withSession(['auth.password_confirmed_at' => time()]);

        $notices = collect($this->getJson('/notifications')->assertOk()->json('notifications'));

        $this->assertSame(
            '/settings/upgrade',
            $notices->firstWhere('title', 'Newsletter è stato aggiornato alla versione 3')['url'] ?? null,
            'the notice is shown in the language of who reads it',
        );
        $this->assertNotNull($notices->firstWhere('title', 'Sending completed'), 'the notification written by 2.x is still shown');

        $this->get('/settings/upgrade')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/upgrade')
            ->where('organisationTimezone', 'Europe/Rome')
            ->where('queue', 'newsletters')
            ->where('twoFactor.setup_required', ['marco@example.test'])
            ->where('roles.Administrator', 2));

        $paula = User::query()->where('email', 'paula@example.test')->firstOrFail();
        $this->actingAs($paula)->withSession(['auth.password_confirmed_at' => time()]);
        $this->assertContains(
            'O Newsletter foi atualizado para a versão 3',
            $this->getJson('/notifications')->assertOk()->json('notifications.*.title'),
        );

        $elena = User::query()->where('email', 'elena@example.test')->firstOrFail();
        $this->assertSame(0, $elena->notifications()->count());
    }

    public function test_migrating_again_changes_nothing(): void
    {
        $before = DB::table('message_sends')->orderBy('id')->get()->toJson();

        $this->assertStringContainsString('Nothing to migrate', $this->upgrade());
        $summary = (new TimezoneConversion(DB::connection()))->run();

        $this->assertSame([], $summary['tables']);
        $this->assertSame($before, DB::table('message_sends')->orderBy('id')->get()->toJson());
        $this->assertEveryInstantIsUnchanged();
    }

    public function test_passwords_and_campaign_ownership_are_untouched(): void
    {
        foreach ($this->fixture['tables']['users'] as $user) {
            $this->assertSame($user['password'], DB::table('users')->where('id', $user['id'])->value('password'));
        }
        $this->assertTrue(Hash::check($this->fixture['credentials']['password'], (string) DB::table('users')->where('email', 'paula@example.test')->value('password')));
        $this->assertSame('marco@example.test', Campaign::query()->where('slug', 'product-news')->firstOrFail()->user->email);
        $this->assertSame(1, Campaign::onlyTrashed()->count());
    }
}
