<?php

namespace Tests\Feature;

use App\Models\Bounce;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class TrackingControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_open_tracking_creates_message_open_record(): void
    {
        $messageSend = MessageSend::factory()->sent()->create();

        $this->get(route('tracking.open', $messageSend))
            ->assertSuccessful()
            ->assertHeader('Content-Type', 'image/gif');

        $this->assertDatabaseHas('message_opens', [
            'message_send_id' => $messageSend->id,
        ]);
    }

    public function test_open_tracking_increments_opens_count(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['opens_count' => 0]);

        $this->get(route('tracking.open', $messageSend));

        $messageSend->refresh();
        $this->assertEquals(1, $messageSend->opens_count);
    }

    public function test_repeat_opens_add_to_the_total_of_the_same_record(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['opens_count' => 0]);

        $this->get(route('tracking.open', $messageSend))->assertSuccessful();
        $this->travel(5)->minutes();
        $this->get(route('tracking.open', $messageSend))->assertSuccessful();

        $open = MessageOpen::query()->sole();
        $this->assertSame(2, $messageSend->refresh()->opens_count);
        $this->assertSame(2, $open->opens_total);
        $this->assertTrue($open->last_opened_at->gt($open->opened_at));
    }

    public function test_an_open_made_by_a_machine_is_kept_apart_until_a_person_opens(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['opens_count' => 0]);

        // Apple Mail Privacy Protection: Apple's network, a bare user agent.
        $this->withServerVariables(['REMOTE_ADDR' => '17.58.100.1'])->withHeader('User-Agent', 'Mozilla/5.0')->get(route('tracking.open', $messageSend))->assertSuccessful();

        $open = MessageOpen::query()->sole();
        $this->assertTrue($open->is_machine);
        $this->assertSame(0, $messageSend->refresh()->opens_count);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148')
            ->get(route('tracking.open', $messageSend))->assertSuccessful();

        $open->refresh();
        $this->assertFalse($open->is_machine);
        $this->assertSame(['Apple Mail', 'mobile', 'iOS', '203.0.113.9'], [$open->client, $open->device, $open->os, $open->ip_address]);
        $this->assertSame(1, $messageSend->refresh()->opens_count);
    }

    public function test_the_anonymous_mode_counts_without_keeping_who_asked(): void
    {
        Settings::set('privacy.tracking', 'anonymous');
        $messageSend = MessageSend::factory()->sent()->create(['opens_count' => 0, 'clicks_count' => 0]);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36')->get(route('tracking.open', $messageSend))->assertSuccessful();
        $this->get($this->signedClickUrl($messageSend->id, 'https://example.com/a'))->assertRedirect('https://example.com/a');

        $this->assertSame([1, 1], [$messageSend->refresh()->opens_count, $messageSend->clicks_count]);
        $this->assertSame([null, null, null, null, null], array_values(MessageOpen::query()->sole()->only(['ip_address', 'user_agent', 'client', 'device', 'os'])));
        $this->assertSame([null, null], array_values(MessageClick::query()->sole()->only(['ip_address', 'user_agent'])));
    }

    public function test_nothing_is_recorded_when_tracking_is_off_and_links_still_work(): void
    {
        Settings::set('privacy.tracking', 'off');
        $messageSend = MessageSend::factory()->sent()->create(['opens_count' => 0, 'clicks_count' => 0]);

        $this->get(route('tracking.open', $messageSend))->assertSuccessful()->assertHeader('Content-Type', 'image/gif');
        $this->get($this->signedClickUrl($messageSend->id, 'https://example.com/a'))->assertRedirect('https://example.com/a');

        $this->assertDatabaseCount('message_opens', 0);
        $this->assertDatabaseCount('message_clicks', 0);
        $this->assertSame([0, 0], [$messageSend->refresh()->opens_count, $messageSend->clicks_count]);
    }

    public function test_a_link_followed_by_a_scanner_is_not_a_click(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['clicks_count' => 0]);
        $link = $this->signedClickUrl($messageSend->id, 'https://example.com/offer');

        $this->withHeader('User-Agent', 'Barracuda Sentinel (EE)')->get($link)->assertRedirect('https://example.com/offer');
        $this->assertSame(0, $messageSend->refresh()->clicks_count);
        $this->assertTrue(MessageClick::query()->sole()->is_machine);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15')->get($link)->assertRedirect('https://example.com/offer');
        $this->assertSame(1, $messageSend->refresh()->clicks_count);
        $this->assertSame([false, 'Safari', 'desktop', 'macOS'], array_values(MessageClick::query()->sole()->only(['is_machine', 'client', 'device', 'os'])));
    }

    public function test_click_tracking_creates_message_click_record(): void
    {
        $messageSend = MessageSend::factory()->sent()->create();
        $url = 'https://example.com/test-page';

        $this->get(route('tracking.click', [
            'messageSend' => $messageSend,
            'url' => base64_encode($url),
        ]))->assertRedirect($url);

        $this->assertDatabaseHas('message_clicks', [
            'message_send_id' => $messageSend->id,
            'url' => $url,
        ]);
    }

    public function test_click_tracking_increments_clicks_count(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['clicks_count' => 0]);
        $url = 'https://example.com/test-page';

        $this->get(route('tracking.click', [
            'messageSend' => $messageSend,
            'url' => base64_encode($url),
        ]));

        $messageSend->refresh();
        $this->assertEquals(1, $messageSend->clicks_count);
    }

    public function test_repeat_clicks_on_a_link_add_to_the_total_of_the_same_record(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['clicks_count' => 0]);
        $url = 'https://example.com/test-page';

        $this->get(route('tracking.click', ['messageSend' => $messageSend, 'url' => base64_encode($url)]))->assertRedirect($url);
        $this->get(route('tracking.click', ['messageSend' => $messageSend, 'url' => base64_encode($url)]))->assertRedirect($url);

        $this->assertSame(2, $messageSend->refresh()->clicks_count);
        $this->assertSame(2, MessageClick::query()->sole()->clicks_total);
    }

    public function test_click_tracking_counts_distinct_urls_separately(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['clicks_count' => 0]);

        $this->get(route('tracking.click', [
            'messageSend' => $messageSend,
            'url' => base64_encode('https://example.com/a'),
        ]))->assertRedirect('https://example.com/a');

        $this->get(route('tracking.click', [
            'messageSend' => $messageSend,
            'url' => base64_encode('https://example.com/b'),
        ]))->assertRedirect('https://example.com/b');

        $messageSend->refresh();
        $this->assertEquals(2, $messageSend->clicks_count);
        $this->assertDatabaseCount('message_clicks', 2);
    }

    public function test_click_tracking_redirects_to_original_url(): void
    {
        $messageSend = MessageSend::factory()->sent()->create();
        $url = 'https://example.com/some-page';

        $this->get(route('tracking.click', [
            'messageSend' => $messageSend,
            'url' => base64_encode($url),
        ]))->assertRedirect($url);
    }

    public function test_click_tracking_fails_without_url(): void
    {
        $messageSend = MessageSend::factory()->sent()->create();

        $this->get(route('tracking.click', ['messageSend' => $messageSend]))
            ->assertStatus(400);
    }

    public function test_click_tracking_fails_with_invalid_url(): void
    {
        $messageSend = MessageSend::factory()->sent()->create();

        $this->get(route('tracking.click', [
            'messageSend' => $messageSend,
            'url' => base64_encode('not-a-valid-url'),
        ]))->assertStatus(400);
    }

    public function test_click_tracking_redirects_when_message_send_row_was_removed(): void
    {
        $url = 'https://example.com/after-testing-purge';

        $this->get($this->signedClickUrl('019d6d6a-7303-71e5-b451-c303271926a5', $url))
            ->assertRedirect($url);

        $this->assertDatabaseCount('message_clicks', 0);
    }

    public function test_signed_click_tracking_records_click_and_redirects(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['clicks_count' => 0]);
        $url = 'https://example.com/signed?a=1&b=2';

        $this->get($this->signedClickUrl($messageSend->id, $url))
            ->assertRedirect($url);

        $this->assertSame(1, $messageSend->fresh()->clicks_count);
    }

    public function test_unsigned_click_link_for_unknown_send_is_rejected(): void
    {
        $this->get(route('tracking.click', [
            'messageSend' => '019d6d6a-7303-71e5-b451-c303271926a5',
            'url' => base64_encode('https://evil.example/phishing'),
        ]))->assertForbidden();
    }

    public function test_tampered_click_link_is_rejected(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['clicks_count' => 0]);

        $signed = $this->signedClickUrl($messageSend->id, 'https://example.com/original');
        $tampered = str_replace(
            urlencode(base64_encode('https://example.com/original')),
            urlencode(base64_encode('https://evil.example/phishing')),
            $signed,
        );

        $this->assertNotSame($signed, $tampered);

        $this->get($tampered)->assertForbidden();
        $this->assertSame(0, $messageSend->fresh()->clicks_count);
    }

    public function test_open_tracking_returns_pixel_when_message_send_row_was_removed(): void
    {
        $this->get(route('tracking.open', ['messageSend' => '019d6d6a-7303-71e5-b451-c303271926a5']))
            ->assertSuccessful()
            ->assertHeader('Content-Type', 'image/gif');

        $this->assertDatabaseCount('message_opens', 0);
    }

    public function test_open_tracking_ignores_bounced_sends(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['opens_count' => 0]);

        Bounce::create([
            'message_send_id' => $messageSend->id,
            'email' => $messageSend->subscriber->email,
            'type' => 'hard',
            'raw_message' => 'undelivered mail returned to sender',
            'detected_at' => now(),
        ]);

        $this->get(route('tracking.open', $messageSend))
            ->assertSuccessful()
            ->assertHeader('Content-Type', 'image/gif');

        $this->assertDatabaseCount('message_opens', 0);
        $this->assertSame(0, $messageSend->fresh()->opens_count);
    }

    public function test_click_tracking_ignores_bounced_sends(): void
    {
        $messageSend = MessageSend::factory()->sent()->create(['clicks_count' => 0]);
        $url = 'https://example.com/from-ndr';

        Bounce::create([
            'message_send_id' => $messageSend->id,
            'email' => $messageSend->subscriber->email,
            'type' => 'hard',
            'raw_message' => 'undelivered mail returned to sender',
            'detected_at' => now(),
        ]);

        $this->get(route('tracking.click', [
            'messageSend' => $messageSend,
            'url' => base64_encode($url),
        ]))->assertRedirect($url);

        $this->assertDatabaseCount('message_clicks', 0);
        $this->assertSame(0, $messageSend->fresh()->clicks_count);
    }

    public function test_tracking_returns_404_for_non_uuid_message_send_parameter(): void
    {
        $this->get(route('tracking.open', ['messageSend' => 'not-a-uuid']))
            ->assertNotFound();

        $this->get(route('tracking.click', [
            'messageSend' => 'not-a-uuid',
            'url' => base64_encode('https://example.com'),
        ]))->assertNotFound();
    }

    private function signedClickUrl(string $messageSendId, string $url): string
    {
        return URL::signedRoute('tracking.click', [
            'messageSend' => $messageSendId,
            'url' => base64_encode($url),
        ], absolute: false);
    }
}
