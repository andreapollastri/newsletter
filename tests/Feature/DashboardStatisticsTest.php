<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Tag;
use App\Models\User;
use App\Services\DashboardStatistics;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The numbers of the dashboard — the scenarios the Filament chart widget was tested with,
 * plus the days being days of the reader's time zone.
 */
class DashboardStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private function open(MessageSend $send, mixed $at): void
    {
        MessageOpen::query()->forceCreate(['id' => (string) Str::uuid(), 'message_send_id' => $send->id, 'opened_at' => $at]);
    }

    public function test_it_counts_sends_and_opens_per_day(): void
    {
        $this->travelTo('2026-06-10 12:00:00');
        $message = Message::factory()->sent()->create();
        $today = MessageSend::factory()->sent()->create(['message_id' => $message->id, 'sent_at' => now()]);
        MessageSend::factory()->sent()->create(['message_id' => $message->id, 'sent_at' => now()->subDays(2)]);
        MessageSend::factory()->sent()->create(['message_id' => $message->id, 'sent_at' => now()->subDays(40)]);
        $this->open($today, now());

        $chart = collect(app(DashboardStatistics::class)->chart('7d', null, 'UTC'))->keyBy('bucket');

        $this->assertCount(7, $chart);
        $this->assertSame(1, $chart['2026-06-10']['sends']);
        $this->assertSame(1, $chart['2026-06-10']['opens']);
        $this->assertSame(1, $chart['2026-06-08']['sends']);
        $this->assertSame(2, $chart->sum('sends'));
    }

    public function test_it_counts_per_hour_for_the_last_24_hours(): void
    {
        $this->travelTo('2026-06-10 12:30:00');
        $message = Message::factory()->sent()->create();
        MessageSend::factory()->sent()->create(['message_id' => $message->id, 'sent_at' => now()]);
        MessageSend::factory()->sent()->create(['message_id' => $message->id, 'sent_at' => now()->subHours(2)]);

        $chart = app(DashboardStatistics::class)->chart('24h', null, 'UTC');

        $this->assertCount(24, $chart);
        $this->assertSame('2026-06-10T12:00:00Z', $chart[23]['bucket']);
        $this->assertSame(1, $chart[23]['sends']);
        $this->assertSame(1, $chart[21]['sends']);
        $this->assertSame(2, array_sum(array_column($chart, 'sends')));
    }

    public function test_testing_only_messages_are_excluded(): void
    {
        $this->travelTo('2026-06-10 12:00:00');
        $testing = Message::factory()->sent()->create();
        $testing->tags()->attach(Tag::factory()->testing()->create()->id);
        MessageSend::factory()->sent()->create(['message_id' => $testing->id, 'sent_at' => now()]);

        $statistics = app(DashboardStatistics::class);

        $this->assertSame(0, array_sum(array_column($statistics->chart('7d', null, 'UTC'), 'sends')));
        $this->assertSame(0, $statistics->summary('7d', null)['emails_sent']);
    }

    public function test_a_day_is_a_day_in_the_readers_zone(): void
    {
        $this->travelTo('2026-06-10 12:00:00');
        $message = Message::factory()->sent()->create();
        // 23:30 UTC on the 8th is already the 9th in Rome (UTC+2 in June).
        MessageSend::factory()->sent()->create(['message_id' => $message->id, 'sent_at' => '2026-06-08 23:30:00']);

        $statistics = app(DashboardStatistics::class);
        $utc = collect($statistics->chart('7d', null, 'UTC'))->keyBy('bucket');
        $rome = collect($statistics->chart('7d', null, 'Europe/Rome'))->keyBy('bucket');

        $this->assertSame(1, $utc['2026-06-08']['sends']);
        $this->assertSame(0, $utc['2026-06-09']['sends']);
        $this->assertSame(0, $rome['2026-06-08']['sends']);
        $this->assertSame(1, $rome['2026-06-09']['sends']);
    }

    public function test_rates_follow_the_definitions_of_version_2(): void
    {
        $message = Message::factory()->sent()->create();
        $clicked = MessageSend::factory()->sent()->opened()->clicked()->create(['message_id' => $message->id]);
        MessageSend::factory()->sent()->opened()->create(['message_id' => $message->id]);
        MessageSend::factory()->sent()->count(2)->create(['message_id' => $message->id]);
        $clicked->clicks()->forceCreate(['id' => (string) Str::uuid(), 'message_send_id' => $clicked->id, 'url' => 'https://example.com', 'clicked_at' => now()]);

        $summary = app(DashboardStatistics::class)->summary('1m', null);

        $this->assertSame(4, $summary['emails_sent']);
        $this->assertSame(50.0, $summary['open_rate']);
        $this->assertSame(25.0, $summary['click_rate']);
    }

    public function test_the_dashboard_page_uses_the_readers_zone(): void
    {
        Settings::set('organisation.timezone', 'Europe/Rome');
        $this->actingAs(User::factory()->create(['timezone' => 'America/New_York']));

        $this->get('/?period=7d')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard')
                ->where('zone', 'America/New_York')
                ->where('filters.period', '7d')
                ->has('chart', 7)
                ->has('stats.open_rate'));

        $this->actingAs(User::factory()->create());
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('zone', 'Europe/Rome')->where('timezone', 'Europe/Rome'));
    }
}
