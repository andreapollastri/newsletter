<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Jobs\SendNewsletterEmail;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Message;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\AutomationRunner;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Automations that look at what people do with the emails: waiting for an open or a click
 * (issue #34), and a start for the people who stopped opening (issue #35).
 */
class AutomationEngagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        Queue::fake([SendNewsletterEmail::class]);
    }

    private function tick(): void
    {
        app(AutomationRunner::class)->tick();
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @param  array<string, mixed>  $attributes
     */
    private function automation(array $steps, array $attributes = []): Automation
    {
        $automation = Automation::query()->create($attributes + [
            'name' => 'Sequence',
            'status' => Automation::ACTIVE,
            'trigger' => 'subscribed',
            'activated_at' => now()->subMinute(),
            'steps' => AutomationRunner::normalise($steps, $attributes['trigger'] ?? 'subscribed'),
        ]);
        Automation::markMessages();

        return $automation;
    }

    private function open(Subscriber $subscriber, Message $message): void
    {
        $send = MessageSend::query()->where('message_id', $message->id)->where('subscriber_id', $subscriber->id)->sole();
        $send->update(['sent_at' => now(), 'opens_count' => 1]);
        MessageOpen::query()->create(['message_send_id' => $send->id, 'opened_at' => now()]);
    }

    public function test_who_opens_stops_and_who_does_not_open_gets_the_reminder(): void
    {
        $welcome = Message::factory()->withTemplate()->create();
        $reminder = Message::factory()->withTemplate()->create();
        $automation = $this->automation([
            ['type' => 'send', 'message_id' => $welcome->id],
            ['type' => 'wait_for', 'event' => 'open', 'amount' => 3, 'unit' => 'days', 'then' => 'stop', 'otherwise' => 'continue'],
            ['type' => 'send', 'message_id' => $reminder->id],
        ]);
        $this->assertSame($welcome->id, $automation->steps[1]['message_id'], 'the email waited for is the one before');

        $reader = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $silent = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $this->tick();

        $this->assertNotNull($automation->runs()->where('subscriber_id', $reader->id)->sole()->wait_until);

        $this->travel(5)->hours();
        $this->open($reader, $welcome);
        $this->tick();
        $this->tick();

        $this->assertSame(AutomationRun::DONE, $automation->runs()->where('subscriber_id', $reader->id)->sole()->status, 'opened: the automation is over for them');
        $this->assertSame(AutomationRun::RUNNING, $automation->runs()->where('subscriber_id', $silent->id)->sole()->status);
        $this->assertSame(0, MessageSend::query()->where('message_id', $reminder->id)->count());

        $this->travel(3)->days();
        $this->tick();

        $this->assertSame([$silent->id], MessageSend::query()->where('message_id', $reminder->id)->pluck('subscriber_id')->all());
        $this->assertSame(AutomationRun::DONE, $automation->runs()->where('subscriber_id', $silent->id)->sole()->status);
    }

    public function test_who_clicks_moves_on_at_once_and_who_does_not_leaves_when_the_time_is_over(): void
    {
        $offer = Message::factory()->withTemplate()->create();
        $thanks = Message::factory()->withTemplate()->create();
        $automation = $this->automation([
            ['type' => 'send', 'message_id' => $offer->id],
            ['type' => 'wait_for', 'event' => 'click', 'message_id' => $offer->id, 'amount' => 48, 'unit' => 'hours', 'then' => 'continue', 'otherwise' => 'stop'],
            ['type' => 'send', 'message_id' => $thanks->id],
        ]);
        $clicker = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $opener = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $this->tick();

        $this->travel(1)->hours();
        MessageSend::query()->where('subscriber_id', $clicker->id)->update(['sent_at' => now(), 'clicks_count' => 1]);
        $this->open($opener, $offer);
        $this->tick();
        $this->tick();

        $this->assertSame([$clicker->id], MessageSend::query()->where('message_id', $thanks->id)->pluck('subscriber_id')->all(), 'an open is not a click');

        $this->travel(2)->days();
        $this->tick();

        $this->assertSame(1, MessageSend::query()->where('message_id', $thanks->id)->count());
        $this->assertSame(AutomationRun::DONE, $automation->runs()->where('subscriber_id', $opener->id)->sole()->status);
    }

    public function test_the_builder_checks_the_new_steps(): void
    {
        $message = Message::factory()->withTemplate()->create();
        $base = ['name' => 'Follow-up', 'trigger' => 'subscribed'];

        $this->post('/automations', $base + ['steps' => [['type' => 'wait_for', 'amount' => 1, 'unit' => 'days'], ['type' => 'send', 'message_id' => $message->id]]])->assertSessionHasErrors('steps');
        $this->post('/automations', $base + ['steps' => [['type' => 'send', 'message_id' => $message->id], ['type' => 'wait_for', 'amount' => 1, 'unit' => 'days']]])->assertSessionHasErrors('steps');
        $this->post('/automations', $base + ['steps' => [['type' => 'unsubscribe'], ['type' => 'send', 'message_id' => $message->id]]])->assertSessionHasErrors('steps');
        $this->post('/automations', $base + ['steps' => [['type' => 'tag', 'action' => 'add', 'tag_id' => Tag::factory()->create()->id]]])->assertSessionHasErrors('steps');
        $this->post('/automations', ['name' => 'Inactive', 'trigger' => 'inactive', 'trigger_inactive_days' => 3, 'steps' => [['type' => 'unsubscribe']]])->assertSessionHasErrors('trigger_inactive_days');
        $this->assertSame(0, Automation::query()->count());

        $this->post('/automations', ['name' => 'Sunset', 'trigger' => 'inactive', 'trigger_inactive_days' => 120, 'steps' => [
            ['type' => 'send', 'message_id' => $message->id],
            ['type' => 'wait_for', 'event' => 'open', 'amount' => 7, 'unit' => 'days', 'then' => 'stop', 'otherwise' => 'whatever'],
            ['type' => 'unsubscribe'],
            ['type' => 'webhook', 'url' => 'https://crm.example.com/hooks/newsletter'],
        ]])->assertSessionHasNoErrors();

        $automation = Automation::query()->sole();
        $this->assertSame([120, 3], [$automation->trigger_inactive_days, $automation->trigger_inactive_emails]);
        $this->assertEquals(['type' => 'wait_for', 'event' => 'open', 'message_id' => $message->id, 'amount' => 7, 'unit' => 'days', 'then' => 'stop', 'otherwise' => 'continue'], $automation->steps[1]);
    }

    public function test_people_who_stopped_opening_enter_and_are_taken_off_the_list(): void
    {
        $tag = Tag::factory()->create(['name' => 'Sunset']);
        $automation = $this->automation([
            ['type' => 'tag', 'action' => 'add', 'tag_id' => $tag->id],
            ['type' => 'unsubscribe'],
        ], ['trigger' => 'inactive', 'trigger_inactive_days' => 90, 'trigger_inactive_emails' => 2]);

        $person = fn (array $attributes = []): Subscriber => Subscriber::factory()->confirmed()->create($attributes + ['confirmed_at' => now()->subYear()]);
        $sends = fn (Subscriber $subscriber, int $count, int $daysAgo = 10) => MessageSend::factory()->count($count)->sent()->create(['subscriber_id' => $subscriber->id, 'sent_at' => now()->subDays($daysAgo)]);

        $dormant = $person();
        $sends($dormant, 3);
        $reader = $person();
        $sends($reader, 3);
        MessageOpen::query()->create(['message_send_id' => MessageSend::query()->where('subscriber_id', $reader->id)->value('id'), 'opened_at' => now()->subDays(5)]);
        $newcomer = $person(['confirmed_at' => now()->subDays(30)]);
        $sends($newcomer, 3);
        $private = $person(['do_not_track' => true]);
        $sends($private, 3);
        $quiet = $person();
        $sends($quiet, 1);
        $longAgo = $person();
        $sends($longAgo, 3, 200);

        $this->tick();

        $this->assertSame([$dormant->id], $automation->runs()->pluck('subscriber_id')->all());

        $dormant->refresh();
        $this->assertSame(SubscriberStatus::Unsubscribed, $dormant->status);
        $this->assertSame('inactive', $dormant->unsubscribe_reason);
        $this->assertTrue($dormant->tags()->whereKey($tag->id)->exists());
        $this->assertSame('automation', $dormant->consents()->latest('id')->value('revoked_source'));
        $this->assertSame(AutomationRun::DONE, $automation->runs()->sole()->status);
    }

    public function test_nobody_looks_inactive_while_opens_are_not_being_recorded(): void
    {
        $automation = $this->automation([['type' => 'unsubscribe']], ['trigger' => 'inactive', 'trigger_inactive_days' => 90, 'trigger_inactive_emails' => 1]);
        $dormant = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()->subYear()]);
        MessageSend::factory()->count(2)->sent()->create(['subscriber_id' => $dormant->id, 'sent_at' => now()->subDays(10)]);

        // Not one open or click by anybody in the whole period: tracking was not working.
        $this->tick();
        $this->assertSame(0, $automation->runs()->count());

        $reader = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()->subYear()]);
        $read = MessageSend::factory()->sent()->create(['subscriber_id' => $reader->id, 'sent_at' => now()->subDays(10), 'opens_count' => 1]);
        MessageOpen::query()->create(['message_send_id' => $read->id, 'opened_at' => now()->subDays(9)]);

        // Switched off after the automation was switched on: everybody would look inactive.
        Settings::set('privacy.tracking', 'off');
        $this->tick();
        $this->assertSame(0, $automation->runs()->count());
        $this->assertSame(SubscriberStatus::Confirmed, $dormant->refresh()->status);

        Settings::set('privacy.tracking', 'full');
        $this->tick();
        $this->assertSame([$dormant->id], $automation->runs()->pluck('subscriber_id')->all());
    }

    public function test_an_automation_for_inactive_people_needs_opens_and_clicks_to_be_recorded(): void
    {
        $automation = $this->automation([['type' => 'unsubscribe']], ['trigger' => 'inactive', 'trigger_inactive_days' => 90, 'status' => Automation::DRAFT]);
        Settings::set('privacy.tracking', 'off');

        $this->post("/automations/{$automation->id}/activate")->assertSessionHas('error');
        $this->assertSame(Automation::DRAFT, $automation->refresh()->status);

        Settings::set('privacy.tracking', 'anonymous');
        $this->post("/automations/{$automation->id}/activate")->assertSessionHas('success');
    }
}
