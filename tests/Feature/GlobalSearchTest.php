<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Models\Automation;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The search field (⌘K) suggests records as somebody types: only the kinds, and the records, that
 * person may see, each leading to a page they can open.
 */
class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    /**
     * One record of every kind with "aurora" in it, plus a few without.
     *
     * @return array<string, mixed>
     */
    private function records(): array
    {
        $campaign = Campaign::factory()->create(['name' => 'Aurora launch']);

        return [
            'campaign' => $campaign,
            'subscriber' => Subscriber::factory()->create(['email' => 'grace@example.com', 'name' => 'Grace Aurora']),
            'draft' => Message::factory()->create(['subject' => 'Aurora is coming', 'campaign_id' => $campaign->id, 'status' => MessageStatus::Draft]),
            'sent' => Message::factory()->create(['subject' => 'Aurora is here', 'campaign_id' => $campaign->id, 'status' => MessageStatus::Sent]),
            'automation' => Automation::query()->create(['name' => 'Aurora welcome', 'trigger' => 'subscribed', 'steps' => []]),
            'template' => Template::factory()->create(['name' => 'Aurora layout']),
            'segment' => Segment::query()->create(['name' => 'Aurora fans', 'rules' => ['match' => 'all', 'rules' => []]]),
            'tag' => Tag::factory()->create(['name' => 'Aurora beta']),
            'user' => User::factory()->create(['name' => 'Aurora Borealis', 'email' => 'aurora@example.com']),
            'other' => [Subscriber::factory()->create(['email' => 'linus@example.com', 'name' => 'Linus']), Message::factory()->create(['subject' => 'Something else'])],
        ];
    }

    private function search(string $query): TestResponse
    {
        return $this->getJson('/search?q='.urlencode($query))->assertOk();
    }

    /**
     * @return array<string, list<string>> The titles found, by kind.
     */
    private function found(string $query): array
    {
        return collect($this->search($query)->json('groups'))->mapWithKeys(fn (array $group): array => [$group['type'] => array_column($group['items'], 'title')])->all();
    }

    private function as(string $role): User
    {
        $user = User::factory()->create(['name' => 'Viewer']);
        $user->assignSingleRole($role);
        $this->actingAs($user);

        return $user;
    }

    public function test_an_administrator_finds_records_of_every_kind_each_with_its_page(): void
    {
        $records = $this->records();
        $this->as(Permissions::ADMINISTRATOR);

        $groups = collect($this->search('AURORA')->json('groups'))->keyBy('type');

        $this->assertSame(['subscribers', 'messages', 'campaigns', 'automations', 'templates', 'segments', 'tags', 'users'], $groups->keys()->all());
        $this->assertSame(
            ['id' => $records['subscriber']->id, 'title' => 'grace@example.com', 'subtitle' => 'Grace Aurora', 'status' => 'confirmed', 'href' => "/subscribers/{$records['subscriber']->id}"],
            $groups['subscribers']['items'][0],
        );
        $this->assertEqualsCanonicalizing(['Aurora is coming', 'Aurora is here'], array_column($groups['messages']['items'], 'title'));
        $this->assertSame('Aurora launch', $groups['messages']['items'][0]['subtitle']);
        $this->assertSame("/campaigns/{$records['campaign']->id}", $groups['campaigns']['items'][0]['href']);
        $this->assertSame("/automations/{$records['automation']->id}/edit", $groups['automations']['items'][0]['href']);
        $this->assertSame("/templates/{$records['template']->id}/edit", $groups['templates']['items'][0]['href']);
        $this->assertSame("/segments/{$records['segment']->id}/edit", $groups['segments']['items'][0]['href']);
        $this->assertSame("/subscribers?tag={$records['tag']->id}", $groups['tags']['items'][0]['href']);
        $this->assertSame(['title' => 'Aurora Borealis', 'subtitle' => 'aurora@example.com', 'href' => '/users?search=aurora%40example.com'], array_intersect_key($groups['users']['items'][0], array_flip(['title', 'subtitle', 'href'])));

        // Every address a result leads to opens for this person.
        foreach ($groups->flatMap(fn (array $group): array => array_column($group['items'], 'href')) as $href) {
            $this->get($href)->assertOk();
        }

        // By address as well as by name; nothing for what matches nothing.
        $this->assertSame(['subscribers' => ['linus@example.com']], $this->found('linus@'));
        $this->assertSame([], $this->found('zzzz'));
    }

    public function test_an_editor_only_finds_drafts_and_campaigns(): void
    {
        $this->records();
        $this->as(Permissions::EDITOR);

        // No subscribers, people, tags, segments, templates or automations — and nothing that went out.
        $this->assertSame(['messages' => ['Aurora is coming'], 'campaigns' => ['Aurora launch']], $this->found('aurora'));
        $this->assertSame([], $this->found('grace'));
        $this->assertSame([], $this->found('example.com'));
    }

    public function test_an_analyst_finds_what_they_can_read_and_is_led_to_pages_they_can_open(): void
    {
        $records = $this->records();
        $this->as(Permissions::ANALYST);

        $groups = collect($this->search('aurora')->json('groups'))->keyBy('type');

        // Reads subscribers, messages (sent ones too), campaigns, automations, templates and segments; not tags, not people.
        $this->assertSame(['subscribers', 'messages', 'campaigns', 'automations', 'templates', 'segments'], $groups->keys()->all());
        $this->assertCount(2, $groups['messages']['items']);
        // Cannot change templates or segments: the list of templates, and who is in the segment, instead of the editors.
        $this->assertSame('/templates?search=Aurora%20layout', $groups['templates']['items'][0]['href']);
        $this->assertSame("/subscribers?segment={$records['segment']->id}", $groups['segments']['items'][0]['href']);

        foreach ($groups->flatMap(fn (array $group): array => array_column($group['items'], 'href')) as $href) {
            $this->get($href)->assertOk();
        }
    }

    public function test_a_role_made_by_hand_gets_exactly_the_kinds_it_was_given(): void
    {
        $this->records();
        $role = Role::query()->create(['name' => 'Support', 'guard_name' => 'web']);
        $role->givePermissionTo(['subscribers.view', 'users.manage']);
        $user = User::factory()->create(['name' => 'Helper', 'email' => 'helper@example.com']);
        $user->assignSingleRole('Support');
        $this->actingAs($user);

        $this->assertSame(['subscribers' => ['grace@example.com'], 'users' => ['Aurora Borealis']], $this->found('aurora'));
    }

    public function test_it_waits_for_two_characters_keeps_to_five_results_a_kind_and_is_for_who_signed_in(): void
    {
        Subscriber::factory()->count(8)->sequence(fn ($sequence): array => ['email' => "reader{$sequence->index}@example.com"])->create();
        $this->as(Permissions::ADMINISTRATOR);

        $this->assertSame([], $this->found('r'));
        $this->assertSame([], $this->found('  '));
        $this->assertCount(5, $this->found('reader')['subscribers']);
        // Typed characters are looked for as they are: nothing here is run as a pattern or as code.
        $this->assertSame([], $this->found("' OR 1=1 --"));
        $this->getJson('/search?q='.str_repeat('a', 101))->assertUnprocessable();

        auth()->logout();
        $this->getJson('/search?q=reader')->assertUnauthorized();
    }
}
