<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Models\Bounce;
use App\Models\Campaign;
use App\Models\CustomField;
use App\Models\Message;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Services\MessageDispatchService;
use App\Support\Permissions;
use App\Support\SegmentRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Segments: groups of subscribers described by rules.
 */
class SegmentsTest extends TestCase
{
    use RefreshDatabase;

    private Tag $customers;

    private Message $digest;

    /**
     * Five people who differ in everything a rule can look at.
     */
    private function audience(): void
    {
        $this->travelTo('2026-12-03 12:00:00');

        CustomField::query()->create(['key' => 'city', 'label' => 'City', 'type' => 'text']);
        CustomField::query()->create(['key' => 'age', 'label' => 'Age', 'type' => 'number']);
        CustomField::query()->create(['key' => 'renewal', 'label' => 'Renewal', 'type' => 'date']);
        CustomField::query()->create(['key' => 'vip', 'label' => 'VIP', 'type' => 'boolean']);
        CustomField::query()->create(['key' => 'plan', 'label' => 'Plan', 'type' => 'choice', 'options' => ['Free', 'Pro']]);
        CustomField::query()->create(['key' => 'topics', 'label' => 'Topics', 'type' => 'choices', 'options' => ['News', 'Offers']]);

        $this->customers = Tag::factory()->create(['name' => 'Customers']);
        $this->digest = Message::factory()->sent()->create(['subject' => 'Digest']);

        $ada = Subscriber::factory()->confirmed()->create(['email' => 'ada@acme.test', 'name' => 'Ada Lovelace', 'created_at' => '2026-01-10 10:00:00', 'confirmed_at' => '2026-01-10 10:05:00']);
        $ada->tags()->attach($this->customers);
        $ada->setFields(['city' => 'Milan', 'age' => 36, 'renewal' => '2026-12-01', 'vip' => true, 'plan' => 'Pro', 'topics' => ['News', 'Offers']]);
        $send = MessageSend::factory()->create(['message_id' => $this->digest->id, 'subscriber_id' => $ada->id, 'sent_at' => now()->subDays(5), 'opens_count' => 1, 'clicks_count' => 1]);
        MessageOpen::query()->create(['message_send_id' => $send->id, 'opened_at' => now()->subDays(4)]);
        MessageClick::query()->create(['message_send_id' => $send->id, 'url' => 'https://example.com', 'clicked_at' => now()->subDays(4)]);

        $grace = Subscriber::factory()->confirmed()->create(['email' => 'grace@acme.test', 'name' => 'Grace Hopper', 'created_at' => '2026-06-01 09:00:00', 'confirmed_at' => '2026-06-01 09:00:00']);
        $grace->setFields(['city' => 'New York', 'age' => 52, 'renewal' => '2026-03-15', 'vip' => false, 'plan' => 'Free', 'topics' => ['News']]);
        $send = MessageSend::factory()->create(['message_id' => $this->digest->id, 'subscriber_id' => $grace->id, 'sent_at' => now()->subDays(40), 'opens_count' => 1]);
        MessageOpen::query()->create(['message_send_id' => $send->id, 'opened_at' => now()->subDays(39)]);

        $linus = Subscriber::factory()->confirmed()->create(['email' => 'linus@other.test', 'name' => null, 'created_at' => '2026-11-28 08:00:00', 'confirmed_at' => '2026-11-28 08:00:00']);
        $linus->tags()->attach($this->customers);

        Subscriber::factory()->pending()->create(['email' => 'pending@acme.test', 'name' => 'Pat Pending', 'created_at' => '2026-12-02 08:00:00']);

        $bounced = Subscriber::factory()->bounced()->create(['email' => 'bounced@other.test', 'name' => 'Bo', 'created_at' => '2026-02-01 08:00:00', 'confirmed_at' => '2026-02-01 08:00:00']);
        Bounce::query()->create(['email' => 'bounced@other.test', 'type' => 'hard', 'detected_at' => now()]);
        $bounced->setFields(['city' => 'Milano Marittima']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>|list<mixed>, 1: list<string>}>
     */
    public static function rules(): array
    {
        $everyone = ['ada', 'bounced', 'grace', 'linus', 'pending'];

        return [
            'no rules' => [[], $everyone],
            'email ends with' => [['email', 'ends_with', '@ACME.test'], ['ada', 'grace', 'pending']],
            'email does not contain' => [['email', 'not_contains', 'acme'], ['bounced', 'linus']],
            'name is' => [['name', 'is', 'ada lovelace'], ['ada']],
            'name is empty' => [['name', 'is_empty', null], ['linus']],
            'name is not (also who has none)' => [['name', 'is_not', 'Bo'], ['ada', 'grace', 'linus', 'pending']],
            'status is' => [['status', 'is', 'confirmed'], ['ada', 'grace', 'linus']],
            'status is not' => [['status', 'is_not', 'confirmed'], ['bounced', 'pending']],
            'has tag' => [['tag', 'has', '@customers'], ['ada', 'linus']],
            'does not have tag' => [['tag', 'has_not', '@customers'], ['bounced', 'grace', 'pending']],
            'added before a day' => [['subscribed_at', 'before', '2026-02-01'], ['ada']],
            'added after a day' => [['subscribed_at', 'after', '2026-06-01'], ['linus', 'pending']],
            'added in the last days' => [['subscribed_at', 'in_last_days', 7], ['linus', 'pending']],
            'never confirmed' => [['confirmed_at', 'is_empty', null], ['pending']],
            'text field contains' => [['field:city', 'contains', 'milan'], ['ada', 'bounced']],
            'text field is' => [['field:city', 'is', 'milan'], ['ada']],
            'text field is not (also who has none)' => [['field:city', 'is_not', 'Milan'], ['bounced', 'grace', 'linus', 'pending']],
            'text field is empty' => [['field:city', 'is_empty', null], ['linus', 'pending']],
            'number greater than' => [['field:age', 'gt', 36], ['grace']],
            'number at least' => [['field:age', 'gte', 36], ['ada', 'grace']],
            'number is not (also who has none)' => [['field:age', 'neq', 36], ['bounced', 'grace', 'linus', 'pending']],
            'date before' => [['field:renewal', 'before', '2026-06-01'], ['grace']],
            'date in the last days' => [['field:renewal', 'in_last_days', 30], ['ada']],
            'yes' => [['field:vip', 'is_true', null], ['ada']],
            'no (also who was never asked)' => [['field:vip', 'is_false', null], ['bounced', 'grace', 'linus', 'pending']],
            'choice is' => [['field:plan', 'is', 'Pro'], ['ada']],
            'choice is not empty' => [['field:plan', 'is_not_empty', null], ['ada', 'grace']],
            'choices include' => [['field:topics', 'includes', 'Offers'], ['ada']],
            'choices do not include' => [['field:topics', 'excludes', 'Offers'], ['bounced', 'grace', 'linus', 'pending']],
            'opened recently' => [['opened', 'in_last_days', 30], ['ada']],
            'did not open recently' => [['opened', 'not_in_last_days', 30], ['bounced', 'grace', 'linus', 'pending']],
            'clicked recently' => [['clicked', 'in_last_days', 30], ['ada']],
            'received recently' => [['received', 'in_last_days', 60], ['ada', 'grace']],
            'received a message' => [['received_message', 'did', '@digest'], ['ada', 'grace']],
            'did not click in a message' => [['clicked_message', 'did_not', '@digest'], ['bounced', 'grace', 'linus', 'pending']],
            'opened a message' => [['opened_message', 'did', '@digest'], ['ada', 'grace']],
            'has bounced' => [['bounced', 'is_true', null], ['bounced']],
            'has not bounced' => [['bounced', 'is_false', null], ['ada', 'grace', 'linus', 'pending']],
            'consent through' => [['consent_source', 'is', 'admin'], []],
            'all of' => [['match' => 'all', 'rules' => [['status', 'is', 'confirmed'], ['tag', 'has', '@customers']]], ['ada', 'linus']],
            'any of' => [['match' => 'any', 'rules' => [['field:plan', 'is', 'Free'], ['name', 'is_empty', null]]], ['grace', 'linus']],
            'a group inside' => [['match' => 'all', 'rules' => [
                ['status', 'is', 'confirmed'],
                ['match' => 'any', 'rules' => [['field:age', 'gt', 50], ['tag', 'has', '@customers']]],
                ['email', 'ends_with', 'acme.test'],
            ]], ['ada', 'grace']],
        ];
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $rule
     * @param  list<string>  $expected
     */
    #[DataProvider('rules')]
    public function test_a_rule_finds_exactly_who_it_describes(array $rule, array $expected): void
    {
        $this->audience();

        $found = SegmentRules::apply(Subscriber::query(), SegmentRules::normalise($this->tree($rule)))->pluck('email')
            ->map(fn (string $email): string => strstr($email, '@', true))->sort()->values()->all();

        $this->assertSame($expected, $found);
    }

    /**
     * Turns the short form used by the data provider — `[field, operator, value]`, alone or inside
     * `['match' => …, 'rules' => […]]` — into a tree of rules.
     *
     * @param  array<string, mixed>|list<mixed>  $rule
     * @return array<string, mixed>
     */
    private function tree(array $rule): array
    {
        if ($rule === []) {
            return ['match' => 'all', 'rules' => []];
        }

        if (! array_key_exists('rules', $rule)) {
            return ['match' => 'all', 'rules' => [$this->condition($rule)]];
        }

        return ['match' => $rule['match'], 'rules' => array_map(
            fn (array $child): array => array_key_exists('rules', $child) ? $this->tree($child) : $this->condition($child),
            $rule['rules'],
        )];
    }

    /**
     * @param  list<mixed>  $rule
     * @return array{field: string, operator: string, value: mixed}
     */
    private function condition(array $rule): array
    {
        return ['field' => $rule[0], 'operator' => $rule[1], 'value' => match ($rule[2]) {
            '@customers' => $this->customers->id,
            '@digest' => $this->digest->id,
            default => $rule[2],
        }];
    }

    public function test_rules_that_make_no_sense_are_refused(): void
    {
        $this->actingAs(User::factory()->manager()->create());
        $tag = Tag::factory()->create();
        $save = fn (array $rules) => $this->post('/segments', ['name' => 'Test '.uniqid(), 'rules' => ['match' => 'all', 'rules' => $rules]]);

        $save([['field' => 'password', 'operator' => 'is', 'value' => 'x']])->assertSessionHasErrors('rules');
        $save([['field' => 'email', 'operator' => 'gt', 'value' => 'x']])->assertSessionHasErrors('rules');
        $save([['field' => 'email', 'operator' => 'contains', 'value' => '']])->assertSessionHasErrors('rules');
        $save([['field' => 'status', 'operator' => 'is', 'value' => 'deleted']])->assertSessionHasErrors('rules');
        $save([['field' => 'tag', 'operator' => 'has', 'value' => '00000000-0000-0000-0000-000000000000']])->assertSessionHasErrors('rules');
        $save([['field' => 'opened', 'operator' => 'in_last_days', 'value' => 0]])->assertSessionHasErrors('rules');
        $save([['field' => 'subscribed_at', 'operator' => 'before', 'value' => 'yesterday']])->assertSessionHasErrors('rules');
        $save([['field' => 'field:nothing', 'operator' => 'is', 'value' => 'x']])->assertSessionHasErrors('rules');
        $save([['match' => 'all', 'rules' => [['match' => 'all', 'rules' => [['match' => 'all', 'rules' => []]]]]]])->assertSessionHasErrors('rules');
        $save(array_fill(0, 51, ['field' => 'tag', 'operator' => 'has', 'value' => $tag->id]))->assertSessionHasErrors('rules');
        $this->assertSame(0, Segment::query()->count());

        // What is saved is the checked form: nothing a rule did not ask for survives.
        $save([['field' => 'tag', 'operator' => 'has', 'value' => $tag->id, 'sql' => 'DROP TABLE subscribers'], ['field' => 'name', 'operator' => 'is_empty', 'value' => 'ignored']])->assertSessionHasNoErrors();
        $this->assertEquals(
            ['match' => 'all', 'rules' => [['field' => 'tag', 'operator' => 'has', 'value' => $tag->id], ['field' => 'name', 'operator' => 'is_empty', 'value' => null]]],
            Segment::query()->sole()->rules,
        );
    }

    public function test_a_value_is_never_part_of_the_query_text(): void
    {
        Subscriber::factory()->create(['email' => 'ada@acme.test']);

        $query = SegmentRules::apply(Subscriber::query(), SegmentRules::normalise(['match' => 'all', 'rules' => [
            ['field' => 'email', 'operator' => 'contains', 'value' => "' OR 1=1 --"],
        ]]));

        $this->assertStringNotContainsString('OR 1=1', $query->toSql());
        $this->assertSame(0, $query->count());
    }

    public function test_the_pages_follow_the_permissions_and_the_preview_counts_before_saving(): void
    {
        $this->audience();
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/segments/create')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('segments/edit')
            ->where('catalogue', fn ($catalogue) => collect($catalogue)->pluck('field')->contains('field:topics'))
            ->has('operators.text')
            ->has('tags', 1)
            ->has('messages', 1));

        $rules = ['match' => 'all', 'rules' => [['field' => 'email', 'operator' => 'ends_with', 'value' => 'acme.test']]];
        $this->postJson('/segments/preview', ['rules' => $rules])->assertOk()
            ->assertJsonPath('subscribers', 3)->assertJsonPath('confirmed', 2)->assertJsonCount(3, 'sample')->assertJsonPath('sample.0.email', 'ada@acme.test');
        $this->postJson('/segments/preview', ['rules' => ['match' => 'all', 'rules' => [['field' => 'nope', 'operator' => 'is', 'value' => 'x']]]])->assertStatus(422);

        $this->post('/segments', ['name' => 'Acme people', 'description' => 'Everyone at Acme', 'rules' => $rules])->assertRedirect();
        $segment = Segment::query()->sole();
        $this->post('/segments', ['name' => 'Acme people', 'rules' => $rules])->assertSessionHasErrors('name');

        $this->get('/segments')->assertInertia(fn (Assert $page) => $page
            ->component('segments/index')
            ->where('segments.0.subscribers', 3)->where('segments.0.confirmed', 2)->where('segments.0.conditions', 1)
            ->where('canManage', true));

        $analyst = User::factory()->create();
        $analyst->assignSingleRole(Permissions::ANALYST);
        $this->actingAs($analyst);
        $this->get('/segments')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->get("/segments/{$segment->id}/edit")->assertForbidden();
        $this->put("/segments/{$segment->id}", ['name' => 'Mine', 'rules' => $rules])->assertForbidden();
        $this->delete("/segments/{$segment->id}")->assertForbidden();

        $this->actingAs(User::factory()->editor()->create())->get('/segments')->assertForbidden();
    }

    public function test_a_segment_leads_to_who_matches_it_and_to_a_message_for_it(): void
    {
        $this->audience();
        $this->actingAs(User::factory()->manager()->create());
        $segment = Segment::query()->create(['name' => 'Acme people', 'rules' => ['match' => 'all', 'rules' => [['field' => 'email', 'operator' => 'ends_with', 'value' => 'acme.test']]]]);

        $this->get('/segments')->assertInertia(fn (Assert $page) => $page->where('canWrite', true)->where('canSeeSubscribers', true));

        // The subscribers list narrowed to who matches now, together with the other filters.
        $this->get("/subscribers?segment={$segment->id}")->assertInertia(fn (Assert $page) => $page
            ->where('filters.segment', $segment->id)
            ->where('segments.0.name', 'Acme people')
            ->has('subscribers.data', 3));
        $this->get("/subscribers?segment={$segment->id}&status=confirmed&search=grace")->assertInertia(fn (Assert $page) => $page
            ->has('subscribers.data', 1)
            ->where('subscribers.data.0.email', 'grace@acme.test'));
        $this->get('/subscribers?segment=999999')->assertInertia(fn (Assert $page) => $page->where('filters.segment', null)->has('subscribers.data', 5));

        // The export follows the same filter.
        $csv = $this->withSession(['auth.password_confirmed_at' => time()])->get("/subscribers/export?segment={$segment->id}")->assertOk()->streamedContent();
        $this->assertStringContainsString('ada@acme.test', $csv);
        $this->assertStringNotContainsString('linus@other.test', $csv);

        // A new message starts with the segment as its audience.
        $this->get("/messages/create?segment={$segment->id}")->assertInertia(fn (Assert $page) => $page->where('message.segment_id', $segment->id));
        $this->get('/messages/create?segment=999999')->assertInertia(fn (Assert $page) => $page->where('message.segment_id', null));

        // A role that sees subscribers but not segments: the filter is not offered and is ignored.
        Role::query()->create(['name' => 'Support', 'guard_name' => 'web'])->givePermissionTo('subscribers.view');
        $support = User::factory()->create();
        $support->assignSingleRole('Support');
        $this->actingAs($support)->get("/subscribers?segment={$segment->id}")->assertInertia(fn (Assert $page) => $page
            ->where('filters.segment', null)
            ->where('segments', [])
            ->has('subscribers.data', 5));
    }

    public function test_a_message_goes_to_confirmed_people_of_its_segment_within_its_tags(): void
    {
        Queue::fake();
        $this->audience();
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $segment = Segment::query()->create(['name' => 'Acme', 'rules' => ['match' => 'all', 'rules' => [['field' => 'email', 'operator' => 'ends_with', 'value' => 'acme.test']]]]);
        $campaign = Campaign::factory()->create(['user_id' => $admin->id]);
        $form = ['campaign_id' => $campaign->id, 'template_id' => Template::factory()->create()->id, 'subject' => 'Hello', 'html_content' => '<p>Hi</p>', 'status' => 'draft', 'tag_ids' => [], 'excluded_tag_ids' => [], 'segment_id' => $segment->id];

        // The estimate counts the pending subscriber out: only confirmed people receive.
        $this->postJson('/messages/audience', ['tag_ids' => [], 'excluded_tag_ids' => [], 'segment_id' => $segment->id])->assertJsonPath('count', 2);
        $this->postJson('/messages/audience', ['tag_ids' => [$this->customers->id], 'excluded_tag_ids' => [], 'segment_id' => $segment->id])->assertJsonPath('count', 1);

        $this->post('/messages', $form + [])->assertSessionHasNoErrors();
        $this->post('/messages', ['segment_id' => 999] + $form)->assertSessionHasErrors('segment_id');

        $message = Message::query()->where('subject', 'Hello')->sole();
        $this->assertSame($segment->id, $message->segment_id);
        $this->assertSame(['Segment: Acme'], $message->audienceLabels());
        $this->assertSame($segment->id, $message->latestVersion()->snapshot['segment_id']);

        $message->update(['status' => MessageStatus::Ready]);
        $this->assertSame(2, app(MessageDispatchService::class)->dispatch($message));
        $this->assertEqualsCanonicalizing(['ada@acme.test', 'grace@acme.test'], $message->sends()->with('subscriber')->get()->pluck('subscriber.email')->all());
    }

    public function test_the_segment_is_part_of_the_history_of_a_draft(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $segment = Segment::query()->create(['name' => 'Acme', 'rules' => ['match' => 'all', 'rules' => []]]);
        $form = ['campaign_id' => Campaign::factory()->create(['user_id' => $admin->id])->id, 'template_id' => Template::factory()->create()->id, 'subject' => 'Hello', 'html_content' => '<p>Hi</p>', 'status' => 'draft', 'tag_ids' => [], 'excluded_tag_ids' => []];
        $this->post('/messages', $form + ['segment_id' => $segment->id]);
        $message = Message::query()->where('subject', 'Hello')->sole();

        $this->travel(11)->minutes();
        $this->put("/messages/{$message->id}", $form + ['segment_id' => null]);
        $history = $this->getJson("/messages/{$message->id}/versions")->json();
        $this->assertSame(['', 'Acme'], [$history['versions'][0]['content']['segment'], $history['versions'][1]['content']['segment']]);

        $this->post("/messages/{$message->id}/versions/1/restore");
        $this->assertSame($segment->id, $message->fresh()->segment_id);

        // A segment that is ready to be used by a send cannot be deleted; drafts simply lose it.
        $message->update(['status' => MessageStatus::Ready]);
        $this->delete("/segments/{$segment->id}")->assertSessionHas('error');
        $message->update(['status' => MessageStatus::Draft]);
        $this->delete("/segments/{$segment->id}")->assertRedirect('/segments');
        $this->assertNull($message->fresh()->segment_id);
    }

    public function test_a_rule_about_a_field_that_was_deleted_matches_nobody(): void
    {
        $field = CustomField::query()->create(['key' => 'city', 'label' => 'City', 'type' => 'text']);
        Subscriber::factory()->create()->setFields(['city' => 'Milan']);
        $segment = Segment::query()->create(['name' => 'Milan', 'rules' => SegmentRules::normalise(['match' => 'all', 'rules' => [['field' => 'field:city', 'operator' => 'is_not', 'value' => 'Rome']]])]);
        $this->assertSame(1, $segment->subscribers()->count());

        $field->delete();

        $this->assertSame(0, $segment->fresh()->subscribers()->count());
    }
}
