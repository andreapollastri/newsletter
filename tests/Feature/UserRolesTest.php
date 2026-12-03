<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The three roles of 2.x keep exactly what they could do (the permission matrix of the README),
 * now expressed with permissions; Analyst is new.
 */
class UserRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_is_redirected_from_dashboard_to_campaigns(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->get('/')->assertRedirect('/campaigns');
        $this->get('/campaigns')->assertOk();
    }

    public function test_editor_cannot_open_user_management(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->get('/users')->assertForbidden();
    }

    public function test_manager_cannot_open_user_management(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/users')->assertForbidden();
    }

    public function test_administrator_can_open_user_management(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/users')->assertOk();
    }

    public function test_manager_cannot_access_api_tokens_page(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/api-tokens')->assertForbidden();
    }

    /**
     * The permission matrix of 2.x: area => [editor, manager, administrator].
     *
     * @return array<string, array{0: string, 1: string, 2: array{0: bool, 1: bool, 2: bool}}>
     */
    public static function matrix(): array
    {
        return [
            'dashboard' => ['get', '/', [false, true, true]],
            'campaigns: view' => ['get', '/campaigns', [true, true, true]],
            'campaigns: create' => ['post', '/campaigns', [false, true, true]],
            'messages: list' => ['get', '/messages', [true, true, true]],
            'messages: create' => ['get', '/messages/create', [true, true, true]],
            'subscribers' => ['get', '/subscribers', [false, true, true]],
            'tags' => ['get', '/tags', [false, true, true]],
            'templates' => ['get', '/templates', [false, true, true]],
            'users' => ['get', '/users', [false, false, true]],
            'api tokens' => ['get', '/api-tokens', [false, false, true]],
            'updates' => ['get', '/updates', [false, false, true]],
            'roles' => ['get', '/roles', [false, false, true]],
            'audit log' => ['get', '/audit-log', [false, false, true]],
            'settings' => ['get', '/settings', [false, false, true]],
        ];
    }

    /**
     * @param  array{0: bool, 1: bool, 2: bool}  $allowed
     */
    #[DataProvider('matrix')]
    public function test_the_permission_matrix_of_version_2_is_unchanged(string $method, string $uri, array $allowed): void
    {
        foreach (['editor', 'manager', null] as $index => $state) {
            $factory = User::factory();
            $user = ($state === null ? $factory : $factory->{$state}())->create();

            $response = $this->actingAs($user)->{$method}($uri, ['name' => 'Spring']);

            $forbidden = $response->status() === 403
                // The dashboard does not refuse: it sends people without it to their campaigns.
                || ($uri === '/' && $response->isRedirect(url('/campaigns')));

            $this->assertSame($allowed[$index], ! $forbidden, "{$method} {$uri} as ".($state ?? 'administrator'));
        }
    }

    public function test_editors_see_and_change_drafts_only(): void
    {
        $editor = User::factory()->editor()->create();
        $draft = Message::factory()->create();
        $ready = Message::factory()->ready()->create();
        $sent = Message::factory()->sent()->create();
        $sending = Message::factory()->create(['status' => MessageStatus::Sending]);

        $this->assertTrue($editor->can('view', $draft));
        $this->assertTrue($editor->can('update', $draft));
        $this->assertTrue($editor->can('delete', $draft));
        $this->assertTrue($editor->can('view', $ready));
        $this->assertFalse($editor->can('update', $ready));
        $this->assertFalse($editor->can('delete', $ready));
        $this->assertFalse($editor->can('view', $sent));
        $this->assertFalse($editor->can('view', $sending));
        $this->assertFalse($editor->can('send', $ready));

        $manager = User::factory()->manager()->create();
        $this->assertTrue($manager->can('update', $ready));
        $this->assertTrue($manager->can('send', $ready));
        $this->assertTrue($manager->can('view', $sent));
        $this->assertFalse($manager->can('update', $sent));
        $this->assertFalse($manager->can('delete', $sending));
    }

    public function test_managers_manage_audience_and_content_but_not_people(): void
    {
        $manager = User::factory()->manager()->create();

        foreach ([Subscriber::class, Tag::class, Template::class, Campaign::class] as $model) {
            $this->assertTrue($manager->can('create', $model), $model);
        }
        $this->assertFalse($manager->can('create', User::class));
        $this->assertFalse($manager->can('settings.manage'));
        $this->assertFalse($manager->can('tokens.own'));
    }

    public function test_analysts_read_everything_and_change_nothing(): void
    {
        $analyst = User::factory()->create();
        $analyst->assignSingleRole(Permissions::ANALYST);
        $this->actingAs($analyst);

        $this->get('/')->assertOk();
        $this->get('/subscribers')->assertOk();
        $this->get('/messages')->assertOk();
        $this->get('/templates')->assertOk();
        $this->post('/subscribers', ['email' => 'x@example.com', 'status' => 'pending'])->assertForbidden();
        $this->post('/campaigns', ['name' => 'Nope'])->assertForbidden();
        $this->get('/messages/create')->assertForbidden();
        $this->get('/users')->assertForbidden();
    }

    public function test_administrators_hold_every_permission_of_the_catalogue(): void
    {
        $administrator = User::factory()->create();

        foreach (Permissions::all() as $permission) {
            $this->assertTrue($administrator->can($permission), $permission);
        }
    }

    public function test_changing_the_legacy_role_column_moves_the_person_to_the_matching_role(): void
    {
        $user = User::factory()->editor()->create();
        $this->assertTrue($user->isEditor());

        $user->update(['role' => 'manager']);

        $this->assertTrue($user->fresh()->isManager());
        $this->assertFalse($user->fresh()->isEditor());
    }
}
