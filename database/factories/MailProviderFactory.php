<?php

namespace Database\Factories;

use App\Models\MailProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MailProvider>
 */
class MailProviderFactory extends Factory
{
    /**
     * By default the log driver: nothing leaves the application.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company(),
            'driver' => 'log',
            'position' => 0,
            'sends' => true,
            'settings' => [],
        ];
    }

    public function smtp(string $host = 'smtp.example.test'): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver' => 'smtp',
            'settings' => ['host' => $host, 'port' => 587, 'security' => 'auto', 'username' => 'newsletter', 'password' => 'smtp-secret'],
        ]);
    }

    /**
     * @param  'total'|'day'|'month'  $period
     */
    public function withCredits(int $credits, string $period = MailProvider::TOTAL, int $used = 0): static
    {
        return $this->state(fn (array $attributes): array => ['credits' => $credits, 'credits_period' => $period])
            ->afterCreating(function (MailProvider $provider) use ($used): void {
                $provider->forceFill(['credits_used' => $used, 'credits_period_started_at' => $provider->periodStart()])->save();
            });
    }

    public function paused(int $minutes = 15): static
    {
        return $this->afterCreating(fn (MailProvider $provider) => $provider->forceFill(['paused_until' => now()->addMinutes($minutes)])->save());
    }

    public function receivingOnly(): static
    {
        return $this->state(fn (array $attributes): array => ['sends' => false]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function bouncesByWebhook(array $settings = []): static
    {
        return $this->state(fn (array $attributes): array => ['bounces' => MailProvider::BOUNCES_WEBHOOK, 'bounce_settings' => $settings]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function bouncesByMailbox(array $settings = []): static
    {
        return $this->state(fn (array $attributes): array => [
            'bounces' => MailProvider::BOUNCES_MAILBOX,
            'bounce_settings' => $settings + ['protocol' => 'imap', 'host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'bounces', 'password' => 'imap-secret', 'folder' => 'INBOX', 'after' => 'seen'],
        ]);
    }
}
