<?php

namespace Database\Factories;

use App\Models\SsoProvider;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SsoProvider>
 */
class SsoProviderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'slug' => fake()->unique()->slug(2),
            'name' => fake()->company(),
            'preset' => 'custom',
            'issuer' => 'https://idp.example.test',
            'client_id' => 'newsletter',
            'client_secret' => 'provider-secret',
            'scopes' => 'openid profile email',
            'enabled' => true,
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn (array $attributes): array => ['enabled' => false]);
    }

    /**
     * People the provider vouches for get an account at their first sign-in.
     */
    public function creatingUsers(string $role = Permissions::EDITOR): static
    {
        return $this->state(fn (array $attributes): array => ['create_users' => true, 'default_role' => $role]);
    }
}
