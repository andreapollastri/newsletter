<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The password rules of 2.x (8 characters, mixed case, a number, a symbol, not leaked) apply wherever
 * a password is chosen. Administrators no longer type other people's passwords: they invite them.
 */
class UserPasswordValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The "uncompromised" rule asks haveibeenpwned.com: nothing leaves the test run.
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
    }

    public function test_changing_password_rejects_one_without_mixed_case_numbers_and_symbols(): void
    {
        $user = User::factory()->create(['password' => 'Current-Passw0rd!']);
        $this->actingAs($user);

        foreach (['password', 'Password', 'Password1', 'short1!'] as $weak) {
            $this->put('/account/password', ['current_password' => 'Current-Passw0rd!', 'password' => $weak, 'password_confirmation' => $weak])
                ->assertSessionHasErrors('password');
        }

        $this->put('/account/password', ['current_password' => 'Current-Passw0rd!', 'password' => 'N3w-Passw0rd!x', 'password_confirmation' => 'N3w-Passw0rd!x'])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('N3w-Passw0rd!x', $user->fresh()->password));
    }

    public function test_changing_password_needs_the_current_one(): void
    {
        $this->actingAs(User::factory()->create(['password' => 'Current-Passw0rd!']));

        $this->put('/account/password', ['current_password' => 'wrong', 'password' => 'N3w-Passw0rd!x', 'password_confirmation' => 'N3w-Passw0rd!x'])
            ->assertSessionHasErrors('current_password');
    }
}
