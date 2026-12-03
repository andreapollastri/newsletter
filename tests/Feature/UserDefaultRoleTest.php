<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserDefaultRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_user_without_a_role_becomes_administrator(): void
    {
        $first = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret']);
        $second = User::create(['name' => 'Writer', 'email' => 'writer@example.com', 'password' => 'secret']);

        $this->assertSame(UserRole::Administrator, $first->fresh()->role);
        $this->assertSame(UserRole::Editor, $second->fresh()->role);
    }

    public function test_explicit_role_is_kept_for_the_first_user(): void
    {
        $user = User::create([
            'name' => 'Manager',
            'email' => 'manager@example.com',
            'password' => 'secret',
            'role' => UserRole::Manager,
        ]);

        $this->assertSame(UserRole::Manager, $user->fresh()->role);
    }

    public function test_make_user_on_a_fresh_install_creates_an_administrator(): void
    {
        $this->artisan('newsletter:make-user', [
            '--name' => 'Owner',
            '--email' => 'owner@example.com',
            '--password' => 'secret-Password-123',
        ])->assertSuccessful();

        $owner = User::where('email', 'owner@example.com')->first();
        $this->assertSame(UserRole::Administrator, $owner->role);
        $this->assertTrue($owner->isAdministrator());
    }

    public function test_make_user_gives_later_accounts_the_role_asked_for(): void
    {
        User::factory()->create();

        $this->artisan('newsletter:make-user', [
            '--name' => 'Reader',
            '--email' => 'reader@example.com',
            '--password' => 'secret-Password-123',
            '--role' => 'Analyst',
        ])->assertSuccessful();

        $reader = User::where('email', 'reader@example.com')->first();
        $this->assertSame('Analyst', $reader->roleName());
        $this->assertFalse($reader->can('subscribers.create'));

        $this->artisan('newsletter:make-user', ['--name' => 'Twin', '--email' => 'reader@example.com', '--password' => 'secret-Password-123', '--role' => 'Editor'])->assertFailed();
    }
}
