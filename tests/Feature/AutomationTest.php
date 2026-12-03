<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Enums\SubscriberStatus;
use App\Http\Controllers\Web\AutomationController;
use App\Jobs\SendNewsletterEmail;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\AutomationRunner;
use App\Services\MessageCompletionService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Automations: people enter when they confirm or receive a tag, and go through the steps on their own clock.
 */
class AutomationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        Queue::fake([SendNewsletterEmail::class]);
    }

    /**
     * An automation that is on: welcome email, two days of wait, second email, then a tag.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{Automation, Message, Message, Tag}
     */
    private function welcomeSeries(array $attributes = []): array
    {
        $first = Message::factory()->withTemplate()->create(['subject' => 'Welcome']);
        $second = Message::factory()->withTemplate()->create(['subject' => 'How is it going?']);
        $tag = Tag::factory()->create(['name' => 'Welcomed']);

        $automation = Automation::query()->create($attributes + [
            'name' => 'Welcome series',
            'status' => Automation::ACTIVE,
            'trigger' => 'subscribed',
            'activated_at' => now()->subMinute(),
            'steps' => [
                ['type' => 'send', 'message_id' => $first->id],
                ['type' => 'wait', 'amount' => 2, 'unit' => 'days'],
                ['type' => 'send', 'message_id' => $second->id],
                ['type' => 'tag', 'action' => 'add', 'tag_id' => $tag->id],
            ],
        ]);
        AutomationController::markMessages();

        return [$automation, $first->refresh(), $second->refresh(), $tag];
    }

    private function tick(): void
    {
        app(AutomationRunner::class)->tick();
    }

    public function test_someone_who_confirms_goes_through_the_steps_on_their_own_clock(): void
    {
        [$automation, $first, $second, $tag] = $this->welcomeSeries();
        Subscriber::factory()->confirmed()->create(['confirmed_at' => now()->subDay()]);
        Subscriber::factory()->create(['status' => SubscriberStatus::Pending]);
        $ada = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);

        $this->tick();

        $this->assertSame([$ada->id], AutomationRun::query()->pluck('subscriber_id')->all(), 'only who confirmed after it was switched on');
        $this->assertSame([$first->id], MessageSend::query()->where('subscriber_id', $ada->id)->pluck('message_id')->all());
        Queue::assertPushed(SendNewsletterEmail::class, 1);

        $this->tick();
        $this->travel(47)->hours();
        $this->tick();
        $this->assertSame(1, MessageSend::query()->count(), 'the wait is not over');

        $this->travel(2)->hours();
        $this->tick();

        $this->assertEqualsCanonicalizing([$first->id, $second->id], MessageSend::query()->where('subscriber_id', $ada->id)->pluck('message_id')->all());
        $this->assertTrue($ada->tags()->whereKey($tag->id)->exists());
        $this->assertSame(AutomationRun::DONE, $automation->runs()->sole()->status);

        $this->tick();
        Queue::assertPushed(SendNewsletterEmail::class, 2);
    }

    public function test_a_tag_starts_it_for_who_receives_it_after_it_was_switched_on(): void
    {
        $trigger = Tag::factory()->create();
        [$automation] = $this->welcomeSeries(['trigger' => 'tag_added', 'trigger_tag_id' => $trigger->id]);
        $before = Subscriber::factory()->confirmed()->create();
        $before->tags()->attach($trigger->id, ['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        $after = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()->subYear()]);
        Subscriber::factory()->confirmed()->create();

        $this->tick();
        $this->assertSame(0, $automation->runs()->count());

        $after->tags()->attach($trigger->id);
        $this->tick();

        $this->assertSame([$after->id], $automation->runs()->pluck('subscriber_id')->all());
    }

    public function test_who_leaves_the_list_leaves_the_automation_and_a_break_only_delays_it(): void
    {
        [$automation, , $second] = $this->welcomeSeries();
        $gone = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $resting = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $this->tick();

        $gone->update(['status' => SubscriberStatus::Unsubscribed]);
        $resting->update(['paused_until' => now()->addDays(10)]);
        $this->travel(3)->days();
        $this->tick();

        $this->assertSame(AutomationRun::EXITED, $automation->runs()->where('subscriber_id', $gone->id)->sole()->status);
        $this->assertSame(AutomationRun::RUNNING, $automation->runs()->where('subscriber_id', $resting->id)->sole()->status);
        $this->assertSame(0, MessageSend::query()->where('message_id', $second->id)->count());

        $this->travel(8)->days();
        $this->tick();

        $this->assertSame([$resting->id], MessageSend::query()->where('message_id', $second->id)->pluck('subscriber_id')->all());
    }

    public function test_a_paused_automation_lets_nobody_in_and_moves_nobody_on(): void
    {
        [$automation, , $second] = $this->welcomeSeries();
        $inside = Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $this->tick();

        $this->post("/automations/{$automation->id}/pause")->assertSessionHas('success');
        Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        $this->travel(3)->days();
        $this->tick();

        $this->assertSame(1, $automation->runs()->count());
        $this->assertSame(0, MessageSend::query()->where('message_id', $second->id)->count());

        $this->post("/automations/{$automation->id}/activate")->assertSessionHas('success');
        $this->tick();

        $this->assertSame([$inside->id], MessageSend::query()->where('message_id', $second->id)->pluck('subscriber_id')->all(), 'who was inside continues');
        $this->assertSame(1, $automation->runs()->count(), 'who arrived during the pause stays out');
    }

    public function test_the_builder_saves_a_sequence_and_refuses_one_that_makes_no_sense(): void
    {
        $message = Message::factory()->withTemplate()->create();
        $sent = Message::factory()->sent()->create();
        $tag = Tag::factory()->create();
        $base = ['name' => 'Follow-up', 'trigger' => 'subscribed'];

        $this->post('/automations', $base + ['steps' => [['type' => 'wait', 'amount' => 1, 'unit' => 'days']]])->assertSessionHasErrors('steps');
        $this->post('/automations', $base + ['steps' => [['type' => 'send', 'message_id' => $sent->id]]])->assertSessionHasErrors('steps');
        $this->post('/automations', $base + ['steps' => [['type' => 'send', 'message_id' => $message->id], ['type' => 'wait', 'amount' => 1, 'unit' => 'days']]])->assertSessionHasErrors('steps');
        $this->post('/automations', $base + ['steps' => [['type' => 'send', 'message_id' => $message->id], ['type' => 'send', 'message_id' => $message->id]]])->assertSessionHasErrors('steps');
        $this->post('/automations', ['name' => 'By tag', 'trigger' => 'tag_added', 'steps' => [['type' => 'send', 'message_id' => $message->id]]])->assertSessionHasErrors('trigger_tag_id');
        $this->assertSame(0, Automation::query()->count());

        $this->post('/automations', $base + ['steps' => [['type' => 'wait', 'amount' => '3', 'unit' => 'weeks'], ['type' => 'send', 'message_id' => $message->id, 'extra' => 'x'], ['type' => 'tag', 'tag_id' => $tag->id]]])->assertSessionHasNoErrors();

        $automation = Automation::query()->sole();
        $this->assertSame(Automation::DRAFT, $automation->status);
        $this->assertEquals([
            ['type' => 'wait', 'amount' => 3, 'unit' => 'days'],
            ['type' => 'send', 'message_id' => $message->id],
            ['type' => 'tag', 'action' => 'add', 'tag_id' => $tag->id],
        ], $automation->steps);
        $this->assertTrue($message->refresh()->is_automated);

        $this->get("/automations/{$automation->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->component('automations/edit')
            ->where('automation.name', 'Follow-up')
            ->where('statistics.entered', 0)
            ->has('messages', 1));
        $this->get('/automations')->assertInertia(fn (Assert $page) => $page->component('automations/index')->where('automations.0.emails', 1));
    }

    public function test_an_automated_message_stays_a_draft_and_cannot_be_deleted(): void
    {
        [$automation, $first] = $this->welcomeSeries();
        $payload = ['campaign_id' => $first->campaign_id, 'template_id' => $first->template_id, 'subject' => 'Welcome!', 'html_content' => '<p>Hello</p>'];

        $this->put("/messages/{$first->id}", $payload + ['status' => 'ready'])->assertSessionHasErrors('status');
        $this->put("/messages/{$first->id}", $payload + ['status' => 'draft'])->assertSessionHasNoErrors();
        $this->delete("/messages/{$first->id}")->assertForbidden();
        $this->delete("/campaigns/{$first->campaign_id}")->assertSessionHas('error');

        $send = MessageSend::query()->create(['message_id' => $first->id, 'subscriber_id' => Subscriber::factory()->confirmed()->create()->id, 'sent_at' => now()]);
        $this->assertFalse(app(MessageCompletionService::class)->completeIfFinished($first), 'tomorrow somebody else reaches the step');
        $this->assertSame([MessageStatus::Draft, 'Welcome!'], [$first->refresh()->status, $first->subject]);
        $this->assertNotNull($send->refresh()->sent_at);

        $this->post("/messages/{$first->id}/duplicate")->assertRedirect();
        $this->assertFalse(Message::query()->where('subject', 'like', 'Welcome! (%')->sole()->is_automated, 'a copy is an ordinary draft');

        $this->delete("/automations/{$automation->id}")->assertSessionHas('error');
        $this->post("/automations/{$automation->id}/pause");
        $this->delete("/automations/{$automation->id}")->assertRedirect('/automations');

        $this->assertFalse($first->refresh()->is_automated);
        $this->delete("/messages/{$first->id}")->assertRedirect();
    }

    public function test_it_is_switched_on_only_when_its_emails_can_go_out_and_changed_only_while_it_is_off(): void
    {
        [$automation, $first] = $this->welcomeSeries(['status' => Automation::DRAFT, 'activated_at' => null]);
        $steps = $automation->steps;

        Message::query()->whereKey($first->id)->update(['subject' => ' ']);
        $this->post("/automations/{$automation->id}/activate")->assertSessionHas('error');
        $this->assertSame(Automation::DRAFT, $automation->refresh()->status);

        Message::query()->whereKey($first->id)->update(['subject' => 'Welcome']);
        $this->post("/automations/{$automation->id}/activate")->assertSessionHas('success');
        $this->assertSame(Automation::ACTIVE, $automation->refresh()->status);
        $this->assertNotNull($automation->activated_at);

        $this->put("/automations/{$automation->id}", ['name' => 'Renamed', 'trigger' => 'subscribed', 'steps' => $steps])->assertSessionHas('error');
        $this->assertSame('Welcome series', $automation->refresh()->name);
    }

    public function test_each_part_asks_for_its_own_permission(): void
    {
        [$automation] = $this->welcomeSeries();
        $analyst = User::factory()->create();
        $analyst->syncRoles([Permissions::ANALYST]);

        $this->actingAs($analyst);
        $this->get('/automations')->assertOk();
        $this->get('/automations/create')->assertForbidden();
        $this->put("/automations/{$automation->id}", ['name' => 'x', 'trigger' => 'subscribed', 'steps' => $automation->steps])->assertForbidden();
        $this->post("/automations/{$automation->id}/pause")->assertForbidden();
        $this->delete("/automations/{$automation->id}")->assertForbidden();
    }

    public function test_the_scheduled_command_moves_the_automations(): void
    {
        $this->welcomeSeries();
        Subscriber::factory()->confirmed()->count(3)->create(['confirmed_at' => now()]);

        $this->artisan('newsletter:run-automations')->expectsOutputToContain('3 entered')->assertSuccessful();

        $this->assertSame(3, MessageSend::query()->count());
    }
}
