<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Enums\SubscriberStatus;
use App\Jobs\SendNewsletterEmail;
use App\Models\Campaign;
use App\Models\CustomField;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Services\SubscriberPrivacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What version 3 adds to the API, and how the API of version 2 keeps answering next to it.
 */
class ApiV1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create(), ['api']);
    }

    public function test_the_addresses_of_version_2_keep_answering_and_point_at_their_successor(): void
    {
        Tag::factory()->create(['name' => 'News']);

        $old = $this->getJson('/api/tags')->assertOk()->assertHeader('Deprecation', 'true');
        $this->assertStringContainsString('/api/v1/tags>; rel="successor-version"', (string) $old->headers->get('Link'));

        $new = $this->getJson('/api/v1/tags')->assertOk()->assertHeaderMissing('Deprecation');
        $this->assertSame($old->json(), $new->json());
        $this->assertNotNull($new->headers->get('X-RateLimit-Remaining'));
    }

    public function test_errors_are_problem_details_that_still_read_like_before(): void
    {
        $missing = $this->getJson('/api/v1/tags/018f0000-0000-7000-8000-000000000000')->assertNotFound()->assertHeader('Content-Type', 'application/problem+json');
        $this->assertSame(['about:blank', 'Not Found', 404], [$missing->json('type'), $missing->json('title'), $missing->json('status')]);

        $invalid = $this->postJson('/api/v1/tags', [])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame([422, $invalid->json('detail')], [$invalid->json('status'), $invalid->json('message')]);

        Sanctum::actingAs(User::factory()->editor()->create(), ['api']);
        $this->getJson('/api/v1/segments')->assertForbidden()->assertJsonPath('title', 'Forbidden');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/tags', ['Authorization' => 'Bearer nonsense'])->assertUnauthorized()->assertJsonPath('status', 401);
    }

    public function test_requests_are_limited_per_token(): void
    {
        config(['newsletter.api.rate_limit' => 2]);

        $this->getJson('/api/v1/tags')->assertOk()->assertHeader('X-RateLimit-Limit', '2');
        $this->getJson('/api/v1/tags')->assertOk();
        $this->getJson('/api/v1/tags')->assertStatus(429)->assertJsonPath('status', 429);
    }

    public function test_custom_fields_are_managed_and_their_key_and_type_never_change(): void
    {
        $created = $this->postJson('/api/v1/fields', ['label' => 'Città di residenza', 'type' => 'text'])->assertCreated();
        $this->assertSame(['citta_di_residenza', '{{field.citta_di_residenza}}'], [$created->json('data.key'), $created->json('data.merge_tag')]);

        $plan = $this->postJson('/api/v1/fields', ['label' => 'Plan', 'key' => 'plan', 'type' => 'choice', 'options' => ['Free', 'Pro']])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/fields', ['label' => 'Plan again', 'key' => 'plan', 'type' => 'text'])->assertStatus(422)->assertJsonValidationErrors('key');
        $this->postJson('/api/v1/fields', ['label' => 'Size', 'type' => 'choice'])->assertStatus(422)->assertJsonValidationErrors('options');

        $this->putJson("/api/v1/fields/{$plan}", ['label' => 'Subscription plan', 'type' => 'text', 'key' => 'other', 'options' => ['Team']])->assertOk()
            ->assertJsonPath('data.label', 'Subscription plan')->assertJsonPath('data.key', 'plan')->assertJsonPath('data.type', 'choice')->assertJsonPath('data.options', ['Free', 'Pro', 'Team']);

        $this->getJson('/api/v1/fields')->assertOk()->assertJsonCount(2, 'data');
        $this->deleteJson("/api/v1/fields/{$plan}")->assertNoContent();
        $this->assertSame(['citta_di_residenza'], CustomField::query()->pluck('key')->all());
    }

    public function test_subscribers_carry_their_fields_language_and_tracking_choice(): void
    {
        CustomField::create(['key' => 'city', 'label' => 'City', 'type' => 'text', 'position' => 1]);
        CustomField::create(['key' => 'age', 'label' => 'Age', 'type' => 'number', 'position' => 2]);

        $id = $this->postJson('/api/v1/subscribers', ['email' => 'ada@example.com', 'status' => 'confirmed', 'locale' => 'it', 'do_not_track' => true, 'fields' => ['city' => 'Milano', 'age' => 36]])
            ->assertCreated()->assertJsonPath('data.fields', ['city' => 'Milano', 'age' => 36])->assertJsonPath('data.locale', 'it')->assertJsonPath('data.do_not_track', true)->json('data.id');

        $this->putJson("/api/v1/subscribers/{$id}", ['fields' => ['age' => 'old']])->assertStatus(422)->assertJsonValidationErrors('fields.age');
        $this->putJson("/api/v1/subscribers/{$id}", ['fields' => ['shoe_size' => 42]])->assertStatus(422)->assertJsonValidationErrors('fields.shoe_size');
        $this->putJson("/api/v1/subscribers/{$id}", ['fields' => ['city' => '']])->assertOk()->assertJsonPath('data.fields', ['age' => 36]);
    }

    public function test_a_person_can_be_handed_their_data_and_erased(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com']);

        $this->getJson("/api/v1/subscribers/{$subscriber->id}/personal-data")->assertOk()->assertJsonPath('subscriber.email', 'ada@example.com');

        $this->postJson("/api/v1/subscribers/{$subscriber->id}/erase", ['email' => 'someone@else.test'])->assertStatus(422);
        $this->assertNull($subscriber->refresh()->erased_at);

        $this->postJson("/api/v1/subscribers/{$subscriber->id}/erase", ['email' => 'ADA@example.com'])->assertNoContent();
        $this->assertNotNull(Subscriber::withTrashed()->find($subscriber->id)->erased_at);
        $this->assertTrue(app(SubscriberPrivacy::class)->isSuppressed('ada@example.com'));
    }

    public function test_segments_are_written_previewed_and_protected_while_in_use(): void
    {
        $vip = Tag::factory()->create(['name' => 'VIP']);
        Subscriber::factory()->confirmed()->create()->tags()->attach($vip);
        Subscriber::factory()->pending()->create()->tags()->attach($vip);
        Subscriber::factory()->confirmed()->create();
        $rules = ['match' => 'all', 'rules' => [['field' => 'tag', 'operator' => 'has', 'value' => $vip->id]]];

        $this->getJson('/api/v1/segments/fields')->assertOk()->assertJsonPath('operators.tag', ['has', 'has_not']);
        $this->postJson('/api/v1/segments/preview', ['rules' => $rules])->assertOk()->assertExactJson(['matching' => 2, 'confirmed' => 1]);
        $this->postJson('/api/v1/segments/preview', ['rules' => ['match' => 'all', 'rules' => [['field' => 'password', 'operator' => 'is', 'value' => 'x']]]])->assertStatus(422)->assertJsonValidationErrors('rules');

        $id = $this->postJson('/api/v1/segments', ['name' => 'VIPs', 'rules' => $rules])->assertCreated()->assertJsonPath('data.subscribers_count', 2)->json('data.id');
        $this->postJson('/api/v1/segments', ['name' => 'VIPs', 'rules' => $rules])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->putJson("/api/v1/segments/{$id}", ['description' => 'Best customers'])->assertOk()->assertJsonPath('data.description', 'Best customers')->assertJsonPath('data.rules.rules.0.value', $vip->id);

        Message::factory()->ready()->create(['segment_id' => $id]);
        $this->deleteJson("/api/v1/segments/{$id}")->assertStatus(409);
        Message::query()->update(['status' => MessageStatus::Draft]);
        $this->deleteJson("/api/v1/segments/{$id}")->assertNoContent();
        $this->assertSame(0, Segment::query()->count());
    }

    public function test_the_suppression_list_answers_about_an_address_without_giving_addresses_away(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com']);

        $this->getJson('/api/v1/suppression?email=ada@example.com')->assertOk()->assertExactJson(['suppressed' => false, 'total' => 0]);
        $this->postJson('/api/v1/suppression', ['email' => 'Ada@Example.com', 'reason' => 'complaint'])->assertCreated();

        $this->getJson('/api/v1/suppression?email=ada@example.com')->assertOk()->assertExactJson(['suppressed' => true, 'total' => 1]);
        $this->assertSame(SubscriberStatus::Unsubscribed, $subscriber->refresh()->status);
        $this->getJson('/api/v1/suppression')->assertStatus(422);
    }

    public function test_a_message_gives_its_report_checklist_and_versions_and_can_be_paused_and_resumed(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $campaign = Campaign::factory()->create();
        $message = Message::factory()->withTemplate()->create(['campaign_id' => $campaign->id, 'subject' => 'First', 'status' => MessageStatus::Draft]);
        $message->recordDraftVersion(null, leavingDraft: true);
        $base = "/api/v1/campaigns/{$campaign->id}/messages/{$message->id}";

        $this->getJson("{$base}/checklist")->assertOk()->assertJsonPath('blocked', true)->assertJsonCount(10, 'items');

        $message->update(['subject' => 'Second']);
        $message->recordVersion(fold: false);
        $this->getJson("{$base}/versions")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.content.subject', 'Second');
        $this->postJson("{$base}/versions/1/restore")->assertOk()->assertJsonPath('restored', 1);
        $this->assertSame('First', $message->refresh()->subject);
        $this->postJson("{$base}/versions/99/restore")->assertNotFound();

        $message->update(['status' => MessageStatus::Sending]);
        MessageSend::factory()->sent()->create(['message_id' => $message->id, 'opens_count' => 1]);
        MessageSend::factory()->create(['message_id' => $message->id]);

        $this->getJson("{$base}/report")->assertOk()->assertJsonPath('summary.sent', 1)->assertJsonPath('summary.pending', 1)->assertJsonPath('summary.open_rate', 100);
        $this->postJson("{$base}/versions/1/restore")->assertForbidden();
        $this->postJson("{$base}/resume")->assertStatus(409);
        $this->postJson("{$base}/pause")->assertOk()->assertExactJson(['status' => 'paused', 'pending' => 1]);
        $this->postJson("{$base}/resume")->assertOk()->assertJsonPath('status', 'sending');
        Queue::assertPushed(SendNewsletterEmail::class, 1);

        $other = Campaign::factory()->create();
        $this->getJson("/api/v1/campaigns/{$other->id}/messages/{$message->id}/report")->assertNotFound();
    }

    public function test_the_overview_report_is_the_one_the_interface_shows(): void
    {
        $message = Message::factory()->sent()->create(['sent_at' => now()->subDay()]);
        MessageSend::factory()->count(2)->create(['message_id' => $message->id, 'sent_at' => now()->subDay(), 'opens_count' => 1]);

        $this->getJson('/api/v1/reports/overview?days=7')->assertOk()->assertJsonPath('period.days', 7)->assertJsonPath('kpis.emails_sent.value', 2)->assertJsonPath('kpis.open_rate.value', 100);
        $this->getJson('/api/v1/reports/overview?days=12')->assertStatus(422);

        Sanctum::actingAs(User::factory()->editor()->create(), ['api']);
        $this->getJson('/api/v1/reports/overview')->assertForbidden();
    }

    public function test_a_message_takes_what_version_3_added_and_blocks_become_its_html(): void
    {
        $campaign = Campaign::factory()->create();
        $template = Template::factory()->create();
        $segment = Segment::query()->create(['name' => 'Everybody', 'rules' => ['match' => 'all', 'rules' => []]]);
        $base = ['template_id' => $template->id, 'subject' => 'News', 'status' => 'draft'];

        $created = $this->postJson("/api/v1/campaigns/{$campaign->id}/messages", $base + [
            'blocks' => [['type' => 'heading', 'text' => 'Hello'], ['type' => 'button', 'label' => 'Go', 'href' => 'https://example.com']],
            'preheader' => 'In short',
            'segment_id' => $segment->id,
            'ab_test' => ['enabled' => true, 'variants' => [['subject' => 'Other news']], 'sample_percent' => 25, 'hours' => 6],
        ])->assertCreated();

        $this->assertStringContainsString('Hello</h2>', $created->json('data.html_content'));
        $this->assertSame(['In short', $segment->id, 25, 'B', false], [$created->json('data.preheader'), $created->json('data.segment_id'), $created->json('data.ab_test.sample_percent'), $created->json('data.ab_test.variants.0.key'), $created->json('data.is_automated')]);
        $this->assertCount(2, $created->json('data.blocks'));
        $address = "/api/v1/campaigns/{$campaign->id}/messages/{$created->json('data.id')}";

        $this->putJson($address, ['html_content' => '<p>As text</p>', 'ab_test' => null])->assertOk()->assertJsonPath('data.blocks', null)->assertJsonPath('data.ab_test', null)->assertJsonPath('data.html_content', '<p>As text</p>');
        $this->putJson($address, ['blocks' => [['type' => 'button', 'label' => 'Go', 'href' => 'javascript:x']]])->assertStatus(422);
        $this->putJson($address, ['status' => 'sent'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson("/api/v1/campaigns/{$campaign->id}/messages", $base)->assertStatus(422)->assertJsonValidationErrors('html_content');

        // What version 2 sent still works, at both addresses.
        $this->postJson("/api/campaigns/{$campaign->id}/messages", $base + ['html_content' => '<p>Old client</p>'])->assertCreated()->assertJsonPath('data.blocks', null);
    }

    public function test_automations_are_written_switched_on_and_protected_while_they_run(): void
    {
        $message = Message::factory()->withTemplate()->create(['subject' => 'Welcome']);
        $payload = ['name' => 'Welcome', 'trigger' => 'subscribed', 'steps' => [['type' => 'send', 'message_id' => $message->id], ['type' => 'wait', 'amount' => 2, 'unit' => 'days'], ['type' => 'tag', 'tag_id' => Tag::factory()->create()->id]]];

        $this->postJson('/api/v1/automations', ['steps' => [['type' => 'wait', 'amount' => 1]]] + $payload)->assertStatus(422)->assertJsonValidationErrors('steps');
        $id = $this->postJson('/api/v1/automations', $payload)->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.people.entered', 0)->json('data.id');
        $this->assertTrue($message->refresh()->is_automated);
        $this->putJson("/api/v1/campaigns/{$message->campaign_id}/messages/{$message->id}", ['status' => 'ready'])->assertStatus(422);

        Message::query()->whereKey($message->id)->update(['subject' => ' ']);
        $this->postJson("/api/v1/automations/{$id}/activate")->assertStatus(409);
        Message::query()->whereKey($message->id)->update(['subject' => 'Welcome']);
        $this->postJson("/api/v1/automations/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');

        Subscriber::factory()->confirmed()->create(['confirmed_at' => now()]);
        Queue::fake([SendNewsletterEmail::class]);
        $this->artisan('newsletter:run-automations');
        $this->getJson("/api/v1/automations/{$id}")->assertOk()->assertJsonPath('data.people', ['entered' => 1, 'inside' => 1, 'finished' => 0, 'left' => 0]);

        $this->putJson("/api/v1/automations/{$id}", ['name' => 'Renamed'] + $payload)->assertStatus(409);
        $this->deleteJson("/api/v1/automations/{$id}")->assertStatus(409);
        $this->postJson("/api/v1/automations/{$id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->putJson("/api/v1/automations/{$id}", ['name' => 'Renamed'] + $payload)->assertOk()->assertJsonPath('data.name', 'Renamed');
        $this->getJson('/api/v1/automations')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/automations/{$id}")->assertNoContent();
        $this->assertFalse($message->refresh()->is_automated);
        $this->getJson('/api/automations')->assertNotFound();

        Sanctum::actingAs(User::factory()->editor()->create(), ['api']);
        $this->getJson('/api/v1/automations')->assertForbidden();
        $this->postJson('/api/v1/automations', $payload)->assertForbidden();
    }
}
