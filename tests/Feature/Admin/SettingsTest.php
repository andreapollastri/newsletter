<?php

namespace Tests\Feature\Admin;

use App\Models\Activity;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Providers\AppServiceProvider;
use App\Support\Settings;
use App\Support\Timezones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_installation_starts_in_utc_on_the_default_queue(): void
    {
        $this->assertSame('3.x', Settings::get('installation.origin'));
        $this->assertSame('UTC', Timezones::organisation());
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertNull(Settings::get('sending.queue'));
    }

    public function test_an_administrator_changes_the_organisation_settings(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/index')
            ->where('settings.organisation_timezone', 'UTC')
            ->where('settings.require_two_factor', false)
            ->where('withoutSecondFactor', 1)
            ->where('upgraded', false));

        $this->put('/settings', ['organisation_name' => 'Acme News', 'organisation_timezone' => 'Europe/Rome', 'require_two_factor' => false, 'audit_retention_days' => 180])
            ->assertSessionHasNoErrors();

        $this->assertSame('Europe/Rome', Timezones::organisation());
        $this->get('/settings')->assertInertia(fn (Assert $page) => $page->where('app.name', 'Acme News')->where('timezone', 'Europe/Rome'));

        $entry = Activity::query()->where('event', 'settings.updated')->firstOrFail();
        $this->assertSame('Europe/Rome', $entry->properties['new']['organisation.timezone']);
    }

    public function test_an_unknown_time_zone_is_refused(): void
    {
        $this->actingAs(User::factory()->create());

        $this->put('/settings', ['organisation_name' => 'Acme', 'organisation_timezone' => 'Mars/Olympus', 'audit_retention_days' => 365])
            ->assertSessionHasErrors('organisation_timezone');
    }

    public function test_clock_time_tasks_follow_the_organisation_zone(): void
    {
        Settings::set('organisation.timezone', 'Europe/Rome');

        // What every request and every scheduler run does when the application boots.
        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('Europe/Rome', config('app.schedule_timezone'));
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_a_person_chooses_their_own_language_and_zone(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->put('/account/profile', ['name' => 'Ada', 'email' => $user->email, 'locale' => 'de', 'timezone' => 'browser'])->assertSessionHasNoErrors();
        $this->assertSame('browser', $user->fresh()->timezone);
        $this->get('/account/profile')->assertInertia(fn (Assert $page) => $page->where('locale', 'de')->where('auth.user.timezone', 'browser'));

        $this->put('/account/profile', ['name' => 'Ada', 'email' => $user->email, 'locale' => 'xx', 'timezone' => 'Nowhere/City'])
            ->assertSessionHasErrors(['locale', 'timezone']);
        $this->put('/account/profile', ['name' => 'Ada', 'email' => $user->email, 'locale' => 'de', 'timezone' => null])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->timezone);
    }

    public function test_the_bell_shows_new_notices_and_those_written_by_version_2(): void
    {
        $user = User::factory()->create();
        $user->notify(new SystemNotification('Sending completed', 'Done.', 'success', '/messages'));
        // A row as Filament stored it in 2.x.
        $user->notifications()->create([
            'id' => '11111111-1111-4111-8111-111111111111',
            'type' => 'Filament\\Notifications\\DatabaseNotification',
            'data' => ['title' => 'Sending started', 'body' => 'Old row', 'status' => 'success', 'format' => 'filament', 'actions' => []],
        ]);
        $this->actingAs($user);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('unreadNotifications', 2));
        $titles = $this->getJson('/notifications')->assertOk()->assertJsonPath('unread', 2)->json('notifications.*.title');
        $this->assertEqualsCanonicalizing(['Sending completed', 'Sending started'], $titles);

        $this->postJson('/notifications/read')->assertOk();
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('unreadNotifications', 0));
    }
}
