<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Bounce;
use App\Models\Message;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\Settings;
use App\Support\Tracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Settings → Privacy: how much is recorded about opens and clicks, and how long personal data that
 * is no longer needed is kept.
 */
class RetentionRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_nothing_is_pruned_until_a_rule_is_set(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $old = now()->subYears(2);
        $send = MessageSend::factory()->sent()->create();
        MessageOpen::create(['message_send_id' => $send->id, 'opened_at' => $old, 'ip_address' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0']);
        Subscriber::factory()->pending()->create(['created_at' => $old]);

        $this->artisan('newsletter:prune-personal-data')->assertSuccessful();

        $this->assertSame('203.0.113.9', MessageOpen::query()->sole()->ip_address);
        $this->assertSame(2, Subscriber::query()->count());
    }

    public function test_each_rule_forgets_what_is_older_than_its_days_and_nothing_else(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        Settings::setMany(['privacy.retention.tracking_days' => 30, 'privacy.retention.bounce_days' => 60, 'privacy.retention.pending_days' => 14]);

        $send = MessageSend::factory()->sent()->create(['opens_count' => 2, 'clicks_count' => 1]);
        $recent = MessageSend::factory()->sent()->create();
        $details = ['ip_address' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0', 'client' => 'Gmail'];
        $oldOpen = MessageOpen::create(['message_send_id' => $send->id, 'opened_at' => now()->subDays(31)] + $details);
        $newOpen = MessageOpen::create(['message_send_id' => $recent->id, 'opened_at' => now()->subDays(29)] + $details);
        $oldClick = MessageClick::create(['message_send_id' => $send->id, 'url' => 'https://example.com', 'clicked_at' => now()->subDays(31)] + $details);

        $oldBounce = Bounce::create(['email' => 'a@example.com', 'type' => 'hard', 'raw_message' => 'Raw', 'detected_at' => now()->subDays(61)]);
        $newBounce = Bounce::create(['email' => 'b@example.com', 'type' => 'hard', 'raw_message' => 'Raw', 'detected_at' => now()->subDays(59)]);

        $forgotten = Subscriber::factory()->pending()->create(['created_at' => now()->subDays(15)]);
        $waiting = Subscriber::factory()->pending()->create(['created_at' => now()->subDays(13)]);
        $confirmedLongAgo = Subscriber::factory()->confirmed()->create(['created_at' => now()->subYear()]);
        $contacted = Subscriber::factory()->pending()->create(['created_at' => now()->subDays(15)]);
        MessageSend::factory()->sent()->create(['subscriber_id' => $contacted->id, 'message_id' => Message::factory()->sent()]);

        $this->artisan('newsletter:prune-personal-data')->assertSuccessful();

        $this->assertSame([null, null, 'Gmail'], [$oldOpen->refresh()->ip_address, $oldOpen->user_agent, $oldOpen->client], 'the open stays: what goes is where it came from');
        $this->assertSame('203.0.113.9', $newOpen->refresh()->ip_address);
        $this->assertNull($oldClick->refresh()->ip_address);
        $this->assertSame([2, 1], [$send->refresh()->opens_count, $send->clicks_count]);

        $this->assertSame([null, 'hard'], [$oldBounce->refresh()->raw_message, $oldBounce->type]);
        $this->assertSame('Raw', $newBounce->refresh()->raw_message);

        $this->assertNull(Subscriber::withTrashed()->find($forgotten->id));
        $this->assertEqualsCanonicalizing([$waiting->id, $confirmedLongAgo->id, $contacted->id], Subscriber::query()->whereIn('id', [$waiting->id, $confirmedLongAgo->id, $contacted->id, $forgotten->id])->pluck('id')->all());
    }

    public function test_an_administrator_sets_the_privacy_rules_and_the_change_is_in_the_audit_log(): void
    {
        $this->actingAs(User::factory()->create());

        $payload = ['organisation_name' => 'Acme', 'organisation_timezone' => 'Europe/Rome', 'audit_retention_days' => 365];

        $this->put('/settings', $payload + ['privacy_tracking' => 'everything'])->assertSessionHasErrors('privacy_tracking');
        $this->put('/settings', $payload + ['organisation_privacy_url' => 'javascript:alert(1)'])->assertSessionHasErrors('organisation_privacy_url');

        $this->put('/settings', $payload + [
            'organisation_address' => ' Via Roma 1, Milano ',
            'organisation_privacy_url' => 'https://acme.test/privacy',
            'privacy_tracking' => 'anonymous',
            'retention_tracking_days' => 90,
            'retention_bounce_days' => 0,
            'retention_pending_days' => 30,
        ])->assertSessionHasNoErrors();

        $this->assertSame('anonymous', Tracking::mode());
        $this->assertFalse(Tracking::keepsRequestDetails());
        $this->assertSame(['Via Roma 1, Milano', 90, 30], [Settings::get('organisation.address'), Settings::get('privacy.retention.tracking_days'), Settings::get('privacy.retention.pending_days')]);

        $entry = Activity::query()->where('event', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertSame('anonymous', $entry->properties['new']['privacy.tracking']);
        $this->assertArrayNotHasKey('privacy.retention.bounce_days', $entry->properties['new'], 'zero where nothing was set is not a change');

        $this->get('/settings')->assertInertia(fn (Assert $page) => $page
            ->where('settings.privacy_tracking', 'anonymous')
            ->where('settings.retention_tracking_days', 90)
            ->where('settings.organisation_privacy_url', 'https://acme.test/privacy'));
    }

    public function test_tracking_switched_off_in_the_environment_wins_over_the_setting(): void
    {
        Settings::set('privacy.tracking', 'full');
        config(['newsletter.tracking.enabled' => false]);

        $this->assertSame('off', Tracking::mode());
        $this->assertFalse(Tracking::appliesTo(Subscriber::factory()->confirmed()->create()));
    }
}
