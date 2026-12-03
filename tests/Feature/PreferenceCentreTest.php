<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Mail\PreferencesLink;
use App\Mail\SubscriptionConfirmation;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Services\MessageRenderer;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * What people do for themselves from the links of the emails they receive: no account, signed links.
 */
class PreferenceCentreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Public sign-up is off on a new installation: these tests are about it being on.
        Settings::set('subscribe.public', true);
    }

    public function test_the_sign_up_form_offers_the_public_topics_and_remembers_the_language(): void
    {
        Mail::fake();
        $news = Tag::factory()->create(['name' => 'News', 'is_public' => true]);
        $internal = Tag::factory()->create(['name' => 'VIP customers']);
        Tag::factory()->testing()->create(['name' => 'Testers', 'is_public' => true]);

        $this->get('/subscribe?lang=it')->assertOk()->assertSee('News')->assertDontSee('VIP customers')->assertDontSee('Testers')->assertSee('lang="it"', false);

        $this->post('/subscribe', ['email' => 'ada@example.com', 'locale' => 'it', 'topics' => [$news->id, $internal->id]])->assertViewIs('subscribe.pending');

        $subscriber = Subscriber::query()->where('email', 'ada@example.com')->sole();
        $this->assertSame(['it', SubscriberStatus::Pending], [$subscriber->locale, $subscriber->status]);
        $this->assertSame(['News'], $subscriber->tags()->pluck('name')->all(), 'a tag people cannot see cannot be chosen by posting its id');
        Mail::assertSent(SubscriptionConfirmation::class, fn (SubscriptionConfirmation $mail): bool => $mail->locale === 'it');
    }

    public function test_a_form_filled_in_by_a_program_gets_the_usual_answer_and_nothing_else(): void
    {
        Mail::fake();

        $this->post('/subscribe', ['email' => 'bot@example.com', 'website' => 'https://spam.example'])->assertViewIs('subscribe.pending');

        $this->assertDatabaseCount('subscribers', 0);
        Mail::assertNothingSent();
    }

    public function test_a_form_pasted_into_another_site_signs_people_up_the_same_way(): void
    {
        Mail::fake();

        $this->post('/subscribe/embedded', ['email' => 'ada@example.com', 'name' => 'Ada'])->assertViewIs('subscribe.pending');

        $this->assertSame(SubscriberStatus::Pending, Subscriber::query()->where('email', 'ada@example.com')->sole()->status);
        Mail::assertSent(SubscriptionConfirmation::class);
    }

    public function test_the_preferences_open_only_with_the_signed_link(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com']);

        $this->get($subscriber->preferencesUrl())->assertOk()->assertViewIs('subscribe.preferences')->assertSee('ada@example.com');
        $this->get($subscriber->preferencesUrl().'&lang=de')->assertOk()->assertViewIs('subscribe.preferences')->assertSee('lang="de"', false);

        $this->get("/preferences/{$subscriber->id}")->assertOk()->assertViewIs('subscribe.preferences-link')->assertDontSee('ada@example.com');
        $this->get("/preferences/{$subscriber->id}?signature=forged")->assertViewIs('subscribe.preferences-link');
        $this->post("/preferences/{$subscriber->id}", ['locale' => 'en'])->assertForbidden();
    }

    public function test_a_person_changes_name_language_topics_and_takes_a_break(): void
    {
        $this->travelTo('2026-12-03 10:00:00');

        [$news, $offers] = [Tag::factory()->create(['name' => 'News', 'is_public' => true]), Tag::factory()->create(['name' => 'Offers', 'is_public' => true])];
        $internal = Tag::factory()->create(['name' => 'VIP customers']);
        $hidden = Tag::factory()->create(['name' => 'Churn risk']);

        $subscriber = Subscriber::factory()->confirmed()->create(['name' => 'Ada']);
        $subscriber->tags()->sync([$news->id, $internal->id]);

        $this->get($subscriber->preferencesUrl())->assertSee('Offers')->assertDontSee('VIP customers');

        preg_match('/<form action="([^"]+)" method="POST">/', (string) $this->get($subscriber->preferencesUrl())->getContent(), $form);

        $this->post(html_entity_decode($form[1]), ['name' => 'Ada L.', 'locale' => 'fr', 'topics' => [$offers->id, $hidden->id], 'pause' => '30'])
            ->assertRedirect()
            ->assertSessionHas('saved');

        $subscriber->refresh();
        $this->assertSame(['Ada L.', 'fr', '2027-01-02'], [$subscriber->name, $subscriber->locale, $subscriber->paused_until->toDateString()]);
        $this->assertEqualsCanonicalizing(['Offers', 'VIP customers'], $subscriber->tags()->pluck('name')->all(), 'only the topics people can see are theirs to change');
    }

    public function test_a_paused_subscriber_receives_nothing_until_the_pause_ends(): void
    {
        $paused = Subscriber::factory()->confirmed()->create(['paused_until' => now()->addDays(10)]);
        $back = Subscriber::factory()->confirmed()->create(['paused_until' => now()->subDay()]);
        $message = Message::factory()->ready()->create();

        $this->assertEqualsCanonicalizing([$back->id], $message->targetSubscribers()->pluck('id')->all());

        $this->travel(11)->days();
        $this->assertEqualsCanonicalizing([$back->id, $paused->id], $message->targetSubscribers()->pluck('id')->all());
    }

    public function test_a_new_link_is_sent_to_who_is_on_the_list_and_the_page_says_the_same_to_everybody(): void
    {
        Mail::fake();
        $subscriber = Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com', 'locale' => 'es']);
        Subscriber::factory()->unsubscribed()->create(['email' => 'gone@example.com']);

        foreach (['ada@example.com', 'gone@example.com', 'nobody@example.com'] as $email) {
            $this->post('/preferences', ['email' => $email])->assertOk()->assertViewIs('subscribe.preferences-link')->assertViewHas('sent', true);
        }

        Mail::assertSentCount(1);
        Mail::assertSent(PreferencesLink::class, fn (PreferencesLink $mail): bool => $mail->hasTo('ada@example.com') && $mail->locale === 'es' && $mail->subscriber->is($subscriber));
    }

    public function test_who_leaves_can_say_why_and_only_right_after_leaving(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();

        $this->post("/unsubscribe/{$subscriber->id}/reason", ['reason' => 'too_many'])->assertOk();
        $this->assertNull($subscriber->refresh()->unsubscribe_reason, 'a reason is taken only from someone who has left');

        $this->post("/unsubscribe/{$subscriber->id}/confirm")->assertViewIs('subscribe.unsubscribed')->assertSee('too_many', false);
        $this->post("/unsubscribe/{$subscriber->id}/reason", ['reason' => 'made-up'])->assertSessionHasErrors('reason');
        $this->post("/unsubscribe/{$subscriber->id}/reason", ['reason' => 'too_many', 'comment' => 'Three a day'])->assertOk()->assertViewHas('thanked', true);

        $this->assertSame(['too_many', 'Three a day'], [$subscriber->refresh()->unsubscribe_reason, $subscriber->unsubscribe_comment]);

        $this->travel(2)->days();
        $this->post("/unsubscribe/{$subscriber->id}/reason", ['reason' => 'other'])->assertOk();
        $this->assertSame('too_many', $subscriber->refresh()->unsubscribe_reason);
    }

    public function test_a_message_can_be_read_on_the_web_with_its_signed_link_only(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create(['name' => 'Ada']);
        $message = Message::factory()->sent()->create(['html_content' => '<p>Hello {{name}}, <a href="https://example.com/offer">offer</a></p>']);
        $send = MessageSend::factory()->sent()->create(['message_id' => $message->id, 'subscriber_id' => $subscriber->id]);

        $response = $this->get(MessageRenderer::viewInBrowserUrl($send))->assertOk();

        $response->assertSee('Hello Ada', false)->assertSee('href="https://example.com/offer"', false)->assertDontSee('/track/', false);
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertDatabaseCount('message_opens', 0);

        $this->get("/view/{$send->id}")->assertForbidden();

        $pending = MessageSend::factory()->create(['message_id' => $message->id]);
        $this->get(MessageRenderer::viewInBrowserUrl($pending))->assertNotFound();
    }
}
