<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Jobs\CallWebhook;
use App\Jobs\SendNewsletterEmail;
use App\Models\Activity;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use App\Models\Tag;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AutomationRunner;
use App\Services\SubscriberPrivacy;
use App\Support\Permissions;
use App\Support\WebhookTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Automations and other systems: an event that arrives (through the API or an incoming webhook)
 * starts an automation; a step calls a webhook, signed, with a log of what was answered.
 */
class AutomationWebhooksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Emails and calls are queued jobs: the tests that are about a call run its job themselves.
        Queue::fake([SendNewsletterEmail::class, CallWebhook::class]);
        Http::preventStrayRequests();
        // Host names are not looked up in tests: this one answers with a public address.
        WebhookTarget::resolveUsing(fn (string $host): array => $host === 'hooks.example.com' ? ['93.184.216.34'] : []);
    }

    protected function tearDown(): void
    {
        WebhookTarget::resolveUsing(null);

        parent::tearDown();
    }

    /**
     * An automation that is on and starts with the event "purchase": it calls a webhook, then sends an email.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function afterPurchase(array $attributes = []): Automation
    {
        return Automation::query()->create($attributes + [
            'name' => 'After purchase',
            'status' => Automation::ACTIVE,
            'trigger' => 'event',
            'trigger_event' => 'purchase',
            'activated_at' => now()->subMinute(),
            'steps' => [
                ['type' => 'webhook', 'url' => 'https://hooks.example.com/crm'],
                ['type' => 'send', 'message_id' => Message::factory()->withTemplate()->create(['subject' => 'Thank you'])->id],
            ],
        ]);
    }

    /**
     * Somebody who reads — reports, subscribers, automations — and changes nothing.
     */
    private function analyst(): User
    {
        $user = User::factory()->create();
        $user->assignSingleRole(Permissions::ANALYST);

        return $user;
    }

    private function tick(): void
    {
        app(AutomationRunner::class)->tick();
    }

    public function test_an_event_sent_through_the_api_lets_the_subscriber_into_the_automation(): void
    {
        $automation = $this->afterPurchase();
        $ada = Subscriber::factory()->create(['email' => 'ada@example.com', 'status' => SubscriberStatus::Confirmed]);
        $bob = Subscriber::factory()->create(['email' => 'bob@example.com', 'status' => SubscriberStatus::Confirmed]);
        Sanctum::actingAs(User::factory()->create(), ['api']);

        $this->postJson('/api/v1/events', ['event' => 'Purchase', 'email' => 'ADA@example.com', 'data' => ['order' => 'A-1042', 'total' => 59.9]])
            ->assertCreated()
            ->assertJsonPath('data.event', 'purchase')
            ->assertJsonPath('data.subscriber_id', $ada->id)
            ->assertJsonPath('data.source', 'api')
            ->assertJsonPath('data.data.order', 'A-1042')
            ->assertJsonPath('data.automations', [['id' => $automation->id, 'name' => 'After purchase']]);

        // Another event is nobody's business here.
        $this->postJson('/api/v1/events', ['event' => 'refund', 'subscriber_id' => $bob->id])->assertCreated()->assertJsonPath('data.automations', []);

        $this->tick();

        $run = AutomationRun::query()->where('automation_id', $automation->id)->sole();
        $this->assertSame($ada->id, $run->subscriber_id);
        $this->assertSame('A-1042', $run->event->payload['order']);
        $this->assertSame(AutomationRun::DONE, $run->status);
        Queue::assertPushed(SendNewsletterEmail::class, 1);

        // Once per person: a second purchase does not start it again.
        $this->postJson('/api/v1/events', ['event' => 'purchase', 'email' => 'ada@example.com'])->assertCreated();
        $this->tick();
        $this->assertSame(1, AutomationRun::query()->count());

        $this->getJson('/api/v1/events?event=purchase')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.email', 'ada@example.com');
        $this->getJson('/api/v1/events?email=bob@example.com')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.event', 'refund');
    }

    public function test_an_event_from_before_it_was_switched_on_or_for_who_is_not_confirmed_lets_nobody_in(): void
    {
        $early = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $pending = Subscriber::factory()->create(['status' => SubscriberStatus::Pending]);
        SubscriberEvent::query()->create(['subscriber_id' => $early->id, 'name' => 'purchase', 'source' => 'api']);

        $this->travel(5)->minutes();
        $automation = $this->afterPurchase();
        SubscriberEvent::query()->create(['subscriber_id' => $pending->id, 'name' => 'purchase', 'source' => 'api']);

        $this->tick();
        $this->assertSame(0, $automation->runs()->count());

        // Once they confirm, the event recorded in the meantime counts.
        $pending->update(['status' => SubscriberStatus::Confirmed, 'confirmed_at' => now()]);
        $this->tick();
        $this->assertSame([$pending->id], $automation->runs()->pluck('subscriber_id')->all());
    }

    public function test_the_api_refuses_an_event_it_cannot_keep(): void
    {
        Subscriber::factory()->create(['email' => 'ada@example.com']);
        Sanctum::actingAs(User::factory()->create(), ['api']);

        $this->postJson('/api/v1/events', ['event' => 'two words', 'email' => 'ada@example.com'])->assertUnprocessable()->assertJsonValidationErrors('event');
        $this->postJson('/api/v1/events', ['event' => 'purchase'])->assertUnprocessable()->assertJsonValidationErrors(['email', 'subscriber_id']);
        $this->postJson('/api/v1/events', ['event' => 'purchase', 'email' => 'nobody@example.com'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/events', ['event' => 'purchase', 'email' => 'ada@example.com', 'data' => ['a', 'b']])->assertUnprocessable()->assertJsonValidationErrors('data');
        $this->postJson('/api/v1/events', ['event' => 'purchase', 'email' => 'ada@example.com', 'data' => ['note' => str_repeat('x', 17_000)]])->assertUnprocessable()->assertJsonValidationErrors('data');

        $this->assertSame(0, SubscriberEvent::query()->count());
    }

    public function test_events_ask_for_the_permissions_of_subscribers(): void
    {
        $subscriber = Subscriber::factory()->create(['email' => 'ada@example.com']);

        // An Analyst reads subscribers but does not change them; an Editor does neither.
        Sanctum::actingAs($this->analyst(), ['api']);
        $this->getJson('/api/v1/events')->assertOk();
        $this->postJson('/api/v1/events', ['event' => 'purchase', 'email' => 'ada@example.com'])->assertForbidden();

        Sanctum::actingAs(User::factory()->editor()->create(), ['api']);
        $this->getJson('/api/v1/events')->assertForbidden();
        $this->postJson('/api/v1/events', ['event' => 'purchase', 'subscriber_id' => $subscriber->id])->assertForbidden();

        $this->assertSame(0, SubscriberEvent::query()->count());
    }

    public function test_the_incoming_webhook_of_an_automation_records_its_event_without_saying_who_is_on_the_list(): void
    {
        $automation = $this->afterPurchase(['webhook_email_path' => 'customer.email']);
        $ada = Subscriber::factory()->create(['email' => 'ada@example.com', 'status' => SubscriberStatus::Confirmed]);
        $address = $automation->webhookUrl();

        $this->assertStringContainsString('/hooks/automations/'.$automation->webhook_token, $address);

        // JSON, with the email where the automation says; no token, no session, no CSRF.
        $this->postJson($address, ['id' => 'evt_1', 'customer' => ['email' => 'Ada@Example.com '], 'total' => 59.9])->assertStatus(202)->assertExactJson(['received' => true]);
        // The same answer for somebody who is not a subscriber: nothing is recorded.
        $this->postJson($address, ['customer' => ['email' => 'stranger@example.com']])->assertStatus(202)->assertExactJson(['received' => true]);
        // No address where it should be.
        $this->postJson($address, ['email' => 'ada@example.com'])->assertStatus(422)->assertJsonPath('received', false);
        // A wrong address, or that of an automation that does not start with an event.
        $this->postJson('/hooks/automations/'.str_repeat('x', 40), ['customer' => ['email' => 'ada@example.com']])->assertNotFound();
        $other = Automation::query()->create(['name' => 'Welcome', 'trigger' => 'subscribed', 'steps' => []]);
        $this->postJson($other->webhookUrl(), ['email' => 'ada@example.com'])->assertNotFound();

        $event = SubscriberEvent::query()->sole();
        $this->assertSame([$ada->id, 'purchase', 'webhook', 'evt_1'], [$event->subscriber_id, $event->name, $event->source, $event->payload['id']]);

        $this->tick();
        $this->assertSame([$ada->id], $automation->runs()->pluck('subscriber_id')->all());
    }

    public function test_the_incoming_webhook_reads_a_form_too_and_leaves_out_data_that_is_too_large(): void
    {
        $automation = $this->afterPurchase();
        Subscriber::factory()->create(['email' => 'ada@example.com']);

        $this->post($automation->webhookUrl(), ['email' => 'ada@example.com', 'plan' => 'pro'])->assertStatus(202);
        $this->postJson($automation->webhookUrl(), ['email' => 'ada@example.com', 'blob' => str_repeat('x', 20_000)])->assertStatus(202);

        [$form, $large] = SubscriberEvent::query()->orderBy('id')->get()->all();
        $this->assertSame('pro', $form->payload['plan']);
        $this->assertNull($large->payload);
    }

    public function test_a_webhook_step_posts_a_signed_description_of_the_person_and_of_what_let_them_in(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response(['ok' => true], 200)]);
        $automation = $this->afterPurchase();
        $ada = Subscriber::factory()->create(['email' => 'ada@example.com', 'name' => 'Ada', 'status' => SubscriberStatus::Confirmed]);
        $ada->tags()->attach(Tag::factory()->create(['name' => 'Customer']));
        SubscriberEvent::query()->create(['subscriber_id' => $ada->id, 'name' => 'purchase', 'payload' => ['order' => 'A-1042'], 'source' => 'api']);

        $this->tick();

        $delivery = WebhookDelivery::query()->sole();
        Queue::assertPushed(CallWebhook::class, fn (CallWebhook $job): bool => $job->deliveryId === $delivery->id);
        (new CallWebhook($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame([WebhookDelivery::DELIVERED, 200, 1, 0], [$delivery->status, $delivery->response_code, $delivery->attempts, $delivery->step]);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($automation, $ada, $delivery): bool {
            $body = $request->body();
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('X-Newsletter-Signature')[0], $signature);

            $this->assertSame('https://hooks.example.com/crm', $request->url());
            $this->assertSame('POST', $request->method());
            // What the receiver does: sign "<time>.<body>" again with the secret, and compare.
            $this->assertTrue(hash_equals(hash_hmac('sha256', "{$signature[1]}.{$body}", $automation->signing_secret), $signature[2]));
            $this->assertSame((string) $delivery->id, $request->header('X-Newsletter-Delivery')[0]);
            $this->assertSame([
                'id' => $delivery->id,
                'type' => 'automation.webhook',
                'automation' => ['id' => $automation->id, 'name' => 'After purchase', 'step' => 1],
                'email' => 'ada@example.com',
                'name' => 'Ada',
                'status' => 'confirmed',
                'tags' => ['Customer'],
                'trigger' => ['type' => 'event', 'event' => 'purchase', 'data' => ['order' => 'A-1042']],
            ], [
                'id' => $request['id'],
                'type' => $request['type'],
                'automation' => $request['automation'],
                'email' => $request['subscriber']['email'],
                'name' => $request['subscriber']['name'],
                'status' => $request['subscriber']['status'],
                'tags' => $request['subscriber']['tags'],
                'trigger' => ['type' => $request['trigger']['type'], 'event' => $request['trigger']['event'], 'data' => $request['trigger']['data']],
            ]);
            $this->assertSame($ada->id, $request['subscriber']['id']);

            return true;
        });

        // The email after the webhook left as well: the sequence does not wait for the other side.
        Queue::assertPushed(SendNewsletterEmail::class, 1);
    }

    public function test_a_refusal_is_final_and_a_failure_is_tried_again(): void
    {
        Http::fake([
            'hooks.example.com/refuses' => Http::response('gone', 410),
            'hooks.example.com/busy' => Http::response('busy', 503),
            'hooks.example.com/silent' => fn () => throw new ConnectionException('Connection timed out'),
            'hooks.example.com/fine' => Http::response('ok', 200),
        ]);
        $automation = $this->afterPurchase();
        $subscriber = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $call = fn (string $path): WebhookDelivery => WebhookDelivery::query()->create(['automation_id' => $automation->id, 'subscriber_id' => $subscriber->id, 'step' => 0, 'url' => "https://hooks.example.com/{$path}"]);

        // 410: the other side said no. Not repeated.
        $refused = $call('refuses');
        $job = (new CallWebhook($refused->id))->withFakeQueueInteractions();
        $job->handle();
        $job->assertNotReleased();
        $this->assertSame([WebhookDelivery::FAILED, 410], [$refused->refresh()->status, $refused->response_code]);

        // 503: still pending, with what happened so far, and released to be tried again in a minute.
        $busy = $call('busy');
        $job = (new CallWebhook($busy->id))->withFakeQueueInteractions();
        $job->handle();
        $job->assertReleased(60);
        $this->assertSame([WebhookDelivery::PENDING, 503, 1], [$busy->refresh()->status, $busy->response_code, $busy->attempts]);

        // Nobody answers at all.
        $silent = $call('silent');
        $job = (new CallWebhook($silent->id))->withFakeQueueInteractions();
        $job->handle();
        $job->assertReleased(60);
        $this->assertSame('Connection timed out', $silent->refresh()->error);

        // A call already settled is not made twice.
        $done = $call('fine');
        (new CallWebhook($done->id))->handle();
        (new CallWebhook($done->id))->handle();
        $this->assertSame([WebhookDelivery::DELIVERED, 1], [$done->refresh()->status, $done->attempts]);
        // Three answers were received; the call nobody answered never became a response.
        Http::assertSentCount(3);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesThatMustNotBeCalled(): array
    {
        return [
            'this machine' => ['http://127.0.0.1:8000/admin'],
            'a cloud metadata service' => ['http://169.254.169.254/latest/meta-data/'],
            'a private network' => ['https://10.0.0.5/hook'],
            'IPv6 loopback' => ['http://[::1]/hook'],
            'this machine, written as IPv6' => ['http://[::ffff:127.0.0.1]/hook'],
            'a private address behind a NAT64 gateway' => ['http://[64:ff9b::a9fe:a9fe]/latest/meta-data/'],
            'a multicast address' => ['http://224.0.0.1/hook'],
            'a name that resolves to a private address' => ['https://intranet.example.com/hook'],
            'a name that cannot be found' => ['https://nowhere.example.com/hook'],
        ];
    }

    #[DataProvider('addressesThatMustNotBeCalled')]
    public function test_the_server_cannot_be_pointed_at_itself_or_at_the_network_around_it(string $url): void
    {
        WebhookTarget::resolveUsing(fn (string $host): array => $host === 'intranet.example.com' ? ['93.184.216.34', '192.168.1.20'] : []);
        $automation = $this->afterPurchase();
        $subscriber = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $delivery = WebhookDelivery::query()->create(['automation_id' => $automation->id, 'subscriber_id' => $subscriber->id, 'step' => 0, 'url' => $url]);

        (new CallWebhook($delivery->id))->handle();

        Http::assertNothingSent();
        $this->assertSame(WebhookDelivery::FAILED, $delivery->refresh()->status);
        $this->assertNotNull($delivery->error);
    }

    public function test_a_private_address_can_be_allowed_for_a_receiver_on_the_same_network(): void
    {
        config(['newsletter.automation_webhooks.allow_private' => true]);
        Http::fake(['*' => Http::response('ok', 200)]);
        $automation = $this->afterPurchase();
        $subscriber = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $delivery = WebhookDelivery::query()->create(['automation_id' => $automation->id, 'subscriber_id' => $subscriber->id, 'step' => 0, 'url' => 'http://10.0.0.5/hook']);

        (new CallWebhook($delivery->id))->handle();

        $this->assertSame(WebhookDelivery::DELIVERED, $delivery->refresh()->status);
    }

    public function test_the_builder_takes_an_event_and_a_webhook_and_refuses_what_makes_no_sense(): void
    {
        $this->actingAs(User::factory()->create());
        $tag = Tag::factory()->create();
        $valid = ['name' => 'Tell the CRM', 'trigger' => 'event', 'trigger_event' => ' Trial.Started ', 'webhook_email_path' => 'data.customer.email', 'steps' => [['type' => 'webhook', 'url' => 'https://hooks.example.com/crm']]];

        // No email at all: a webhook is enough to make an automation worth having.
        $this->post('/automations', $valid)->assertSessionHasNoErrors();
        $automation = Automation::query()->where('name', 'Tell the CRM')->sole();
        $this->assertSame(['event', 'trial.started', 'data.customer.email'], [$automation->trigger, $automation->trigger_event, $automation->webhook_email_path]);
        $this->assertSame(40, strlen((string) $automation->webhook_token));
        $this->assertSame(40, strlen((string) $automation->signing_secret));

        foreach ([
            'trigger_event' => ['trigger_event' => ''],
            'trigger_event ' => ['trigger_event' => 'two words'],
            'webhook_email_path' => ['webhook_email_path' => 'customer email'],
            'steps' => ['steps' => [['type' => 'webhook', 'url' => 'ftp://example.com/x']]],
            'steps ' => ['steps' => [['type' => 'webhook', 'url' => 'https://user:secret@example.com/x']]],
            'steps  ' => ['steps' => [['type' => 'webhook', 'url' => 'http://127.0.0.1/x']]],
            'steps   ' => ['steps' => [['type' => 'tag', 'action' => 'add', 'tag_id' => $tag->id]]],
        ] as $field => $change) {
            $this->post('/automations', ['name' => 'Another'] + $change + $valid)->assertSessionHasErrors(trim($field));
        }

        // Another trigger forgets what belonged to the event.
        $this->put("/automations/{$automation->id}", ['trigger' => 'subscribed'] + $valid)->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$automation->refresh()->trigger_event, $automation->webhook_email_path]);
    }

    public function test_the_address_and_the_secret_are_shown_to_who_can_change_automations_and_can_be_made_anew(): void
    {
        $automation = $this->afterPurchase();
        [$token, $secret] = [$automation->webhook_token, $automation->signing_secret];

        $this->actingAs($this->analyst());
        $this->get("/automations/{$automation->id}/edit")->assertInertia(fn (Assert $page) => $page->where('connections', null)->where('automation.trigger_event', 'purchase'));
        $this->post("/automations/{$automation->id}/rotate", ['secret' => 'webhook_token'])->assertForbidden();

        $this->actingAs(User::factory()->manager()->create());
        $this->get("/automations/{$automation->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->where('connections.webhook_url', $automation->webhookUrl())
            ->where('connections.signing_secret', $secret)
            ->where('eventsUrl', url('/api/v1/events')));

        // On while the automation is on: it is what one does when a secret has leaked.
        $this->post("/automations/{$automation->id}/rotate", ['secret' => 'webhook_token'])->assertSessionHas('success');
        $this->post("/automations/{$automation->id}/rotate", ['secret' => 'signing_secret'])->assertSessionHas('success');
        $this->post("/automations/{$automation->id}/rotate", ['secret' => 'name'])->assertSessionHasErrors('secret');

        $automation->refresh();
        $this->assertNotSame($token, $automation->webhook_token);
        $this->assertNotSame($secret, $automation->signing_secret);
        $this->postJson('/hooks/automations/'.$token, ['email' => 'ada@example.com'])->assertNotFound();

        // The audit log says that it happened, never the secret itself.
        $entries = Activity::query()->where('event', 'automations.secret-rotated')->get();
        $this->assertCount(2, $entries);
        $this->assertStringNotContainsString($automation->signing_secret, (string) json_encode($entries));
        $this->assertStringNotContainsString($automation->webhook_token, (string) json_encode(Activity::query()->get()));
    }

    public function test_the_api_describes_events_webhooks_and_their_calls(): void
    {
        $automation = $this->afterPurchase();
        WebhookDelivery::query()->create(['automation_id' => $automation->id, 'step' => 0, 'url' => 'https://hooks.example.com/crm', 'status' => WebhookDelivery::FAILED, 'response_code' => 410, 'error' => 'The other side answered 410.', 'attempts' => 1]);

        Sanctum::actingAs(User::factory()->manager()->create(), ['api']);
        $this->getJson("/api/v1/automations/{$automation->id}")
            ->assertJsonPath('data.trigger_event', 'purchase')
            ->assertJsonPath('data.webhook_email_path', 'email')
            ->assertJsonPath('data.webhook_url', $automation->webhookUrl())
            ->assertJsonPath('data.signing_secret', $automation->signing_secret)
            ->assertJsonPath('data.steps.0.type', 'webhook')
            ->assertJsonPath('data.steps.0.url', 'https://hooks.example.com/crm');
        $this->getJson("/api/v1/automations/{$automation->id}/deliveries?status=failed")->assertOk()->assertJsonPath('data.0.response_code', 410)->assertJsonPath('data.0.step', 1);

        $created = $this->postJson('/api/v1/automations', ['name' => 'From outside', 'trigger' => 'event', 'trigger_event' => 'booking_cancelled', 'steps' => [['type' => 'webhook', 'url' => 'https://hooks.example.com/bookings']]])
            ->assertCreated()->assertJsonPath('data.trigger_event', 'booking_cancelled');
        $this->assertNotNull($created->json('data.webhook_url'));

        // Who only looks does not get the secrets.
        Sanctum::actingAs($this->analyst(), ['api']);
        $this->getJson("/api/v1/automations/{$automation->id}")->assertOk()->assertJsonPath('data.webhook_url', null)->assertJsonPath('data.signing_secret', null);
    }

    public function test_events_follow_the_person_into_the_export_the_timeline_and_out_with_the_erasure(): void
    {
        $this->actingAs(User::factory()->create());
        $automation = $this->afterPurchase();
        $ada = Subscriber::factory()->create(['email' => 'ada@example.com', 'status' => SubscriberStatus::Confirmed]);
        $this->travel(1)->minutes();
        SubscriberEvent::query()->create(['subscriber_id' => $ada->id, 'name' => 'purchase', 'payload' => ['order' => 'A-1042'], 'source' => 'webhook']);
        $delivery = WebhookDelivery::query()->create(['automation_id' => $automation->id, 'subscriber_id' => $ada->id, 'step' => 0, 'url' => 'https://hooks.example.com/crm', 'status' => WebhookDelivery::DELIVERED]);

        $this->assertSame('A-1042', app(SubscriberPrivacy::class)->export($ada)['events'][0]['data']['order']);
        $this->get("/subscribers/{$ada->id}")->assertInertia(fn (Assert $page) => $page->where('timeline.0.type', 'event')->where('timeline.0.subject', 'purchase')->where('timeline.0.detail', 'webhook'));

        app(SubscriberPrivacy::class)->erase($ada);

        $this->assertSame(0, SubscriberEvent::query()->count());
        $this->assertNull($delivery->refresh()->subscriber_id);
    }

    public function test_old_events_and_calls_are_removed(): void
    {
        $automation = $this->afterPurchase();
        $subscriber = Subscriber::factory()->create();
        $event = fn () => SubscriberEvent::query()->create(['subscriber_id' => $subscriber->id, 'name' => 'purchase', 'source' => 'api']);
        $call = fn () => WebhookDelivery::query()->create(['automation_id' => $automation->id, 'step' => 0, 'url' => 'https://hooks.example.com/crm']);

        [$oldEvent, $oldCall] = [$event(), $call()];
        $this->travel(91)->days();
        [$newEvent, $newCall] = [$event(), $call()];

        $this->artisan('newsletter:prune-personal-data')->assertSuccessful();

        $this->assertSame([$newEvent->id], SubscriberEvent::query()->pluck('id')->all());
        $this->assertSame([$newCall->id], WebhookDelivery::query()->pluck('id')->all());
        $this->assertModelMissing($oldEvent);
        $this->assertModelMissing($oldCall);
    }
}
