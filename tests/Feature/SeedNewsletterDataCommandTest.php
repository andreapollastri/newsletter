<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Enums\SubscriberStatus;
use App\Enums\UserRole;
use App\Models\Automation;
use App\Models\Message;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use App\Models\Tag;
use App\Models\User;
use App\Models\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeedNewsletterDataCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_a_demo_dataset_with_an_administrator(): void
    {
        $this->artisan('newsletter:seed-data', ['--subscribers' => 60])->assertSuccessful();

        $this->assertSame(UserRole::Administrator, User::where('email', 'admin@newsletter.test')->first()->role);
        $this->assertSame(63, Subscriber::count());
        $this->assertTrue(Message::where('status', MessageStatus::Sent)->exists());
        $this->assertTrue(Message::where('status', MessageStatus::Ready)->whereNotNull('scheduled_at')->exists());
        $this->assertTrue(Message::has('excludedTags')->exists());
        $this->assertGreaterThan(0, MessageSend::count());
        $this->assertGreaterThan(0, MessageOpen::count());
        $this->assertFalse(Subscriber::where('email', 'not like', '%@example.%')->exists());
    }

    public function test_it_seeds_public_categories_and_an_automation_started_by_an_event(): void
    {
        $this->artisan('newsletter:seed-data', ['--subscribers' => 60])->assertSuccessful();

        $news = Tag::query()->where('name', 'News')->firstOrFail();
        $this->assertTrue($news->is_public);
        $this->assertSame('Novedades', $news->publicName('es'));
        $this->assertTrue($news->subscribers()->where('status', SubscriberStatus::Confirmed)->exists());

        $automation = Automation::query()->where('trigger', 'event')->firstOrFail();
        $this->assertSame('purchase', $automation->trigger_event);
        $this->assertSame('webhook', $automation->steps[0]['type']);
        $this->assertSame($automation->runs()->count(), SubscriberEvent::query()->where('name', 'purchase')->count());
        $this->assertTrue($automation->deliveries()->where('status', WebhookDelivery::DELIVERED)->exists());
        $this->assertTrue($automation->deliveries()->where('status', WebhookDelivery::FAILED)->exists());
        $this->assertFalse($automation->runs()->whereNull('subscriber_event_id')->exists());
    }

    public function test_it_is_idempotent(): void
    {
        $this->artisan('newsletter:seed-data', ['--subscribers' => 60])->assertSuccessful();
        $counts = [Subscriber::count(), MessageSend::count(), MessageOpen::count(), Tag::count(), SubscriberEvent::count(), WebhookDelivery::count()];

        $this->artisan('newsletter:seed-data', ['--subscribers' => 60])->assertSuccessful();

        $this->assertSame($counts, [Subscriber::count(), MessageSend::count(), MessageOpen::count(), Tag::count(), SubscriberEvent::count(), WebhookDelivery::count()]);
    }

    public function test_it_refuses_to_run_in_production_without_force(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('newsletter:seed-data')->assertFailed();

        $this->assertSame(0, Subscriber::count());
    }
}
