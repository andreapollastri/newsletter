<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Public tags are the categories people see: each with a name for the public in the languages of the
 * pages, chosen at sign-up and left one by one — or all together — from the unsubscribe page.
 */
class PublicCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Settings::set('subscribe.public', true);
    }

    /**
     * @return array{Tag, Tag, Tag} Technology (named in Italian and English), Leisure (no names), an internal tag.
     */
    private function tags(): array
    {
        return [
            Tag::factory()->create(['name' => 'cat-tech', 'is_public' => true, 'public_names' => ['it' => 'Tecnologia', 'en' => 'Technology']]),
            Tag::factory()->create(['name' => 'Leisure', 'is_public' => true]),
            Tag::factory()->create(['name' => 'VIP customers']),
        ];
    }

    public function test_the_public_reads_the_name_written_for_their_language(): void
    {
        $this->tags();

        // Italian has its own name; French falls back on the English one; a tag with no names shows its own.
        $this->get('/subscribe?lang=it')->assertOk()->assertSeeInOrder(['Leisure', 'Tecnologia'])->assertDontSee('cat-tech')->assertDontSee('VIP customers');
        $this->get('/subscribe?lang=fr')->assertOk()->assertSeeInOrder(['Leisure', 'Technology'])->assertDontSee('Tecnologia');
    }

    public function test_the_page_follows_the_language_the_reader_picked_also_for_somebody_who_is_signed_in(): void
    {
        $member = User::factory()->create(['locale' => 'it']);
        $this->actingAs($member);

        // Without a choice, the language of the account; with one, the choice — remembered for the visit.
        $this->get('/subscribe')->assertOk()->assertSee('lang="it"', false)->assertSee('Iscriviti');
        $this->get('/subscribe?lang=es')->assertOk()->assertSee('lang="es"', false)->assertSee('Suscribirse');
        $this->get('/subscribe')->assertSee('lang="es"', false);

        // The application itself stays in the language of the account.
        $this->get('/tags')->assertInertia(fn (Assert $page) => $page->where('locale', 'it'));
    }

    public function test_a_public_tag_is_saved_with_its_names_and_a_tag_that_is_not_public_keeps_none(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/tags', ['name' => 'cat-tech', 'is_public' => true, 'public_names' => ['it' => ' Tecnologia ', 'en' => 'Technology', 'fr' => '', 'de' => null]])->assertSessionHasNoErrors();
        $tag = Tag::query()->where('name', 'cat-tech')->sole();
        $this->assertEquals(['it' => 'Tecnologia', 'en' => 'Technology'], $tag->public_names);
        $this->get('/tags')->assertInertia(fn (Assert $page) => $page->where('tags.data.0.is_public', true)->where('tags.data.0.public_names.it', 'Tecnologia'));

        // A language the pages do not have, or a name too long, is refused.
        $this->put("/tags/{$tag->id}", ['name' => 'cat-tech', 'is_public' => true, 'public_names' => ['xx' => 'Nope']])->assertSessionHasErrors('public_names');
        $this->put("/tags/{$tag->id}", ['name' => 'cat-tech', 'is_public' => true, 'public_names' => ['it' => str_repeat('a', 81)]])->assertSessionHasErrors('public_names.it');

        // No longer public, or a testing tag: the names go with it.
        $this->put("/tags/{$tag->id}", ['name' => 'cat-tech', 'is_public' => true, 'is_testing' => true, 'public_names' => ['it' => 'Tecnologia']])->assertSessionHasNoErrors();
        $this->assertSame([false, null], [$tag->refresh()->is_public, $tag->public_names]);
    }

    public function test_the_api_reads_and_writes_public_tags(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['api']);

        $id = $this->postJson('/api/v1/tags', ['name' => 'cat-tech', 'is_public' => true, 'public_names' => ['it' => 'Tecnologia']])
            ->assertCreated()->assertJsonPath('data.is_public', true)->assertJsonPath('data.public_names.it', 'Tecnologia')->json('data.id');

        $this->putJson("/api/v1/tags/{$id}", ['public_names' => ['it' => 'Tech', 'en' => 'Technology']])->assertOk()->assertJsonPath('data.public_names.en', 'Technology');
        $this->putJson("/api/v1/tags/{$id}", ['public_names' => ['zz' => 'Nope']])->assertUnprocessable();
        $this->putJson("/api/v1/tags/{$id}", ['is_testing' => true])->assertOk()->assertJsonPath('data.is_public', false)->assertJsonPath('data.public_names', []);
    }

    public function test_the_unsubscribe_page_offers_to_leave_single_categories_or_everything(): void
    {
        [$tech, $leisure, $internal] = $this->tags();
        $ada = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $ada->tags()->attach([$tech->id, $leisure->id, $internal->id]);
        // The email that brought her here was about technology.
        $message = Message::factory()->create();
        $message->tags()->attach($tech->id);
        $send = MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => $ada->id]);

        $page = $this->get(route('unsubscribe', $ada).'?message_send='.$send->id.'&lang=en')->assertOk()
            ->assertSee('Technology')->assertSee('Leisure')->assertDontSee('VIP customers')
            ->assertSee('Unsubscribe from everything');
        $this->assertMatchesRegularExpression('/value="'.$tech->id.'"\s+checked/', $page->getContent(), 'the category of the email is ticked');
        $this->assertDoesNotMatchRegularExpression('/value="'.$leisure->id.'"\s+checked/', $page->getContent());

        // Nothing ticked: sent back to choose. A tag people cannot see cannot be removed by posting its id.
        $this->post(route('unsubscribe.topics', $ada), [])->assertRedirect(route('unsubscribe', $ada))->assertSessionHasErrors('topics');
        $this->post(route('unsubscribe.topics', $ada), ['topics' => [$internal->id]])->assertSessionHasErrors('topics');

        $this->post(route('unsubscribe.topics', $ada), ['topics' => [$tech->id]])->assertOk()->assertViewIs('subscribe.topics-left')
            ->assertSee('You will no longer receive: Technology.')->assertSee('You still receive: Leisure.');

        $this->assertSame(SubscriberStatus::Confirmed, $ada->refresh()->status);
        $this->assertEqualsCanonicalizing(['Leisure', 'VIP customers'], $ada->tags()->pluck('name')->all());

        // Leaving everything is still one button away, and is what it says.
        $this->post(route('unsubscribe.confirm', $ada))->assertOk()->assertViewIs('subscribe.unsubscribed');
        $this->assertSame(SubscriberStatus::Unsubscribed, $ada->refresh()->status);
    }

    public function test_who_receives_no_category_or_is_not_subscribed_sees_the_plain_page(): void
    {
        [$tech] = $this->tags();
        $plain = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $gone = Subscriber::factory()->create(['status' => SubscriberStatus::Unsubscribed]);
        $gone->tags()->attach($tech->id);

        $this->get(route('unsubscribe', $plain))->assertOk()->assertSee('Confirm unsubscription')->assertDontSee('Technology');
        $this->get(route('unsubscribe', $gone))->assertOk()->assertSee('Confirm unsubscription')->assertDontSee('Technology');
        $this->post(route('unsubscribe.topics', $gone), ['topics' => [$tech->id]])->assertRedirect(route('unsubscribe', $gone));
        $this->assertSame(1, $gone->tags()->count());

        // The button of the mail program (RFC 8058) always means everything.
        $ada = Subscriber::factory()->create(['status' => SubscriberStatus::Confirmed]);
        $ada->tags()->attach($tech->id);
        $this->post(route('unsubscribe.oneClick', $ada))->assertNoContent();
        $this->assertSame(SubscriberStatus::Unsubscribed, $ada->refresh()->status);
    }

    public function test_pages_that_send_no_email_address_are_not_counted_all_together(): void
    {
        // Six people say why they left within the hour, each from their own connection: none is turned away.
        foreach (range(1, 6) as $person) {
            $subscriber = Subscriber::factory()->create(['status' => SubscriberStatus::Unsubscribed, 'unsubscribed_at' => now()]);

            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$person}"])
                ->post(route('unsubscribe.reason', $subscriber), ['reason' => array_key_first(Subscriber::unsubscribeReasons())])
                ->assertOk();
        }
    }
}
