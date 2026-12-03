<?php

namespace Tests\Feature;

use App\Jobs\SendNewsletterEmail;
use App\Mail\NewsletterMail;
use App\Models\Activity;
use App\Models\CustomField;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\SubscriberFieldValue;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Custom fields: what the organisation keeps about subscribers besides name and address.
 */
class CustomFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->manager()->create());
    }

    private function field(string $key, string $type, ?array $options = null): CustomField
    {
        return CustomField::query()->create(['key' => $key, 'label' => ucfirst($key), 'type' => $type, 'options' => $options]);
    }

    public function test_fields_are_managed_by_whoever_may_and_get_a_key_from_their_name(): void
    {
        $this->post('/fields', ['label' => 'Città di residenza', 'type' => 'text'])->assertSessionHasNoErrors();
        $this->post('/fields', ['label' => 'Città di residenza', 'type' => 'text'])->assertSessionHasNoErrors();
        $this->post('/fields', ['label' => '2nd address', 'type' => 'text']);
        $this->post('/fields', ['label' => 'Plan', 'type' => 'choice', 'options' => ['Free', ' Pro ']]);

        $this->assertSame(['citta_di_residenza', 'citta_di_residenza_2', 'f_2nd_address', 'plan'], CustomField::query()->orderBy('id')->pluck('key')->all());
        $this->assertSame(['Free', 'Pro'], CustomField::query()->where('key', 'plan')->sole()->options);

        $this->get('/fields')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('fields/index')
            ->has('fields', 4)
            ->where('fields.3.type', 'choice')
            ->where('fields.3.values_count', 0));

        $analyst = User::factory()->create();
        $analyst->assignSingleRole(Permissions::ANALYST);
        $this->actingAs($analyst)->get('/fields')->assertForbidden();
        $this->post('/fields', ['label' => 'Nope', 'type' => 'text'])->assertForbidden();
    }

    public function test_a_field_needs_a_known_type_and_choices_need_options(): void
    {
        $this->post('/fields', ['label' => 'X', 'type' => 'colour'])->assertSessionHasErrors('type');
        $this->post('/fields', ['label' => 'X', 'type' => 'choice'])->assertSessionHasErrors('options');
        $this->post('/fields', ['label' => 'X', 'type' => 'choices', 'options' => ['A', 'A']])->assertSessionHasErrors('options.0');
        $this->post('/fields', ['label' => 'X', 'type' => 'choices', 'options' => ['A|B']])->assertSessionHasErrors('options.0');
        $this->post('/fields', ['label' => 'X', 'type' => 'text', 'key' => 'Not A Key'])->assertSessionHasErrors('key');
        $this->post('/fields', ['label' => '', 'type' => 'text'])->assertSessionHasErrors('label');

        $this->assertSame(0, CustomField::query()->count());
    }

    public function test_the_type_and_key_never_change_and_an_option_in_use_cannot_be_removed(): void
    {
        $plan = $this->field('plan', 'choice', ['Free', 'Pro']);
        $topics = $this->field('topics', 'choices', ['News', 'Offers']);
        $subscriber = Subscriber::factory()->create();
        $subscriber->setFields(['plan' => 'Pro', 'topics' => ['Offers']]);

        $this->put("/fields/{$plan->id}", ['label' => 'Subscription plan', 'type' => 'text', 'key' => 'renamed', 'options' => ['Free', 'Pro', 'Team']])->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertSame(['Subscription plan', 'choice', 'plan', ['Free', 'Pro', 'Team']], [$plan->label, $plan->type, $plan->key, $plan->options]);

        $this->put("/fields/{$plan->id}", ['label' => 'Plan', 'options' => ['Free']])->assertSessionHasErrors('options');
        $this->put("/fields/{$topics->id}", ['label' => 'Topics', 'options' => ['News']])->assertSessionHasErrors('options');
        $this->put("/fields/{$topics->id}", ['label' => 'Topics', 'options' => ['Offers']])->assertSessionHasNoErrors();
    }

    public function test_deleting_a_field_deletes_its_values(): void
    {
        $city = $this->field('city', 'text');
        $this->field('age', 'number');
        Subscriber::factory()->create()->setFields(['city' => 'Milan', 'age' => 40]);

        $this->delete("/fields/{$city->id}")->assertSessionHas('success');

        $this->assertSame(1, SubscriberFieldValue::query()->count());
        $this->assertSame(1, Activity::query()->where('log_name', 'fields')->where('event', 'deleted')->count());
    }

    public function test_a_subscriber_is_saved_with_values_of_the_right_type(): void
    {
        $this->field('city', 'text');
        $this->field('age', 'number');
        $this->field('birthday', 'date');
        $this->field('vip', 'boolean');
        $this->field('plan', 'choice', ['Free', 'Pro']);
        $this->field('topics', 'choices', ['News', 'Offers', 'Events']);

        $this->post('/subscribers', ['email' => 'ada@example.com', 'status' => 'confirmed', 'tags' => [], 'fields' => [
            'city' => ' Milan ', 'age' => '36,5', 'birthday' => '1990-12-10', 'vip' => true, 'plan' => 'Pro', 'topics' => ['Offers', 'News'], 'unknown' => 'ignored',
        ]])->assertSessionHasNoErrors();

        $subscriber = Subscriber::query()->sole();
        $this->assertSame(['city' => 'Milan', 'age' => 36.5, 'birthday' => '1990-12-10', 'vip' => true, 'plan' => 'Pro', 'topics' => ['Offers', 'News']], $subscriber->fields());

        $this->get("/subscribers/{$subscriber->id}")->assertInertia(fn (Assert $page) => $page
            ->has('fields', 6)
            ->where('subscriber.fields.age', 36.5)
            ->where('subscriber.fields.vip', true)
            ->where('subscriber.fields.topics', ['Offers', 'News']));
        $this->get('/subscribers')->assertInertia(fn (Assert $page) => $page->has('fields', 6)->where('subscribers.data.0.fields.city', 'Milan'));

        // Empty clears a field, false is a value, the others are left as they are when not sent.
        $this->put("/subscribers/{$subscriber->id}", ['email' => 'ada@example.com', 'status' => 'confirmed', 'tags' => [], 'fields' => ['city' => '', 'vip' => false, 'topics' => null]])->assertSessionHasNoErrors();
        $this->assertSame(['age' => 36.5, 'birthday' => '1990-12-10', 'vip' => false, 'plan' => 'Pro'], $subscriber->fresh()->fields());
    }

    public function test_a_value_that_does_not_fit_its_field_is_refused_and_nothing_is_saved(): void
    {
        $this->field('age', 'number');
        $this->field('birthday', 'date');
        $this->field('plan', 'choice', ['Free', 'Pro']);
        $this->field('topics', 'choices', ['News']);

        foreach ([['age' => 'forty'], ['birthday' => '2026-02-30'], ['birthday' => '10/12/1990'], ['plan' => 'Enterprise'], ['topics' => ['News', 'Gossip']]] as $fields) {
            $this->post('/subscribers', ['email' => 'ada@example.com', 'status' => 'confirmed', 'tags' => [], 'fields' => $fields])
                ->assertSessionHasErrors('fields.'.array_key_first($fields));
        }

        $this->assertSame(0, Subscriber::query()->count());
    }

    public function test_a_file_brings_field_values_in_and_an_export_reads_back_the_same(): void
    {
        $this->field('city', 'text');
        $this->field('age', 'number');
        $this->field('vip', 'boolean');
        $this->field('topics', 'choices', ['News', 'Offers']);

        $csv = "email,name,city,age,vip,topics\nada@example.com,Ada,Milan,36,yes,News|Offers\ngrace@example.com,Grace,=Rome,old,no,\n";
        $this->post('/subscribers/import', ['file' => UploadedFile::fake()->createWithContent('people.csv', $csv)])->assertSessionHasNoErrors();

        $ada = Subscriber::query()->where('email', 'ada@example.com')->sole();
        $grace = Subscriber::query()->where('email', 'grace@example.com')->sole();
        $this->assertSame(['city' => 'Milan', 'age' => 36, 'vip' => true, 'topics' => ['News', 'Offers']], $ada->fields());
        $this->assertSame(['city' => '=Rome', 'vip' => false], $grace->fields(), 'the value that is not a number is left out, the rest of the row is kept');
        $this->assertSame(1, Activity::query()->where('event', 'subscribers.imported')->sole()->properties['invalid_values']);

        $export = $this->get('/subscribers/export')->streamedContent();
        $lines = array_map(str_getcsv(...), array_filter(explode("\n", ltrim($export, "\xEF\xBB\xBF"))));
        $this->assertSame(['city', 'age', 'vip', 'topics'], array_slice($lines[0], -4));
        $rows = collect(array_slice($lines, 1))->keyBy(0);
        $this->assertSame(['Milan', '36', '1', 'News|Offers'], array_slice($rows['ada@example.com'], -4));
        $this->assertSame(["'=Rome", '', '0', ''], array_slice($rows['grace@example.com'], -4), 'a value a spreadsheet would run as a formula is neutralised');
    }

    public function test_messages_use_fields_as_merge_tags_escaped_in_the_body_and_plain_in_the_subject(): void
    {
        Mail::fake();
        $this->field('city', 'text');
        $this->field('vip', 'boolean');
        $subscriber = Subscriber::factory()->confirmed()->create(['name' => null, 'email' => 'ada@example.com']);
        $subscriber->setFields(['city' => 'Reggio <Emilia>', 'vip' => true]);
        $message = Message::factory()->ready()->create([
            'subject' => 'News for {{field.city|your city}}',
            'html_content' => '<p>Hi {{name|there}}, {{ field.city }} · {{field.missing|n/a}} · {{field.vip}} · {{field.unknown}}.</p>',
        ]);
        $send = MessageSend::factory()->create(['message_id' => $message->id, 'subscriber_id' => $subscriber->id]);

        $this->app->call([new SendNewsletterEmail($send->id), 'handle']);

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => str_contains($mail->htmlContent, 'Hi there, Reggio &lt;Emilia&gt; · n/a · Yes · .')
            && $mail->emailSubject === 'News for Reggio <Emilia>');
    }
}
