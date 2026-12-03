<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Jobs\SendNewsletterEmail;
use App\Mail\NewsletterMail;
use App\Models\Activity;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\AbTest;
use App\Services\MessageCompletionService;
use App\Services\MessageDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A/B test of the subject: a test group split between the subjects, then the winner to the rest.
 */
class AbTestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    /**
     * A message ready to go to `$audience` people, testing "B subject" on 20% of them for 4 hours.
     *
     * @param  array<string, mixed>  $test
     */
    private function messageWithTest(int $audience, array $test = []): Message
    {
        Subscriber::factory()->confirmed()->count($audience)->create();

        return Message::factory()->ready()->create(['subject' => 'A subject', 'ab_test' => AbTest::normalise($test + ['enabled' => true, 'variants' => [['subject' => 'B subject']], 'sample_percent' => 20, 'metric' => 'opens', 'hours' => 4])]);
    }

    public function test_the_composer_saves_a_test_and_refuses_one_that_makes_no_sense(): void
    {
        $message = Message::factory()->withTemplate()->create();
        $payload = ['campaign_id' => $message->campaign_id, 'template_id' => $message->template_id, 'subject' => 'A', 'html_content' => '<p>x</p>', 'status' => 'draft'];

        $this->put("/messages/{$message->id}", $payload + ['ab_test' => ['enabled' => true, 'variants' => [['subject' => '']], 'sample_percent' => 20, 'hours' => 4]])->assertSessionHasErrors('ab_test.variants');
        $this->put("/messages/{$message->id}", $payload + ['ab_test' => ['enabled' => true, 'variants' => [['subject' => 'B']], 'sample_percent' => 80, 'hours' => 100]])->assertSessionHasErrors(['ab_test.sample_percent', 'ab_test.hours']);

        $this->put("/messages/{$message->id}", $payload + ['ab_test' => ['enabled' => true, 'variants' => [['subject' => ' B '], ['subject' => 'C']], 'sample_percent' => 30, 'metric' => 'clicks', 'hours' => 6, 'winner' => 'B']])->assertSessionHasNoErrors();

        $test = $message->refresh()->ab_test;
        $this->assertSame([['key' => 'B', 'subject' => 'B'], ['key' => 'C', 'subject' => 'C']], $test['variants']);
        $this->assertSame([30, 'clicks', 6, null], [$test['sample_percent'], $test['metric'], $test['hours'], $test['winner']], 'a winner cannot be written from outside');

        $this->put("/messages/{$message->id}", $payload + ['ab_test' => ['enabled' => false, 'variants' => [['subject' => 'B']]]])->assertSessionHasNoErrors();
        $this->assertNull($message->refresh()->ab_test);
    }

    public function test_sending_serves_the_test_group_split_evenly_and_keeps_the_rest_waiting(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $message = $this->messageWithTest(200);

        $queued = app(MessageDispatchService::class)->dispatch($message);

        $this->assertSame(40, $queued);
        $this->assertSame(['A' => 20, 'B' => 20], MessageSend::query()->where('message_id', $message->id)->get()->countBy('variant')->sortKeys()->all());
        $this->assertSame(40, MessageSend::query()->distinct()->count('subscriber_id'));
        $this->assertTrue($message->refresh()->isTestingVariants());

        // The test group has been served: the message is not over, most of the audience is still to come.
        MessageSend::query()->update(['sent_at' => now()]);
        $this->assertFalse(app(MessageCompletionService::class)->completeIfFinished($message));
        $this->assertSame(MessageStatus::Sending, $message->refresh()->status);
    }

    public function test_each_variant_goes_out_with_its_own_subject(): void
    {
        Mail::fake();
        $message = $this->messageWithTest(0);
        $message->update(['status' => MessageStatus::Sending, 'ab_test' => ['started_at' => now()->toIso8601String()] + $message->ab_test]);

        foreach (['A', 'B'] as $variant) {
            $send = MessageSend::factory()->create(['message_id' => $message->id, 'variant' => $variant, 'subscriber_id' => Subscriber::factory()->confirmed()->create()]);
            $this->app->call([new SendNewsletterEmail($send->id), 'handle']);
        }

        $this->assertEqualsCanonicalizing(['A subject', 'B subject'], Mail::sent(NewsletterMail::class)->pluck('emailSubject')->all());
    }

    public function test_when_the_time_is_up_the_better_subject_goes_to_everybody_else(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $message = $this->messageWithTest(200);
        app(MessageDispatchService::class)->dispatch($message);

        MessageSend::query()->update(['sent_at' => now()]);
        MessageSend::query()->where('variant', 'A')->limit(4)->get()->each->update(['opens_count' => 1]);
        MessageSend::query()->where('variant', 'B')->limit(9)->get()->each->update(['opens_count' => 2, 'clicks_count' => 1]);

        $standings = collect(app(AbTest::class)->standings($message))->keyBy('key');
        $this->assertSame([20.0, 45.0, true], [$standings['A']['rate'], $standings['B']['rate'], $standings['B']['leading']]);

        // Too early: nothing is decided.
        $this->travel(3)->hours();
        $this->artisan('newsletter:decide-ab-tests')->assertSuccessful();
        $this->assertNull($message->refresh()->ab_test['winner']);

        $this->travel(2)->hours();
        $this->artisan('newsletter:decide-ab-tests')->assertSuccessful();

        $message->refresh();
        $this->assertSame(['B', 'schedule'], [$message->ab_test['winner'], $message->ab_test['decided_by']]);
        $this->assertSame(160, MessageSend::query()->where('message_id', $message->id)->whereNull('sent_at')->where('variant', 'B')->count());
        $this->assertSame(200, MessageSend::query()->distinct()->count('subscriber_id'), 'nobody receives the message twice');
        $this->assertSame('B', Activity::query()->where('event', 'messages.ab-test-decided')->sole()->properties['winner']);

        // Run again: nothing more to decide, nothing more to send.
        $this->artisan('newsletter:decide-ab-tests')->assertSuccessful();
        $this->assertSame(200, MessageSend::query()->count());
    }

    public function test_a_tie_goes_to_the_subject_the_message_already_had_and_clicks_can_be_the_measure(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $message = $this->messageWithTest(100, ['metric' => 'clicks']);
        app(MessageDispatchService::class)->dispatch($message);
        MessageSend::query()->update(['sent_at' => now(), 'opens_count' => 1]);

        $tests = app(AbTest::class);
        $this->assertTrue(collect($tests->standings($message))->firstWhere('key', 'A')['leading']);

        MessageSend::query()->where('variant', 'B')->limit(2)->get()->each->update(['clicks_count' => 1]);
        $this->assertTrue(collect($tests->standings($message))->firstWhere('key', 'B')['leading']);
    }

    public function test_a_person_can_pick_the_winner_and_a_test_set_to_wait_does_not_decide_by_itself(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $message = $this->messageWithTest(100, ['automatic' => false]);
        app(MessageDispatchService::class)->dispatch($message);
        MessageSend::query()->update(['sent_at' => now()]);

        $this->travel(10)->hours();
        $this->artisan('newsletter:decide-ab-tests')->assertSuccessful();
        $this->assertNull($message->refresh()->ab_test['winner']);

        $this->get("/messages/{$message->id}")->assertInertia(fn (Assert $page) => $page->has('variants', 2)->where('variants.0.key', 'A')->where('test.winner', null));
        $this->post("/messages/{$message->id}/ab-winner", ['variant' => 'D'])->assertSessionHas('error');
        $this->post("/messages/{$message->id}/ab-winner", ['variant' => 'A'])->assertSessionHas('success');

        $this->assertSame(['A', 'person'], [$message->refresh()->ab_test['winner'], $message->ab_test['decided_by']]);
        $this->assertSame(80, MessageSend::query()->whereNull('sent_at')->where('variant', 'A')->count());
        $this->post("/messages/{$message->id}/ab-winner", ['variant' => 'B'])->assertSessionHas('error');

        $this->actingAs(User::factory()->editor()->create())->post("/messages/{$message->id}/ab-winner", ['variant' => 'B'])->assertForbidden();
    }

    public function test_an_audience_too_small_for_a_test_just_receives_the_message(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $message = $this->messageWithTest(60);

        $this->assertSame(60, app(MessageDispatchService::class)->dispatch($message));

        $this->assertSame(['A', 'too_small'], [$message->refresh()->ab_test['winner'], $message->ab_test['decided_by']]);
        $this->assertSame(60, MessageSend::query()->where('variant', 'A')->count());
        $this->assertFalse($message->isTestingVariants());
    }

    public function test_stopping_a_message_during_its_test_closes_the_test_and_the_message(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        $message = $this->messageWithTest(100);
        app(MessageDispatchService::class)->dispatch($message);
        MessageSend::query()->limit(5)->get()->each->update(['sent_at' => now()]);

        $this->post("/messages/{$message->id}/cancel")->assertSessionHas('success');

        $message->refresh();
        $this->assertSame([MessageStatus::Sent, 'stopped', 5], [$message->status, $message->ab_test['decided_by'], $message->sends()->count()]);
        $this->assertNotNull($message->cancelled_at);
    }
}
