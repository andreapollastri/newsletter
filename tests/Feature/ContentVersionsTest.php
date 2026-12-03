<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Models\Activity;
use App\Models\Campaign;
use App\Models\ContentVersion;
use App\Models\Message;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Version history of draft messages and of templates.
 */
class ContentVersionsTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;

    private Campaign $campaign;

    private Template $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = User::factory()->create(['name' => 'Ada']);
        $this->campaign = Campaign::factory()->create(['user_id' => $this->ada->id]);
        $this->template = Template::factory()->create(['name' => 'Plain', 'html_content' => '<html><body>{{body}}</body></html>']);
        $this->actingAs($this->ada);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return [
            'campaign_id' => $this->campaign->id,
            'template_id' => $this->template->id,
            'subject' => 'First subject',
            'html_content' => '<p>First body</p>',
            'status' => 'draft',
            'tag_ids' => [],
            'excluded_tag_ids' => [],
            ...$overrides,
        ];
    }

    private function draft(array $overrides = []): Message
    {
        $known = Message::query()->pluck('id');

        $this->post('/messages', $this->form($overrides))->assertSessionHasNoErrors();

        return Message::query()->whereNotIn('id', $known)->sole();
    }

    public function test_writing_a_message_starts_its_history(): void
    {
        $message = $this->draft();

        $version = $message->versions()->sole();
        $this->assertSame(1, $version->number);
        $this->assertSame('Ada', $version->author_label);
        $this->assertSame($this->ada->id, $version->user_id);
        $this->assertSame('First subject', $version->snapshot['subject']);
        $this->assertSame('<p>First body</p>', $version->snapshot['html_content']);
        $this->assertSame($this->template->id, $version->snapshot['template_id']);
        $this->assertFalse($version->is_sent);
    }

    public function test_quick_saves_by_one_person_fold_into_one_version_and_later_ones_add_another(): void
    {
        $message = $this->draft();

        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Second subject']));
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Third subject']));
        $this->assertSame(1, $message->versions()->count());
        $this->assertSame('Third subject', $message->latestVersion()->snapshot['subject']);

        // Saving again without changing anything adds nothing, however late.
        $this->travel(30)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Third subject']));
        $this->assertSame(1, $message->versions()->count());

        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Fourth subject']));
        $this->assertSame([2, 1], $message->versions()->pluck('number')->all());
        $this->assertSame('Third subject', $message->version(1)->snapshot['subject']);

        // Somebody else's save is never folded into mine.
        $this->actingAs(User::factory()->create(['name' => 'Grace']));
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Fifth subject']));
        $this->assertSame(['Grace', 'Ada', 'Ada'], $message->versions()->pluck('author_label')->all());
    }

    public function test_a_named_version_is_kept_apart_from_the_saves_that_follow(): void
    {
        $message = $this->draft();

        $this->put("/messages/{$message->id}/versions/1", ['name' => '  Approved by legal  '])->assertSessionHasNoErrors();
        $this->assertSame('Approved by legal', $message->version(1)->name);

        $this->put("/messages/{$message->id}", $this->form(['subject' => 'After approval']));
        $this->assertSame(2, $message->versions()->count());
        $this->assertSame('First subject', $message->version(1)->snapshot['subject']);

        $this->put("/messages/{$message->id}/versions/1", ['name' => ''])->assertSessionHasNoErrors();
        $this->assertNull($message->version(1)->name);
        $this->put("/messages/{$message->id}/versions/9", ['name' => 'x'])->assertNotFound();
    }

    public function test_changing_who_receives_the_message_is_a_change_too(): void
    {
        $customers = Tag::factory()->create(['name' => 'Customers']);
        $partners = Tag::factory()->create(['name' => 'Partners']);
        $message = $this->draft();
        $this->travel(11)->minutes();

        $this->put("/messages/{$message->id}", $this->form(['tag_ids' => [$customers->id], 'excluded_tag_ids' => [$partners->id]]));

        $this->assertSame(2, $message->versions()->count());
        $this->assertSame([$customers->id], $message->latestVersion()->snapshot['tag_ids']);
        $this->assertSame([$partners->id], $message->latestVersion()->snapshot['excluded_tag_ids']);
    }

    public function test_the_history_lists_versions_with_names_people_know(): void
    {
        $customers = Tag::factory()->create(['name' => 'Customers']);
        $message = $this->draft(['tag_ids' => [$customers->id]]);
        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Second subject', 'tag_ids' => []]));

        $history = $this->getJson("/messages/{$message->id}/versions")->assertOk()->json();

        $this->assertTrue($history['canRestore']);
        $this->assertSame([2, 1], array_column($history['versions'], 'number'));
        $this->assertSame('Second subject', $history['current']['subject']);
        $this->assertSame([], $history['current']['tags']);
        $this->assertSame('Plain', $history['versions'][1]['content']['template']);
        $this->assertSame(['Customers'], $history['versions'][1]['content']['tags']);
        $this->assertSame('Ada', $history['versions'][1]['author']);
        $this->assertNotNull($history['versions'][1]['saved_at']);
    }

    public function test_a_message_written_without_history_gets_a_first_version_when_the_history_is_opened(): void
    {
        $message = Message::factory()->create(['campaign_id' => $this->campaign->id, 'subject' => 'Seeded']);
        $this->assertSame(0, $message->versions()->count());

        $history = $this->getJson("/messages/{$message->id}/versions")->assertOk()->json();

        $this->assertCount(1, $history['versions']);
        $this->assertNull($history['versions'][0]['author']);
        $this->assertSame('Seeded', $history['versions'][0]['content']['subject']);
    }

    public function test_bringing_a_version_back_restores_content_and_audience_and_overwrites_nothing(): void
    {
        $customers = Tag::factory()->create();
        $message = $this->draft(['tag_ids' => [$customers->id]]);
        $this->travel(11)->minutes();
        $other = Template::factory()->create();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Rewritten', 'html_content' => '<p>Rewritten body</p>', 'template_id' => $other->id]));

        $this->post("/messages/{$message->id}/versions/1/restore")->assertSessionHas('success');

        $message->refresh();
        $this->assertSame('First subject', $message->subject);
        $this->assertSame('<p>First body</p>', $message->html_content);
        $this->assertSame($this->template->id, $message->template_id);
        $this->assertSame([$customers->id], $message->tags()->pluck('tags.id')->all());
        $this->assertSame(MessageStatus::Draft, $message->status);

        $this->assertSame([3, 2, 1], $message->versions()->pluck('number')->all());
        $this->assertSame(1, $message->version(3)->restored_from);
        $this->assertSame('Rewritten', $message->version(2)->snapshot['subject']);
        $this->assertSame('First subject', $message->version(1)->snapshot['subject']);

        $entry = Activity::query()->where('event', 'messages.version-restored')->sole();
        $this->assertEquals(['version' => 1, 'new_version' => 3], $entry->properties->all());
        $this->assertSame((string) $message->id, (string) $entry->subject_id);

        // The save after a restore is a version of its own: the restored one stays as it was.
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'After the restore', 'tag_ids' => [$customers->id]]));
        $this->assertSame(4, $message->versions()->count());
    }

    public function test_unsaved_state_is_kept_before_a_restore(): void
    {
        $message = $this->draft();
        // Changed by something that records no version (a seeder, a console command).
        $message->update(['subject' => 'Changed behind the scenes']);

        $this->post("/messages/{$message->id}/versions/1/restore");

        $this->assertSame(['First subject', 'Changed behind the scenes', 'First subject'], $message->versions()->pluck('snapshot')->pluck('subject')->all());
    }

    public function test_tags_and_templates_deleted_since_are_left_out_of_a_restore(): void
    {
        $gone = Tag::factory()->create();
        $kept = Tag::factory()->create();
        $oldTemplate = Template::factory()->create();
        $message = $this->draft(['tag_ids' => [$gone->id, $kept->id], 'template_id' => $oldTemplate->id]);
        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Second']));
        $gone->delete();
        $oldTemplate->delete();

        $history = $this->getJson("/messages/{$message->id}/versions")->json();
        $this->assertSame('deleted template', $history['versions'][1]['content']['template']);
        $this->assertContains('deleted tag', $history['versions'][1]['content']['tags']);

        $this->post("/messages/{$message->id}/versions/1/restore")->assertSessionHas('success');

        $message->refresh();
        $this->assertSame('First subject', $message->subject);
        $this->assertSame($this->template->id, $message->template_id, 'the current template stays when the old one is gone');
        $this->assertSame([$kept->id], $message->tags()->pluck('tags.id')->all());
    }

    public function test_the_history_freezes_when_the_message_leaves_draft_and_marks_what_was_sent(): void
    {
        $message = $this->draft();
        $this->travel(11)->minutes();

        // The state it leaves draft with is recorded.
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Final subject', 'status' => 'ready']));
        $this->assertSame('Final subject', $message->latestVersion()->snapshot['subject']);
        $this->assertSame(2, $message->versions()->count());

        // While it is ready, saves are not versions and nothing can be brought back.
        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Edited while ready', 'status' => 'ready']));
        $this->assertSame(2, $message->versions()->count());
        $this->post("/messages/{$message->id}/versions/1/restore")->assertStatus(422);
        $this->assertFalse($this->getJson("/messages/{$message->id}/versions")->json('canRestore'));
        $this->assertSame('Edited while ready', $message->fresh()->subject);

        // What goes out is what the history marks as sent, even if it was edited while ready.
        $message->refresh()->update(['status' => MessageStatus::Sending]);
        $sent = $message->versions()->where('is_sent', true)->sole();
        $this->assertSame(3, $sent->number);
        $this->assertSame('Edited while ready', $sent->snapshot['subject']);

        $message->update(['status' => MessageStatus::Sent, 'sent_at' => now()]);
        $this->assertSame(1, $message->versions()->where('is_sent', true)->count());

        // The history of what went out can still be read, and nothing in it can be brought back.
        $history = $this->getJson("/messages/{$message->id}/versions")->assertOk()->json();
        $this->assertFalse($history['canRestore']);
        $this->assertTrue($history['versions'][0]['is_sent']);
        $this->post("/messages/{$message->id}/versions/1/restore")->assertStatus(422);
    }

    public function test_back_in_draft_versioning_resumes(): void
    {
        $message = $this->draft(['status' => 'ready']);
        $this->assertSame(1, $message->versions()->count());

        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Back to work', 'status' => 'draft']));
        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'More work', 'status' => 'draft']));

        $this->assertSame(['More work', 'Back to work', 'First subject'], $message->versions()->pluck('snapshot')->pluck('subject')->all());
    }

    public function test_a_new_message_can_start_from_any_version(): void
    {
        $customers = Tag::factory()->create();
        $message = $this->draft(['tag_ids' => [$customers->id]]);
        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['subject' => 'Second', 'html_content' => '<p>Second body</p>']));

        $this->post("/messages/{$message->id}/versions/1/duplicate")->assertRedirect();

        $copy = Message::query()->where('id', '!=', $message->id)->sole();
        $this->assertSame('First subject (Copy)', $copy->subject);
        $this->assertSame('<p>First body</p>', $copy->html_content);
        $this->assertSame(MessageStatus::Draft, $copy->status);
        $this->assertSame([$customers->id], $copy->tags()->pluck('tags.id')->all());
        $this->assertSame(1, $copy->versions()->count());
        $this->assertSame('Second', $message->fresh()->subject);

        $this->post("/templates/{$this->template->id}/versions/1/duplicate")->assertNotFound();
    }

    public function test_a_version_can_be_seen_as_an_email_in_a_sandbox(): void
    {
        $message = $this->draft();
        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $this->form(['html_content' => '<p>Second body</p>']));

        $response = $this->get("/messages/{$message->id}/versions/1/preview")->assertOk();

        $response->assertSee('<p>First body</p>', false)->assertDontSee('Second body');
        $this->assertStringStartsWith('sandbox;', (string) $response->headers->get('Content-Security-Policy'));
        $this->get("/messages/{$message->id}/versions/2/preview")->assertSee('<p>Second body</p>', false);
        $this->get("/messages/{$message->id}/versions/7/preview")->assertNotFound();
    }

    public function test_only_people_who_may_edit_the_message_see_its_history(): void
    {
        $message = $this->draft();
        $analyst = User::factory()->create();
        $analyst->assignSingleRole(Permissions::ANALYST);

        $this->actingAs($analyst);
        $this->get("/messages/{$message->id}")->assertOk();
        $this->getJson("/messages/{$message->id}/versions")->assertForbidden();
        $this->get("/messages/{$message->id}/versions/1/preview")->assertForbidden();
        $this->post("/messages/{$message->id}/versions/1/restore")->assertForbidden();
        $this->put("/messages/{$message->id}/versions/1", ['name' => 'Mine now'])->assertForbidden();
        $this->getJson("/templates/{$this->template->id}/versions")->assertForbidden();
    }

    public function test_deleting_a_message_deletes_its_history(): void
    {
        $message = $this->draft();
        $other = $this->draft(['subject' => 'Another']);

        $this->delete("/messages/{$message->id}");

        $this->assertSame([$other->id], ContentVersion::query()->where('subject_type', 'message')->pluck('subject_id')->all());
    }

    public function test_messages_written_through_the_api_have_a_history_too(): void
    {
        Sanctum::actingAs($this->ada, ['api']);

        $id = $this->postJson("/api/campaigns/{$this->campaign->id}/messages", [
            'template_id' => $this->template->id,
            'subject' => 'From the API',
            'html_content' => '<p>API body</p>',
            'status' => 'draft',
        ])->assertCreated()->json('data.id');

        $message = Message::query()->findOrFail($id);
        $this->assertSame('Ada', $message->versions()->sole()->author_label);

        $this->travel(11)->minutes();
        $this->putJson("/api/campaigns/{$this->campaign->id}/messages/{$id}", ['subject' => 'Changed through the API'])->assertOk();

        $this->assertSame(['Changed through the API', 'From the API'], $message->versions()->pluck('snapshot')->pluck('subject')->all());
    }

    public function test_templates_keep_every_saved_state(): void
    {
        $this->assertSame(1, $this->template->versions()->count(), 'creating a template is its first version');

        $this->travel(11)->minutes();
        $this->put("/templates/{$this->template->id}", ['name' => 'Plain', 'html_content' => '<html><body><h1>{{name}}</h1>{{body}}</body></html>'])->assertSessionHasNoErrors();
        $this->travel(11)->minutes();
        $this->put("/templates/{$this->template->id}", ['name' => 'Plain, renamed', 'html_content' => '<html><body>{{body}}{{unsubscribe_url}}</body></html>']);

        $history = $this->getJson("/templates/{$this->template->id}/versions")->assertOk()->json();
        $this->assertSame([3, 2, 1], array_column($history['versions'], 'number'));
        $this->assertTrue($history['canRestore']);
        $this->assertSame('Plain', $history['versions'][1]['content']['name']);
        $this->assertArrayNotHasKey('subject', $history['versions'][1]['content']);

        $this->get("/templates/{$this->template->id}/versions/2/preview")->assertOk()->assertSee('<h1>Ada</h1>', false);

        $this->post("/templates/{$this->template->id}/versions/2/restore")->assertSessionHas('success');

        $template = $this->template->fresh();
        $this->assertSame('<html><body><h1>{{name}}</h1>{{body}}</body></html>', $template->html_content);
        $this->assertSame(['name', 'body'], $template->placeholders);
        $this->assertSame('Plain, renamed', $template->name, 'a restore brings back the content, not the name');
        $this->assertSame(2, $template->version(4)->restored_from);
        $this->assertSame(1, Activity::query()->where('event', 'templates.version-restored')->count());
    }

    public function test_old_unnamed_versions_of_sent_messages_are_pruned(): void
    {
        $sent = $this->draft(['subject' => 'Sent one']);
        foreach (['Second', 'Third', 'Fourth'] as $subject) {
            $this->travel(11)->minutes();
            $this->put("/messages/{$sent->id}", $this->form(['subject' => $subject]));
        }
        $this->put("/messages/{$sent->id}/versions/2", ['name' => 'Keep me']);
        $sent->refresh()->update(['status' => MessageStatus::Sent, 'sent_at' => now()]);

        $draft = $this->draft(['subject' => 'Still a draft']);
        $this->travel(11)->minutes();
        $this->put("/messages/{$draft->id}", $this->form(['subject' => 'Still a draft, edited']));

        $recent = $this->draft(['subject' => 'Sent recently']);
        $this->travel(11)->minutes();
        $this->put("/messages/{$recent->id}", $this->form(['subject' => 'Sent recently, edited']));

        $this->travel(80)->days();
        $recent->refresh()->update(['status' => MessageStatus::Sent, 'sent_at' => now()]);
        $this->travel(20)->days();

        $this->artisan('newsletter:prune-versions')->assertSuccessful();

        $this->assertSame([4, 2], $sent->versions()->pluck('number')->all(), 'the sent version and the named one stay');
        $this->assertSame(2, $draft->versions()->count());
        $this->assertSame(2, $recent->versions()->count());
        $this->assertSame(1, $this->template->versions()->count());

        $this->artisan('newsletter:prune-versions', ['--days' => 10])->assertSuccessful();
        $this->assertSame(1, $recent->versions()->count());
    }
}
