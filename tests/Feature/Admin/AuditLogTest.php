<?php

namespace Tests\Feature\Admin;

use App\Models\Activity;
use App\Models\Subscriber;
use App\Models\Template;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_change_made_by_a_person_is_recorded_with_what_changed_and_from_where(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $subscriber = Subscriber::factory()->create(['name' => 'Before']);

        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeader('User-Agent', 'TestBrowser/1.0')
            ->put("/subscribers/{$subscriber->id}", ['email' => $subscriber->email, 'name' => 'After', 'status' => $subscriber->status->value]);

        $entry = Activity::query()->where('log_name', 'subscribers')->where('event', 'updated')->firstOrFail();
        $this->assertSame('ada@example.com', $entry->causer_label);
        $this->assertSame($subscriber->email, $entry->subject_label);
        $this->assertSame('203.0.113.9', $entry->ip_address);
        $this->assertSame('TestBrowser/1.0', $entry->user_agent);
        $this->assertSame('After', $entry->attribute_changes['attributes']['name']);
        $this->assertSame('Before', $entry->attribute_changes['old']['name']);
    }

    public function test_the_body_of_an_email_and_secrets_are_never_written_to_the_log(): void
    {
        $user = User::factory()->create();
        $template = Template::factory()->create();

        $this->actingAs($user)->put("/templates/{$template->id}", ['name' => 'Renamed', 'html_content' => '<p>SECRET-BODY {{body}}</p>']);
        $user->update(['name' => 'New name', 'password' => 'Another-Passw0rd!']);

        $logged = Activity::query()->get()->map(fn (Activity $activity): string => json_encode([$activity->attribute_changes, $activity->properties]))->implode(' ');

        $this->assertStringContainsString('Renamed', $logged);
        $this->assertStringNotContainsString('SECRET-BODY', $logged);
        $this->assertStringNotContainsString('password', $logged);
    }

    public function test_what_the_system_does_on_its_own_is_not_an_audit_event(): void
    {
        // Nobody is signed in: a public sign-up, a queue worker.
        Subscriber::factory()->create()->update(['name' => 'Changed by a job']);

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_the_page_filters_by_person_event_and_day_in_the_readers_zone(): void
    {
        Settings::set('organisation.timezone', 'Europe/Rome');
        $ada = User::factory()->create(['name' => 'Ada']);
        $grace = User::factory()->create(['name' => 'Grace']);

        // 22:30 UTC on 9 June is 00:30 on 10 June in Rome.
        $this->travelTo('2026-06-09 22:30:00');
        $this->actingAs($ada)->post('/tags', ['name' => 'night']);
        $this->travelTo('2026-06-10 10:00:00');
        $this->actingAs($grace)->post('/tags', ['name' => 'day']);

        $this->actingAs($ada);
        $this->get('/audit-log')->assertOk()->assertInertia(fn (Assert $page) => $page->component('audit/index')->has('entries.data', 2)->where('canExport', true));
        $this->get("/audit-log?user={$grace->id}")->assertInertia(fn (Assert $page) => $page->has('entries.data', 1)->where('entries.data.0.actor', $grace->email));
        $this->get('/audit-log?event=created&log=tags')->assertInertia(fn (Assert $page) => $page->has('entries.data', 2));
        $this->get('/audit-log?from=2026-06-10&to=2026-06-10')->assertInertia(fn (Assert $page) => $page->has('entries.data', 2));
        $this->get('/audit-log?to=2026-06-09')->assertInertia(fn (Assert $page) => $page->has('entries.data', 0));
        $this->get('/audit-log?search=night')->assertInertia(fn (Assert $page) => $page->has('entries.data', 1)->where('entries.data.0.at', '2026-06-09T22:30:00+00:00'));
    }

    public function test_the_export_is_a_csv_with_both_clocks_and_is_itself_recorded(): void
    {
        Settings::set('organisation.timezone', 'Europe/Rome');
        $this->travelTo('2026-06-10 10:00:00');
        $this->actingAs(User::factory()->create());
        $this->post('/tags', ['name' => 'exported']);

        $csv = $this->get('/audit-log/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('time (Europe/Rome)', $csv);
        $this->assertStringContainsString('2026-06-10T12:00:00+02:00', $csv);
        $this->assertStringContainsString('2026-06-10T10:00:00+00:00', $csv);
        $this->assertSame(1, Activity::query()->where('event', 'audit.exported')->count());
    }

    public function test_only_people_with_the_permission_read_or_export_the_log(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/audit-log')->assertForbidden();
        $this->get('/audit-log/export')->assertForbidden();
    }

    public function test_old_entries_are_pruned_after_the_retention_set_by_the_organisation(): void
    {
        $this->actingAs(User::factory()->create());
        $this->put('/settings', ['organisation_name' => 'Acme', 'organisation_timezone' => 'UTC', 'require_two_factor' => false, 'audit_retention_days' => 30])
            ->assertSessionHasNoErrors();
        $this->post('/tags', ['name' => 'old']);
        $this->travel(40)->days();
        $this->post('/tags', ['name' => 'recent']);

        (new AppServiceProvider($this->app))->boot();
        $this->artisan('activitylog:clean', ['--force' => true])->assertSuccessful();

        $this->assertSame(['recent'], Activity::query()->where('log_name', 'tags')->pluck('subject_label')->all());
    }

    public function test_a_deleted_account_keeps_its_history_but_not_who_it_was(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $ada = User::factory()->create(['email' => 'ada@example.com']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/login', ['email' => 'ada@example.com', 'password' => 'wrong-password']);

        $this->actingAs($ada)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/tags', ['name' => 'by-ada']);
        $this->actingAs($admin)->delete("/users/{$ada->id}")->assertRedirect();

        $this->assertSame(0, Activity::query()->where('causer_label', 'ada@example.com')->orWhere('subject_label', 'ada@example.com')->count());

        $created = Activity::query()->where('log_name', 'tags')->where('event', 'created')->firstOrFail();
        $this->assertStringStartsWith('Deleted account #', $created->causer_label);
        $this->assertNull($created->ip_address);
        $this->assertNull($created->user_agent);

        $failed = Activity::query()->where('event', 'auth.failed')->firstOrFail();
        $this->assertSame($created->causer_label, $failed->subject_label);
        $this->assertNull($failed->properties?->get('email'));

        $deleted = Activity::query()->where('event', 'users.deleted')->firstOrFail();
        $this->assertSame('admin@example.com', $deleted->causer_label);
        $this->assertSame($created->causer_label, $deleted->properties['account']);
    }

    public function test_addresses_can_be_kept_shortened(): void
    {
        config(['activitylog.mask_ip' => true]);
        User::factory()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);
        $this->assertSame('203.0.113.0', Activity::query()->where('event', 'auth.login')->value('ip_address'));

        $this->assertSame('2001:db8:85a3::', Activity::address('2001:db8:85a3:8d3:1319:8a2e:370:7348'));
        $this->assertNull(Activity::address('not-an-address'));
    }
}
