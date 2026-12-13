<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ApiTokensPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_renders_for_authenticated_user(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/api-tokens')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('api-tokens/index')->has('tokens', 0)->where('newToken', null));
    }

    public function test_a_token_is_created_with_the_chosen_abilities_and_shown_once(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post('/api-tokens', ['name' => 'CI', 'abilities' => ['api']])->assertSessionHasNoErrors()->assertSessionHas('newToken');
        $this->post('/api-tokens', ['name' => 'Assistant', 'abilities' => ['mcp']])->assertSessionHasNoErrors();

        $this->assertSame(['api'], $user->tokens()->where('name', 'CI')->firstOrFail()->abilities);
        $this->assertSame(['mcp'], $user->tokens()->where('name', 'Assistant')->firstOrFail()->abilities);

        // The plain token travels in the flash of one request only.
        $this->get('/api-tokens')->assertInertia(fn (Assert $page) => $page->whereNot('newToken', null));
        $this->get('/api-tokens')->assertInertia(fn (Assert $page) => $page->where('newToken', null));
        $this->assertSame(2, Activity::query()->where('event', 'auth.token-created')->count());
    }

    public function test_token_ability_labels_are_visible_when_token_has_api_and_mcp(): void
    {
        $user = User::factory()->create();
        $user->createToken('Both', ['api', 'mcp']);
        $this->actingAs($user);

        $this->get('/api-tokens')->assertInertia(fn (Assert $page) => $page
            ->has('tokens', 1)
            ->where('tokens.0.name', 'Both')
            ->where('tokens.0.abilities', ['api', 'mcp']));
    }

    public function test_a_token_can_be_made_to_read_the_mcp_server_only(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post('/api-tokens', ['name' => 'Analyst assistant', 'abilities' => ['mcp:read']])->assertSessionHasNoErrors();

        $this->assertSame(['mcp:read'], $user->tokens()->firstOrFail()->abilities);
    }

    public function test_the_page_gives_the_address_of_the_mcp_server_only_while_it_is_on(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/api-tokens')->assertInertia(fn (Assert $page) => $page->where('mcpUrl', url('/mcp/newsletter')));

        config(['newsletter.mcp.enabled' => false]);
        $this->get('/api-tokens')->assertInertia(fn (Assert $page) => $page->where('mcpUrl', null));
    }

    public function test_at_least_one_ability_and_only_known_ones(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/api-tokens', ['name' => 'Empty', 'abilities' => []])->assertSessionHasErrors('abilities');
        $this->post('/api-tokens', ['name' => 'Wild', 'abilities' => ['*']])->assertSessionHasErrors('abilities.0');
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_a_person_revokes_only_their_own_tokens(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $mine = $user->createToken('Mine', ['api'])->accessToken;
        $theirs = $other->createToken('Theirs', ['api'])->accessToken;
        $this->actingAs($user);

        $this->delete("/api-tokens/{$theirs->id}")->assertNotFound();
        $this->delete("/api-tokens/{$mine->id}")->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $mine->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $theirs->id]);
    }
}
