<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Models\Activity;
use App\Models\Message;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The subscriber pages: list, filters, create and edit, bulk actions, import and export.
 */
class SubscriberPagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_can_render_list_page(): void
    {
        Subscriber::factory()->count(3)->create();

        $this->get('/subscribers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('subscribers/index')->has('subscribers.data', 3));
    }

    public function test_can_render_detail_page(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();

        $this->get("/subscribers/{$subscriber->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('subscribers/show')->where('subscriber.email', $subscriber->email));
    }

    public function test_the_detail_page_tells_what_happened_newest_first(): void
    {
        $this->travelTo('2026-12-01 09:00:00');
        $subscriber = Subscriber::factory()->confirmed()->create(['locale' => 'it', 'do_not_track' => true]);
        $message = Message::factory()->sent()->create(['subject' => 'December news']);
        $send = MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => $subscriber->id, 'sent_at' => now()->addHour(), 'delivered_at' => now()->addHours(2)]);
        MessageOpen::create(['message_send_id' => $send->id, 'opened_at' => now()->addHours(3), 'is_machine' => true]);
        MessageClick::create(['message_send_id' => $send->id, 'url' => 'https://example.com/offer', 'clicked_at' => now()->addHours(4)]);
        $subscriber->update(['status' => SubscriberStatus::Unsubscribed, 'unsubscribed_at' => now()->addHours(5), 'unsubscribed_from_message_id' => $message->id, 'unsubscribe_reason' => 'too_many']);

        $this->get("/subscribers/{$subscriber->id}")->assertInertia(fn (Assert $page) => $page
            ->where('subscriber.locale', 'it')
            ->where('subscriber.do_not_track', true)
            ->where('subscriber.unsubscribe_reason', 'too_many')
            ->where('timeline.0.type', 'unsubscribed')
            ->where('timeline.0.detail', 'too_many')
            ->where('timeline.1.type', 'clicked')
            ->where('timeline.1.detail', 'https://example.com/offer')
            ->where('timeline.2.type', 'opened')
            ->where('timeline.2.machine', true)
            ->where('timeline.3.type', 'delivered')
            ->where('timeline.4.type', 'sent')
            ->where('timeline.4.subject', 'December news')
            ->where('timeline.4.message_id', $message->id));
    }

    public function test_language_and_the_wish_not_to_be_tracked_are_saved_with_the_subscriber(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();
        $payload = ['email' => $subscriber->email, 'status' => 'confirmed', 'tags' => []];

        $this->put("/subscribers/{$subscriber->id}", $payload + ['locale' => 'xx'])->assertSessionHasErrors('locale');
        $this->put("/subscribers/{$subscriber->id}", $payload + ['locale' => 'de', 'do_not_track' => true])->assertSessionHasNoErrors();
        $this->assertSame(['de', true], [$subscriber->refresh()->locale, $subscriber->do_not_track]);

        // A form that does not send them leaves them as they are.
        $this->put("/subscribers/{$subscriber->id}", $payload)->assertSessionHasNoErrors();
        $this->assertSame(['de', true], [$subscriber->refresh()->locale, $subscriber->do_not_track]);
    }

    public function test_can_create_subscriber(): void
    {
        $tag = Tag::factory()->create();

        $this->post('/subscribers', ['email' => 'test@example.com', 'name' => 'Test User', 'status' => 'pending', 'tags' => [$tag->id]])
            ->assertSessionHasNoErrors();

        $subscriber = Subscriber::query()->where('email', 'test@example.com')->firstOrFail();
        $this->assertSame('Test User', $subscriber->name);
        $this->assertSame(SubscriberStatus::Pending, $subscriber->status);
        $this->assertNotNull($subscriber->confirmation_token);
        $this->assertSame([$tag->id], $subscriber->tags->modelKeys());
    }

    public function test_creating_a_confirmed_subscriber_records_when(): void
    {
        $this->post('/subscribers', ['email' => 'confirmed@example.com', 'status' => 'confirmed'])->assertSessionHasNoErrors();

        $this->assertNotNull(Subscriber::query()->where('email', 'confirmed@example.com')->firstOrFail()->confirmed_at);
    }

    public function test_email_is_required(): void
    {
        $this->post('/subscribers', ['email' => '', 'status' => 'pending'])->assertSessionHasErrors('email');
    }

    public function test_email_must_be_valid(): void
    {
        $this->post('/subscribers', ['email' => 'not-an-email', 'status' => 'pending'])->assertSessionHasErrors('email');
    }

    public function test_email_must_be_unique(): void
    {
        Subscriber::factory()->create(['email' => 'existing@example.com']);

        $this->post('/subscribers', ['email' => 'existing@example.com', 'status' => 'pending'])->assertSessionHasErrors('email');
    }

    public function test_can_edit_subscriber(): void
    {
        $subscriber = Subscriber::factory()->pending()->create();

        $this->put("/subscribers/{$subscriber->id}", ['email' => $subscriber->email, 'name' => 'Updated Name', 'status' => 'confirmed'])
            ->assertSessionHasNoErrors();

        $subscriber->refresh();
        $this->assertSame('Updated Name', $subscriber->name);
        $this->assertSame(SubscriberStatus::Confirmed, $subscriber->status);
        $this->assertNotNull($subscriber->confirmed_at);
    }

    public function test_can_filter_by_status(): void
    {
        Subscriber::factory()->confirmed()->count(2)->create();
        Subscriber::factory()->pending()->create();

        $this->get('/subscribers?status=confirmed')->assertInertia(fn (Assert $page) => $page->has('subscribers.data', 2));
        $this->get('/subscribers?status=pending')->assertInertia(fn (Assert $page) => $page->has('subscribers.data', 1));
    }

    public function test_can_search_and_filter_by_tag(): void
    {
        $tag = Tag::factory()->create();
        // Names are given: a random one could contain the text that is searched for.
        Subscriber::factory()->create(['email' => 'ada@example.com', 'name' => 'Countess of Lovelace'])->tags()->attach($tag->id);
        Subscriber::factory()->create(['email' => 'grace@example.com', 'name' => 'Grace Hopper']);

        $this->get('/subscribers?search=ada')->assertInertia(fn (Assert $page) => $page->has('subscribers.data', 1)->where('subscribers.data.0.email', 'ada@example.com'));
        // Upper or lower case finds the same people, on every database engine.
        $this->get('/subscribers?search=LOVELACE')->assertInertia(fn (Assert $page) => $page->has('subscribers.data', 1)->where('subscribers.data.0.email', 'ada@example.com'));
        $this->get('/subscribers?search=GRACE@')->assertInertia(fn (Assert $page) => $page->has('subscribers.data', 1));
        $this->get("/subscribers?tag={$tag->id}")->assertInertia(fn (Assert $page) => $page->has('subscribers.data', 1));
    }

    public function test_can_soft_delete_subscriber(): void
    {
        $subscriber = Subscriber::factory()->create();

        $this->delete("/subscribers/{$subscriber->id}")->assertRedirect('/subscribers');

        $this->assertSoftDeleted('subscribers', ['id' => $subscriber->id]);
    }

    public function test_bulk_actions_tag_and_delete(): void
    {
        $tag = Tag::factory()->create();
        $subscribers = Subscriber::factory()->count(3)->create();

        $this->post('/subscribers/bulk', ['action' => 'tag', 'ids' => $subscribers->modelKeys(), 'tag_id' => $tag->id])->assertSessionHasNoErrors();
        $this->assertSame(3, $tag->subscribers()->count());

        $this->post('/subscribers/bulk', ['action' => 'delete', 'ids' => $subscribers->take(2)->modelKeys()])->assertSessionHasNoErrors();
        $this->assertSame(1, Subscriber::query()->count());
    }

    public function test_export_streams_the_filtered_list_and_neutralises_formulas(): void
    {
        Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com', 'name' => '=HYPERLINK("https://evil.test")']);
        Subscriber::factory()->pending()->create(['email' => 'grace@example.com']);

        $response = $this->get('/subscribers/export?status=confirmed')->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('ada@example.com', $csv);
        $this->assertStringNotContainsString('grace@example.com', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertSame(1, Activity::query()->where('event', 'subscribers.exported')->count());
    }

    public function test_import_adds_new_people_and_never_resubscribes(): void
    {
        $unsubscribed = Subscriber::factory()->unsubscribed()->create(['email' => 'left@example.com']);
        $bounced = Subscriber::factory()->bounced()->create(['email' => 'bounced@example.com']);
        Subscriber::factory()->create(['email' => 'gone@example.com'])->delete();

        $csv = "Email;Nome;Tags\nnew@example.com;New Person;news, vip\nLEFT@example.com;Left;news\nbounced@example.com;Bounced;\ngone@example.com;Gone;\nnot-an-email;Nobody;\n";

        $this->post('/subscribers/import', ['file' => UploadedFile::fake()->createWithContent('people.csv', $csv)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $new = Subscriber::query()->where('email', 'new@example.com')->firstOrFail();
        $this->assertSame(SubscriberStatus::Confirmed, $new->status);
        $this->assertEqualsCanonicalizing(['news', 'vip'], $new->tags->pluck('name')->all());

        $this->assertSame(SubscriberStatus::Unsubscribed, $unsubscribed->fresh()->status);
        $this->assertSame(SubscriberStatus::Bounced, $bounced->fresh()->status);
        $this->assertTrue(Subscriber::withTrashed()->where('email', 'gone@example.com')->firstOrFail()->trashed());
        $this->assertDatabaseMissing('subscribers', ['email' => 'not-an-email']);
    }

    public function test_import_needs_an_email_column(): void
    {
        $this->post('/subscribers/import', ['file' => UploadedFile::fake()->createWithContent('people.csv', "name\nAda\n")])
            ->assertSessionHasErrors('file');
    }

    public function test_editors_cannot_reach_subscribers(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->get('/subscribers')->assertForbidden();
        $this->post('/subscribers', ['email' => 'x@example.com', 'status' => 'pending'])->assertForbidden();
        $this->get('/subscribers/export')->assertForbidden();
    }
}
