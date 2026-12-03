<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Models\Bounce;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The message pages (list, composer, report) — the scenarios the Filament resource was tested with.
 */
class MessagePagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    /**
     * @return list<string>
     */
    private function listedSubjects(?TestResponse $response = null): array
    {
        return array_column(($response ?? $this->get('/messages')->assertOk())->inertiaProps('messages.data'), 'subject');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'campaign_id' => Campaign::factory()->create(['user_id' => $this->user->id])->id,
            'template_id' => Template::factory()->create()->id,
            'subject' => 'Test Subject',
            'html_content' => '<p>Test content</p>',
            'status' => MessageStatus::Draft->value,
            'scheduled_at' => null,
            'tag_ids' => [],
            'excluded_tag_ids' => [],
        ];
    }

    public function test_can_render_list_page(): void
    {
        $this->get('/messages')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('messages/index')->has('messages.data', 0));
    }

    public function test_draft_testing_only_messages_are_visible(): void
    {
        $campaign = Campaign::factory()->create(['user_id' => $this->user->id]);
        Message::factory()->for($campaign)->create(['subject' => 'Normal broadcast']);
        $testingMessage = Message::factory()->for($campaign)->create(['subject' => 'Testing send']);
        $testingMessage->tags()->attach(Tag::factory()->testing()->create()->id);

        $this->assertEqualsCanonicalizing(['Normal broadcast', 'Testing send'], $this->listedSubjects());
    }

    public function test_sent_testing_only_messages_are_hidden(): void
    {
        $campaign = Campaign::factory()->create(['user_id' => $this->user->id]);
        $sentTestingMessage = Message::factory()->for($campaign)->sent()->create(['subject' => 'Sent test']);
        $sentTestingMessage->tags()->attach(Tag::factory()->testing()->create()->id);

        $this->assertSame([], $this->listedSubjects());
    }

    public function test_sent_messages_with_mixed_tags_are_visible(): void
    {
        $campaign = Campaign::factory()->create(['user_id' => $this->user->id]);
        $sentMessage = Message::factory()->for($campaign)->sent()->create(['subject' => 'Mixed audience']);
        $sentMessage->tags()->attach([Tag::factory()->testing()->create()->id, Tag::factory()->create()->id]);

        $this->assertSame(['Mixed audience'], $this->listedSubjects());
    }

    public function test_sent_messages_without_tags_are_visible(): void
    {
        Message::factory()->sent()->create(['subject' => 'Everyone']);

        $this->assertSame(['Everyone'], $this->listedSubjects());
    }

    public function test_can_render_create_page(): void
    {
        $this->get('/messages/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('messages/edit')
                ->where('message.id', null)
                ->where('canSchedule', true));
    }

    public function test_can_create_message(): void
    {
        $payload = $this->payload();

        $this->post('/messages', $payload)->assertRedirect();

        $this->assertDatabaseHas('messages', [
            'subject' => 'Test Subject',
            'campaign_id' => $payload['campaign_id'],
            'status' => MessageStatus::Draft->value,
        ]);
    }

    public function test_campaign_is_required(): void
    {
        $this->post('/messages', $this->payload(['campaign_id' => null]))->assertSessionHasErrors('campaign_id');
    }

    public function test_subject_is_required(): void
    {
        $this->post('/messages', $this->payload(['subject' => '']))->assertSessionHasErrors('subject');
    }

    public function test_html_content_is_required(): void
    {
        $this->post('/messages', $this->payload(['html_content' => '']))->assertSessionHasErrors('html_content');
    }

    public function test_can_render_edit_page(): void
    {
        $message = Message::factory()->create();

        $this->get("/messages/{$message->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('messages/edit')
                ->where('message.id', $message->id)
                ->where('message.subject', $message->subject));
    }

    public function test_cannot_open_edit_page_for_sent_message(): void
    {
        $message = Message::factory()->sent()->create();

        // A sent message is read-only: the composer hands over to its report.
        $this->get("/messages/{$message->id}/edit")->assertRedirect("/messages/{$message->id}");
        $this->put("/messages/{$message->id}", $this->payload())->assertForbidden();
    }

    public function test_can_edit_message(): void
    {
        $message = Message::factory()->create();

        $this->put("/messages/{$message->id}", $this->payload([
            'campaign_id' => $message->campaign_id,
            'subject' => 'Updated Subject',
            'html_content' => '<p>Updated content</p>',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('Updated Subject', $message->fresh()->subject);
        $this->assertSame('<p>Updated content</p>', $message->fresh()->html_content);
    }

    public function test_can_filter_by_status(): void
    {
        Message::factory()->create(['subject' => 'A draft']);
        Message::factory()->ready()->create(['subject' => 'A ready one']);

        $this->assertSame(['A draft'], $this->listedSubjects($this->get('/messages?status=draft')));
        $this->assertSame(['A ready one'], $this->listedSubjects($this->get('/messages?status=ready')));
    }

    public function test_can_duplicate_draft_message(): void
    {
        $message = Message::factory()->create(['subject' => 'Original']);

        $this->post("/messages/{$message->id}/duplicate")->assertRedirect();

        $this->assertDatabaseHas('messages', ['subject' => 'Original (Copy)', 'status' => MessageStatus::Draft->value]);
    }

    public function test_can_duplicate_sent_message(): void
    {
        $message = Message::factory()->sent()->create(['subject' => 'Went out']);

        $this->post("/messages/{$message->id}/duplicate")->assertRedirect();

        $this->assertDatabaseHas('messages', ['subject' => 'Went out (Copy)', 'status' => MessageStatus::Draft->value]);
    }

    public function test_duplicate_resets_scheduled_and_sent_dates(): void
    {
        $message = Message::factory()->sent()->create(['subject' => 'Dated', 'scheduled_at' => now()->subDay()]);

        $this->post("/messages/{$message->id}/duplicate");

        $copy = Message::query()->where('subject', 'Dated (Copy)')->firstOrFail();
        $this->assertNull($copy->scheduled_at);
        $this->assertNull($copy->sent_at);
    }

    public function test_duplicate_copies_tag_relationships(): void
    {
        $message = Message::factory()->create(['subject' => 'Tagged']);
        $included = Tag::factory()->count(2)->create();
        $excluded = Tag::factory()->create();
        $message->tags()->attach($included->modelKeys());
        $message->excludedTags()->attach($excluded->id);

        $this->post("/messages/{$message->id}/duplicate");

        $copy = Message::query()->where('subject', 'Tagged (Copy)')->firstOrFail();
        $this->assertEqualsCanonicalizing($included->modelKeys(), $copy->tags->modelKeys());
        $this->assertSame([$excluded->id], $copy->excludedTags->modelKeys());
    }

    public function test_can_create_message_with_excluded_tags(): void
    {
        $included = Tag::factory()->create();
        $excluded = Tag::factory()->create();

        $this->post('/messages', $this->payload(['tag_ids' => [$included->id], 'excluded_tag_ids' => [$excluded->id]]))->assertSessionHasNoErrors();

        $message = Message::query()->where('subject', 'Test Subject')->firstOrFail();
        $this->assertSame([$included->id], $message->tags->modelKeys());
        $this->assertSame([$excluded->id], $message->excludedTags->modelKeys());
    }

    public function test_cannot_include_and_exclude_the_same_tag(): void
    {
        $tag = Tag::factory()->create();

        $this->post('/messages', $this->payload(['tag_ids' => [$tag->id], 'excluded_tag_ids' => [$tag->id]]))->assertSessionHasErrors('tag_ids');

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_cannot_mix_testing_and_normal_tags(): void
    {
        $this->post('/messages', $this->payload([
            'tag_ids' => [Tag::factory()->testing()->create()->id, Tag::factory()->create()->id],
        ]))->assertSessionHasErrors('tag_ids');
    }

    public function test_send_now_skips_subscribers_with_excluded_tags(): void
    {
        Queue::fake();

        [$message, $kept, $skipped] = $this->messageWithExcludedSubscriber();

        $this->post("/messages/{$message->id}/send")->assertRedirect();

        $this->assertDatabaseHas('message_sends', ['message_id' => $message->id, 'subscriber_id' => $kept->id]);
        $this->assertDatabaseMissing('message_sends', ['message_id' => $message->id, 'subscriber_id' => $skipped->id]);
        $this->assertSame(MessageStatus::Sending, $message->fresh()->status);
    }

    public function test_scheduled_send_skips_subscribers_with_excluded_tags(): void
    {
        Queue::fake();

        [$message, $kept, $skipped] = $this->messageWithExcludedSubscriber();
        $message->update(['scheduled_at' => now()->subMinute()]);

        $this->artisan('newsletter:send-scheduled')->assertSuccessful();

        $this->assertDatabaseHas('message_sends', ['message_id' => $message->id, 'subscriber_id' => $kept->id]);
        $this->assertDatabaseMissing('message_sends', ['message_id' => $message->id, 'subscriber_id' => $skipped->id]);
    }

    public function test_send_now_needs_a_ready_message(): void
    {
        Queue::fake();
        Subscriber::factory()->confirmed()->create();
        $message = Message::factory()->create();

        $this->post("/messages/{$message->id}/send")->assertRedirect()->assertSessionHas('error');

        $this->assertSame(MessageStatus::Draft, $message->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_can_delete_draft_message(): void
    {
        $message = Message::factory()->create();

        $this->delete("/messages/{$message->id}")->assertRedirect('/messages');

        $this->assertDatabaseMissing('messages', ['id' => $message->id]);
    }

    public function test_can_delete_ready_message(): void
    {
        $message = Message::factory()->ready()->create();

        $this->delete("/messages/{$message->id}")->assertRedirect('/messages');

        $this->assertDatabaseMissing('messages', ['id' => $message->id]);
    }

    public function test_cannot_see_delete_action_for_sending_message(): void
    {
        $message = Message::factory()->create(['status' => MessageStatus::Sending]);

        $row = collect($this->get('/messages')->inertiaProps('messages.data'))->firstWhere('id', $message->id);

        $this->assertFalse($row['can']['delete']);
        $this->delete("/messages/{$message->id}")->assertForbidden();
        $this->assertDatabaseHas('messages', ['id' => $message->id]);
    }

    public function test_cannot_see_delete_action_for_sent_message(): void
    {
        $message = Message::factory()->sent()->create();

        $row = collect($this->get('/messages')->inertiaProps('messages.data'))->firstWhere('id', $message->id);

        $this->assertFalse($row['can']['delete']);
        $this->assertFalse($row['can']['update']);
        $this->delete("/messages/{$message->id}")->assertForbidden();
    }

    public function test_deleting_message_cascades_to_message_sends(): void
    {
        $message = Message::factory()->create();
        $send = MessageSend::factory()->create(['message_id' => $message->id]);

        $this->delete("/messages/{$message->id}");

        $this->assertDatabaseMissing('message_sends', ['id' => $send->id]);
    }

    public function test_create_form_shows_estimated_recipients_to_managers(): void
    {
        $tag = Tag::factory()->create();
        Subscriber::factory()->confirmed()->count(3)->create()->each(fn (Subscriber $subscriber) => $subscriber->tags()->attach($tag->id));
        Subscriber::factory()->confirmed()->create();
        Subscriber::factory()->pending()->create()->tags()->attach($tag->id);

        $this->actingAs(User::factory()->manager()->create());

        $this->get('/messages/create')->assertInertia(fn (Assert $page) => $page->where('canSchedule', true));
        $this->postJson('/messages/audience', ['tag_ids' => [$tag->id]])->assertOk()->assertExactJson(['count' => 3]);
        $this->postJson('/messages/audience', ['tag_ids' => []])->assertExactJson(['count' => 4]);
    }

    public function test_create_form_hides_estimated_recipients_from_editors(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->get('/messages/create')->assertInertia(fn (Assert $page) => $page->where('canSchedule', false));
        $this->postJson('/messages/audience', ['tag_ids' => []])->assertForbidden();
    }

    public function test_editors_always_save_drafts_without_a_schedule(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->post('/messages', $this->payload([
            'status' => MessageStatus::Ready->value,
            'scheduled_at' => now()->addDay()->toIso8601String(),
        ]))->assertSessionHasNoErrors();

        $message = Message::query()->where('subject', 'Test Subject')->firstOrFail();
        $this->assertSame(MessageStatus::Draft, $message->status);
        $this->assertNull($message->scheduled_at);
    }

    public function test_view_page_shows_bounces_for_the_message(): void
    {
        $message = Message::factory()->sent()->create();
        $send = MessageSend::factory()->sent()->create(['message_id' => $message->id]);
        Bounce::create([
            'message_send_id' => $send->id,
            'email' => $send->subscriber->email,
            'type' => 'hard',
            'raw_message' => '550 5.1.1 User unknown',
            'detected_at' => now(),
        ]);

        $this->get("/messages/{$message->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('messages/show')
                ->where('stats.bounces', 1)
                ->where('stats.sent', 1)
                ->has('sends.data', 1));
    }

    public function test_list_gives_send_and_schedule_times_as_utc_instants(): void
    {
        $this->travelTo('2026-06-10 12:00:00');
        $sent = Message::factory()->sent()->create(['sent_at' => now()->subDay()]);
        $scheduled = Message::factory()->ready()->create(['scheduled_at' => now()->addDays(3)]);

        $rows = collect($this->get('/messages')->inertiaProps('messages.data'))->keyBy('id');

        // The browser turns these into "1 day ago" / "in 3 days" in the viewer's language and zone.
        $this->assertSame('2026-06-09T12:00:00+00:00', $rows[$sent->id]['sent_at']);
        $this->assertSame('2026-06-13T12:00:00+00:00', $rows[$scheduled->id]['scheduled_at']);
    }

    public function test_a_schedule_sent_with_an_offset_is_stored_in_utc(): void
    {
        $this->travelTo('2026-06-10 12:00:00');

        $this->post('/messages', $this->payload([
            'status' => MessageStatus::Ready->value,
            'scheduled_at' => '2026-06-15T09:00:00+02:00',
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('messages', ['subject' => 'Test Subject', 'scheduled_at' => '2026-06-15 07:00:00']);
    }

    public function test_a_schedule_in_the_past_is_refused(): void
    {
        $this->post('/messages', $this->payload([
            'status' => MessageStatus::Ready->value,
            'scheduled_at' => now()->subHour()->toIso8601String(),
        ]))->assertSessionHasErrors('scheduled_at');
    }

    /**
     * @return array{0: Message, 1: Subscriber, 2: Subscriber}
     */
    private function messageWithExcludedSubscriber(): array
    {
        $included = Tag::factory()->create();
        $excluded = Tag::factory()->create();

        $kept = Subscriber::factory()->confirmed()->create();
        $kept->tags()->attach($included->id);
        $skipped = Subscriber::factory()->confirmed()->create();
        $skipped->tags()->attach([$included->id, $excluded->id]);

        $message = Message::factory()->ready()->create();
        $message->tags()->attach($included->id);
        $message->excludedTags()->attach($excluded->id);

        return [$message, $kept, $skipped];
    }
}
