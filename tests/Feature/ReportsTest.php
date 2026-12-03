<?php

namespace Tests\Feature;

use App\Mail\ReportMail;
use App\Models\Activity;
use App\Models\Bounce;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\ReportSchedule;
use App\Models\ReportShare;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\Reports\MessageReport;
use App\Services\Reports\OverviewReport;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Reports: one set of numbers for the screen, the files, the shared links and the scheduled emails.
 */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-03 12:00:00');
        Settings::setMany(['organisation.name' => 'Acme', 'organisation.timezone' => 'Europe/Rome']);
        $this->actingAs(User::factory()->create());

        $this->message = Message::factory()->sent()->create(['subject' => '=SUM(1) December news', 'sent_at' => now()->subDays(2), 'campaign_id' => Campaign::factory()->create(['name' => 'Monthly'])]);
    }

    /**
     * Ten recipients: 8 sent (1 bounced for good), 1 failed, 1 waiting. Of the 7 delivered, 4 opened
     * (one twice), 2 clicked, 1 was "opened" only by a machine, 1 unsubscribed saying why.
     */
    private function sendTheMessage(): void
    {
        $started = now()->subDays(2);
        $send = fn (string $email, array $attributes = []): MessageSend => MessageSend::factory()->create($attributes + ['message_id' => $this->message->id, 'subscriber_id' => Subscriber::factory()->confirmed()->create(['email' => $email]), 'sent_at' => $started]);

        $opened = [
            $send('ada@gmail.com', ['opens_count' => 2, 'clicks_count' => 3]),
            $send('bob@gmail.com', ['opens_count' => 1, 'clicks_count' => 1]),
            $send('cy@outlook.com', ['opens_count' => 1]),
            $send('di@example.org', ['opens_count' => 1]),
        ];

        foreach ($opened as $index => $row) {
            MessageOpen::create(['message_send_id' => $row->id, 'opened_at' => $started->copy()->addMinutes(30 + 60 * $index), 'opens_total' => $row->opens_count, 'client' => $index < 2 ? 'Gmail' : 'Outlook', 'device' => $index === 0 ? 'mobile' : 'desktop']);
        }

        MessageClick::create(['message_send_id' => $opened[0]->id, 'url' => 'https://example.com/a', 'clicked_at' => $started->copy()->addMinutes(40), 'clicks_total' => 2]);
        MessageClick::create(['message_send_id' => $opened[0]->id, 'url' => 'https://example.com/b', 'clicked_at' => $started->copy()->addMinutes(50)]);
        MessageClick::create(['message_send_id' => $opened[1]->id, 'url' => 'https://example.com/a', 'clicked_at' => $started->copy()->addHours(30)]);

        $machine = $send('eve@icloud.com');
        MessageOpen::create(['message_send_id' => $machine->id, 'opened_at' => $started->copy()->addMinute(), 'is_machine' => true]);
        MessageClick::create(['message_send_id' => $machine->id, 'url' => 'https://example.com/a', 'clicked_at' => $started->copy()->addMinute(), 'is_machine' => true]);

        $send('fay@gmail.com');
        $left = $send('gus@outlook.com');
        $left->subscriber->update(['status' => 'unsubscribed', 'unsubscribed_at' => now()->subDay(), 'unsubscribed_from_message_id' => $this->message->id, 'unsubscribe_reason' => 'too_many']);

        $bounced = $send('hal@nowhere.test');
        Bounce::create(['message_send_id' => $bounced->id, 'email' => 'hal@nowhere.test', 'type' => 'hard', 'detected_at' => $started]);

        $send('ivy@gmail.com', ['sent_at' => null, 'failed_at' => $started, 'error_message' => 'Refused']);
        $send('jo@gmail.com', ['sent_at' => null]);
    }

    public function test_the_report_of_a_message_counts_people_apart_from_machines_and_rates_over_what_was_delivered(): void
    {
        $this->sendTheMessage();

        $report = app(MessageReport::class)->build($this->message);

        $this->assertSame([
            'recipients' => 10, 'sent' => 8, 'failed' => 1, 'pending' => 1, 'delivered' => 7, 'delivery_reported' => false,
            'unique_opens' => 4, 'total_opens' => 5, 'machine_opens' => 1, 'unique_clicks' => 2, 'total_clicks' => 4,
            'bounces' => 1, 'hard_bounces' => 1, 'soft_bounces' => 0, 'complaints' => 0, 'unsubscribes' => 1,
            'open_rate' => 57.1, 'click_rate' => 28.6, 'click_to_open_rate' => 50.0, 'bounce_rate' => 12.5, 'unsubscribe_rate' => 14.3,
        ], $report['summary']);

        $this->assertSame([8, 7, 4, 2], array_column($report['funnel'], 'value'));
        $this->assertSame([['url' => 'https://example.com/a', 'unique' => 2, 'total' => 3], ['url' => 'https://example.com/b', 'unique' => 1, 'total' => 1]], $report['links']);
        $this->assertSame([['name' => 'Gmail', 'count' => 2], ['name' => 'Outlook', 'count' => 2]], $report['clients']);
        $this->assertEqualsCanonicalizing([['name' => 'desktop', 'count' => 3], ['name' => 'mobile', 'count' => 1]], $report['devices']);
        $this->assertSame(['domain' => 'gmail.com', 'sent' => 3, 'opened' => 2, 'clicked' => 2, 'bounced' => 0], $report['domains'][0]);
        $this->assertSame(1, collect($report['domains'])->firstWhere('domain', 'nowhere.test')['bounced']);
        $this->assertSame([['reason' => 'too_many', 'count' => 1]], $report['unsubscribe_reasons']);

        // The first two days, hour by hour: opens at +0:30, +1:30, +2:30, +3:30; clicks at +0:40, +0:50, +30:00.
        $this->assertCount(48, $report['timeline']);
        $this->assertSame([1, 1, 1, 1, 0], array_column(array_slice($report['timeline'], 0, 5), 'opens'));
        $this->assertSame([2, 1], [$report['timeline'][0]['clicks'], $report['timeline'][30]['clicks']]);
    }

    public function test_deliveries_reported_by_the_provider_replace_the_estimate(): void
    {
        MessageSend::factory()->count(3)->create(['message_id' => $this->message->id, 'sent_at' => now()->subDay(), 'delivered_at' => now()->subDay()]);
        MessageSend::factory()->sent()->create(['message_id' => $this->message->id]);

        $summary = app(MessageReport::class)->build($this->message)['summary'];

        $this->assertSame([4, 3, true], [$summary['sent'], $summary['delivered'], $summary['delivery_reported']]);
    }

    public function test_the_message_page_shows_the_report_and_filters_who_received_it(): void
    {
        $this->sendTheMessage();

        $this->get("/messages/{$this->message->id}")->assertInertia(fn (Assert $page) => $page
            ->component('messages/show')
            ->where('report.summary.unique_opens', 4)
            ->where('report.summary.open_rate', 57.1)
            ->has('sends.data', 10)
            ->where('can.export', true));

        $shown = fn (string $filter): array => collect($this->get("/messages/{$this->message->id}?show={$filter}")->viewData('page')['props']['sends']['data'])->pluck('email')->sort()->values()->all();

        $this->assertSame(['ada@gmail.com', 'bob@gmail.com', 'cy@outlook.com', 'di@example.org'], $shown('opened'));
        $this->assertSame(['ada@gmail.com', 'bob@gmail.com'], $shown('clicked'));
        $this->assertSame(['eve@icloud.com', 'fay@gmail.com', 'gus@outlook.com'], $shown('not_opened'));
        $this->assertSame(['hal@nowhere.test'], $shown('bounced'));
        $this->assertSame(['ivy@gmail.com'], $shown('failed'));
    }

    public function test_the_overview_compares_the_period_with_the_one_before_and_leaves_testing_messages_out(): void
    {
        $this->sendTheMessage();

        // The period before: a worse message. And one sent only to a testing tag, which never counts.
        $earlier = Message::factory()->sent()->create(['sent_at' => now()->subDays(40)]);
        MessageSend::factory()->count(4)->create(['message_id' => $earlier->id, 'sent_at' => now()->subDays(40)]);
        MessageSend::factory()->create(['message_id' => $earlier->id, 'sent_at' => now()->subDays(40), 'opens_count' => 1]);

        $test = Message::factory()->sent()->create(['sent_at' => now()->subDay()]);
        $test->tags()->attach(Tag::factory()->testing()->create());
        MessageSend::factory()->count(5)->create(['message_id' => $test->id, 'sent_at' => now()->subDay(), 'opens_count' => 1]);

        $report = app(OverviewReport::class)->build(30, 'Europe/Rome');

        $this->assertSame(['value' => 8, 'previous' => 5], $report['kpis']['emails_sent']);
        $this->assertSame(['value' => 57.1, 'previous' => 20.0], $report['kpis']['open_rate']);
        $this->assertSame(['value' => 12.5, 'previous' => 0.0], $report['kpis']['bounce_rate']);
        $this->assertSame(['value' => 1, 'previous' => 0], $report['kpis']['unsubscribes']);
        $this->assertSame(1, $report['kpis']['messages_sent']['value']);

        $this->assertCount(30, $report['series']);
        $this->assertSame(['date' => '2026-12-01', 'sent' => 8, 'opens' => 4, 'clicks' => 2], collect($report['series'])->firstWhere('date', '2026-12-01'));
        $this->assertSame(Subscriber::query()->where('status', 'confirmed')->count(), $report['growth'][29]['total']);

        // Opens at 12:30, 13:30, 14:30 and 15:30 UTC on Tuesday 1 December are an hour later in Rome.
        $this->assertSame([1, 1, 1, 1], array_slice($report['heatmap'][1], 13, 4));
        $this->assertSame(4, array_sum(array_merge(...$report['heatmap'])));

        $this->assertSame(['=SUM(1) December news'], array_column($report['messages'], 'subject'));
        // Who reads is about people, whatever they read: the four of this message, the one of the
        // earlier message (40 days ago) and the five who opened the test.
        $this->assertSame(10, $report['cohorts']['active']);
        $this->assertSame(Subscriber::query()->where('status', 'confirmed')->count(), array_sum($report['cohorts']));
    }

    public function test_a_long_period_is_shown_week_by_week(): void
    {
        $report = app(OverviewReport::class)->build(365, 'Europe/Rome');

        $this->assertLessThanOrEqual(54, count($report['series']));
        $this->assertSame('2025-12-01', $report['series'][0]['date'], 'weeks start on Monday');
    }

    public function test_reports_download_in_four_formats_with_the_same_numbers_and_harmless_cells(): void
    {
        $this->sendTheMessage();

        $pdf = $this->get("/messages/{$this->message->id}/report?format=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());

        $json = $this->get("/messages/{$this->message->id}/report?format=json")->assertOk();
        $this->assertSame(57.1, $json->json('summary.open_rate'));

        $csv = (string) $this->get("/messages/{$this->message->id}/report?format=csv")->assertOk()->getContent();
        $this->assertStringContainsString("\"'=SUM(1) December news\"", $csv, 'a subject that looks like a formula is written as text');
        $this->assertStringContainsString('"People who opened",4', $csv);
        $this->assertStringContainsString('https://example.com/a,2,3', $csv);

        $xlsx = $this->get("/messages/{$this->message->id}/report?format=xlsx")->assertOk();
        $reader = new Reader;
        $reader->open($xlsx->baseResponse->getFile()->getPathname());
        $sheets = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = array_map(fn ($row): array => $row->toArray(), iterator_to_array($sheet->getRowIterator(), false));
        }

        $reader->close();

        $this->assertSame(['Summary', 'First 48 hours', 'Links', 'Mail programs', 'Devices', 'Domains', 'Unsubscribe reasons'], array_keys($sheets));
        $this->assertContains(['Subject', "'=SUM(1) December news"], $sheets['Summary']);
        $this->assertContains(['People who opened', 4], $sheets['Summary']);
        $this->assertSame(['https://example.com/a', 2, 3], $sheets['Links'][1]);

        $this->get('/reports/download?format=pdf&days=30')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(8, $this->get('/reports/download?format=json&days=30')->json('kpis.emails_sent.value'));
        $this->get('/reports/download?format=docx')->assertNotFound();

        $this->assertSame(6, Activity::query()->where('event', 'reports.downloaded')->count());
    }

    public function test_reading_and_exporting_reports_follow_the_permissions(): void
    {
        $this->actingAs(User::factory()->editor()->create());
        $this->get('/reports')->assertForbidden();
        $this->get('/reports/download?format=csv')->assertForbidden();
        $this->post('/reports/shares', ['kind' => 'overview', 'days' => 30, 'expires_in_days' => 7])->assertForbidden();
        $this->post('/reports/schedules', ['frequency' => 'weekly', 'recipients' => ['a@example.com'], 'locale' => 'en'])->assertForbidden();

        $this->actingAs(User::factory()->manager()->create());
        $this->get('/reports?days=90')->assertInertia(fn (Assert $page) => $page->component('reports/index')->where('filters.days', 90)->where('report.period.days', 90)->has('report.heatmap', 7));
        $this->get('/reports?days=12')->assertInertia(fn (Assert $page) => $page->where('filters.days', 30));
    }

    public function test_a_shared_link_shows_totals_without_people_until_it_expires_or_is_revoked(): void
    {
        $this->sendTheMessage();

        $response = $this->post('/reports/shares', ['kind' => 'message', 'message_id' => $this->message->id, 'expires_in_days' => 7])->assertSessionHasNoErrors();
        $link = $response->getSession()->get('shared_link');
        $share = ReportShare::query()->sole();

        $this->assertStringNotContainsString($share->token_hash, $link, 'only a hash of the token is kept');
        $this->assertSame('2026-12-10', $share->expires_at->toDateString());

        auth()->logout();
        $page = $this->get($link)->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $page->assertSee('December news')->assertSee('57.1%')->assertDontSee('ada@gmail.com')->assertDontSee('gmail.com/');
        $page->assertSee('=SUM(1) December news', false);
        $this->get($link.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(1, $share->refresh()->views);

        $this->get(route('reports.shared', 'not-a-token'))->assertNotFound();

        $this->travel(8)->days();
        $this->get($link)->assertNotFound();

        $this->travelBack();
        $this->travelTo('2026-12-04 12:00:00');
        $this->get($link)->assertOk();
        $this->actingAs(User::factory()->create())->delete("/reports/shares/{$share->id}")->assertSessionHas('success');
        auth()->logout();
        $this->get($link)->assertNotFound();
        $this->get($link.'/pdf')->assertNotFound();
    }

    public function test_an_overview_can_be_shared_too_and_a_link_to_a_deleted_message_stops_working(): void
    {
        $overview = $this->post('/reports/shares', ['kind' => 'overview', 'days' => 90, 'expires_in_days' => 1])->getSession()->get('shared_link');
        $message = $this->post('/reports/shares', ['kind' => 'message', 'message_id' => $this->message->id, 'expires_in_days' => 1])->getSession()->get('shared_link');
        $this->post('/reports/shares', ['kind' => 'overview', 'expires_in_days' => 1])->assertSessionHasErrors('days');
        $this->post('/reports/shares', ['kind' => 'overview', 'days' => 90, 'expires_in_days' => 365])->assertSessionHasErrors('expires_in_days');

        $this->message->delete();
        auth()->logout();

        $this->get($overview)->assertOk()->assertSee('Last 90 days');
        $this->get($message)->assertNotFound();
    }

    public function test_scheduled_reports_go_out_on_their_day_once_in_the_language_asked(): void
    {
        Mail::fake();
        $this->sendTheMessage();

        $this->post('/reports/schedules', ['frequency' => 'weekly', 'recipients' => ['boss@example.com', 'not-an-address'], 'locale' => 'it'])->assertSessionHasErrors('recipients.1');
        $this->post('/reports/schedules', ['frequency' => 'weekly', 'recipients' => ['boss@example.com', 'team@example.com'], 'locale' => 'it'])->assertSessionHasNoErrors();
        $this->post('/reports/schedules', ['frequency' => 'monthly', 'recipients' => ['board@example.com'], 'locale' => 'en'])->assertSessionHasNoErrors();

        // Thursday 3 December: nobody's day.
        $this->artisan('newsletter:send-reports')->assertSuccessful();
        Mail::assertNothingSent();

        $this->travelTo('2026-12-07 07:00:00');
        $this->artisan('newsletter:send-reports')->assertSuccessful();
        $this->artisan('newsletter:send-reports')->assertSuccessful();

        Mail::assertSentCount(1);
        Mail::assertSent(ReportMail::class, function (ReportMail $mail): bool {
            $pdf = $mail->attachments()[0];

            return $mail->hasTo('boss@example.com') && $mail->hasTo('team@example.com') && $mail->locale === 'it' && $mail->report['period']['days'] === 7 && str_starts_with($mail->pdf, '%PDF-') && $pdf !== null;
        });

        $this->travelTo('2027-01-01 07:00:00');
        $this->artisan('newsletter:send-reports')->assertSuccessful();
        Mail::assertSent(ReportMail::class, fn (ReportMail $mail): bool => $mail->hasTo('board@example.com') && $mail->report['period']['days'] === 30);

        $this->delete('/reports/schedules/'.ReportSchedule::query()->where('frequency', 'monthly')->value('id'))->assertSessionHas('success');
        $this->assertSame(1, ReportSchedule::query()->count());
    }
}
