<?php

namespace Tests\Feature\Admin;

use App\Models\Activity;
use App\Models\Campaign;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UsersAndRolesTest extends TestCase
{
    use RefreshDatabase;

    private User $administrator;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->administrator = User::factory()->create(['name' => 'Ada']);
        $this->actingAs($this->administrator);
    }

    public function test_the_users_page_lists_people_with_their_role_and_protection(): void
    {
        User::factory()->manager()->create(['name' => 'Grace']);

        $this->get('/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('users/index')
            ->has('users.data', 2)
            ->where('users.data.0.name', 'Ada')
            ->where('users.data.0.role', 'Administrator')
            ->where('users.data.0.is_self', true)
            ->where('users.data.1.role', 'Manager')
            ->where('users.data.1.two_factor', false)
            ->where('roles', ['Administrator', 'Analyst', 'Editor', 'Manager']));
    }

    public function test_changing_a_role_changes_what_the_person_can_do_and_is_recorded(): void
    {
        $user = User::factory()->editor()->create();

        $this->put("/users/{$user->id}", ['name' => $user->name, 'email' => $user->email, 'role' => 'Manager', 'locale' => 'fr', 'timezone' => 'Europe/Paris'])
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertTrue($user->can('subscribers.view'));
        $this->assertSame('fr', $user->locale);
        $this->assertSame('Europe/Paris', $user->timezone);

        $entry = Activity::query()->where('event', 'users.role-changed')->firstOrFail();
        $this->assertEquals(['from' => 'Editor', 'to' => 'Manager'], $entry->properties->all());
        $this->assertSame('Ada', User::query()->find($entry->causer_id)->name);
    }

    public function test_the_last_administrator_cannot_be_demoted_suspended_or_deleted(): void
    {
        $this->put("/users/{$this->administrator->id}", ['name' => 'Ada', 'email' => $this->administrator->email, 'role' => 'Editor', 'locale' => 'en'])
            ->assertSessionHasErrors('role');
        $this->post("/users/{$this->administrator->id}/suspend")->assertForbidden();
        $this->delete("/users/{$this->administrator->id}")->assertForbidden();

        $second = User::factory()->create();
        $this->actingAs($second);
        $this->post("/users/{$this->administrator->id}/suspend")->assertSessionHasNoErrors();
        $this->put("/users/{$second->id}", ['name' => 'B', 'email' => $second->email, 'role' => 'Editor', 'locale' => 'en'])->assertSessionHasErrors('role');
    }

    public function test_suspending_signs_the_person_out_and_revokes_their_tokens(): void
    {
        $user = User::factory()->manager()->create();
        $user->createToken('CI', ['api']);

        $this->post("/users/{$user->id}/suspend")->assertSessionHasNoErrors();

        $this->assertTrue($user->fresh()->isSuspended());
        $this->assertSame(0, $user->tokens()->count());

        $this->post("/users/{$user->id}/resume")->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->isSuspended());
        $this->assertSame(['users.suspended', 'users.resumed'], Activity::query()->where('log_name', 'actions')->orderBy('id')->pluck('event')->all());
    }

    public function test_a_person_who_owns_campaigns_is_suspended_not_deleted(): void
    {
        $owner = User::factory()->manager()->create();
        Campaign::factory()->create(['user_id' => $owner->id]);
        $other = User::factory()->editor()->create();

        $this->delete("/users/{$owner->id}")->assertSessionHas('error');
        $this->assertNotNull($owner->fresh());

        $this->delete("/users/{$other->id}")->assertSessionHasNoErrors();
        $this->assertNull($other->fresh());
    }

    public function test_a_custom_role_is_built_from_the_catalogue(): void
    {
        $this->get('/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('roles/index')
            ->has('roles', 4)
            ->where('roles.0.name', 'Administrator')
            ->where('roles.0.system', true)
            ->has('catalogue.subscribers', 7));

        $this->post('/roles', ['name' => 'Support', 'description' => 'Reads the audience', 'permissions' => ['subscribers.view', 'subscribers.update', 'made.up']])
            ->assertSessionHasErrors('permissions.2');
        $this->post('/roles', ['name' => 'Support', 'description' => 'Reads the audience', 'permissions' => ['subscribers.view', 'subscribers.update']])
            ->assertSessionHasNoErrors();

        $user = User::factory()->editor()->create();
        $this->put("/users/{$user->id}", ['name' => $user->name, 'email' => $user->email, 'role' => 'Support', 'locale' => 'en'])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('Support', $user->roleName());
        $this->assertTrue($user->can('subscribers.update'));
        $this->assertFalse($user->can('subscribers.delete'));
        $this->assertFalse($user->can('messages.view'));
        $this->actingAs($user)->get('/subscribers')->assertOk();
        $this->actingAs($user)->get('/messages')->assertForbidden();
    }

    public function test_system_roles_cannot_be_changed_or_deleted_and_roles_in_use_stay(): void
    {
        $manager = Role::findByName(Permissions::MANAGER);
        $before = $manager->permissions->pluck('name')->all();

        $this->put("/roles/{$manager->id}", ['name' => 'Manager', 'permissions' => []])->assertSessionHas('error');
        $this->delete("/roles/{$manager->id}")->assertSessionHas('error');
        $this->post('/roles', ['name' => 'Administrator', 'permissions' => []])->assertSessionHasErrors('name');
        $this->assertSame($before, $manager->fresh()->permissions->pluck('name')->all());

        $custom = Role::create(['name' => 'Support', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignSingleRole('Support');

        $this->delete("/roles/{$custom->id}")->assertSessionHas('error');
        $user->assignSingleRole(Permissions::EDITOR);
        $this->delete("/roles/{$custom->id}")->assertSessionHasNoErrors();
        $this->assertNull(Role::query()->find($custom->id));
    }
}
