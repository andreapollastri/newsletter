<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmation;
use App\Models\Activity;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Public sign-up — the page and the form embedded in other sites — is a switch in Settings, off on a
 * new installation.
 */
class PublicSignUpSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_installation_takes_no_sign_ups_from_the_public(): void
    {
        Mail::fake();

        $this->get('/subscribe')->assertNotFound();
        $this->post('/subscribe', ['email' => 'ada@example.com'])->assertNotFound();
        $this->post('/subscribe/embedded', ['email' => 'ada@example.com'])->assertNotFound();

        $this->assertSame(0, Subscriber::query()->count());
        Mail::assertNothingSent();
    }

    public function test_what_people_already_on_the_list_need_keeps_working_with_sign_up_off(): void
    {
        $pending = Subscriber::factory()->create(['status' => SubscriberStatus::Pending, 'confirmation_token' => str_repeat('a', 64)]);
        $confirmed = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $gone = Subscriber::factory()->create(['status' => SubscriberStatus::Unsubscribed]);

        $this->get('/subscribe/confirm/'.$pending->confirmation_token)->assertOk()->assertViewIs('subscribe.confirmed');
        $this->assertSame(SubscriberStatus::Confirmed, $pending->fresh()->status);

        $this->get(route('unsubscribe', $confirmed))->assertOk();
        $this->get($confirmed->preferencesUrl())->assertOk();

        // Nowhere to send them: the pages do not offer to subscribe again.
        $this->get($gone->preferencesUrl())->assertOk()->assertDontSee('Subscribe again');
        $this->get('/subscribe/confirm/not-a-token')->assertOk()->assertDontSee('Subscribe again');

        Settings::set('subscribe.public', true);
        $this->get($gone->preferencesUrl())->assertSee('Subscribe again');
    }

    public function test_the_switch_in_settings_opens_and_closes_sign_up(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create());
        $settings = ['organisation_name' => 'Acme', 'organisation_timezone' => 'UTC', 'audit_retention_days' => 365];

        $this->get('/settings')->assertInertia(fn (Assert $page) => $page->where('settings.public_sign_up', false));

        $this->put('/settings', $settings + ['public_sign_up' => true])->assertSessionHasNoErrors();
        $this->get('/subscribe')->assertOk();
        $this->post('/subscribe/embedded', ['email' => 'ada@example.com'])->assertViewIs('subscribe.pending');
        Mail::assertSent(SubscriptionConfirmation::class);
        $this->assertTrue(Activity::query()->where('event', 'settings.updated')->latest('id')->firstOrFail()->properties['new']['subscribe.public']);

        // A form that does not know about the switch leaves it as it is.
        $this->put('/settings', $settings)->assertSessionHasNoErrors();
        $this->get('/subscribe')->assertOk();

        $this->put('/settings', $settings + ['public_sign_up' => false])->assertSessionHasNoErrors();
        $this->get('/subscribe')->assertNotFound();
    }

    public function test_an_installation_that_already_has_subscribers_keeps_sign_up_open_and_is_told(): void
    {
        $administrator = User::factory()->create();
        $editor = User::factory()->editor()->create();
        Subscriber::factory()->create();

        $this->migrateAgain();

        $this->assertTrue(Settings::bool('subscribe.public'));
        $this->assertSame(1, $administrator->notifications()->count());
        $this->assertSame('/settings', $administrator->notifications()->sole()->data['url']);
        $this->assertSame(0, $editor->notifications()->count());
    }

    public function test_an_installation_without_subscribers_or_that_already_chose_is_left_alone(): void
    {
        $administrator = User::factory()->create();

        $this->migrateAgain();
        $this->assertFalse(Settings::bool('subscribe.public'));

        Subscriber::factory()->create();
        Settings::set('subscribe.public', false);

        $this->migrateAgain();
        $this->assertFalse(Settings::bool('subscribe.public'));
        $this->assertSame(0, $administrator->notifications()->count());
    }

    /**
     * Runs the migration of 3.0.2 again, as on an installation that is being updated.
     */
    private function migrateAgain(): void
    {
        DB::table('migrations')->where('migration', '2026_12_03_010100_keep_sign_up_open_where_it_is_in_use')->delete();
        Artisan::call('migrate', ['--force' => true]);
        Settings::flush();
    }
}
