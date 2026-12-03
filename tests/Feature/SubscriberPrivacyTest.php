<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Models\Activity;
use App\Models\Bounce;
use App\Models\Consent;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Suppression;
use App\Models\Tag;
use App\Models\User;
use App\Services\SubscriberPrivacy;
use App\Support\Permissions;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Proof of consent, the suppression list, and the rights of access and erasure.
 */
class SubscriberPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function privacy(): SubscriberPrivacy
    {
        return app(SubscriberPrivacy::class);
    }

    public function test_a_confirmed_sign_up_leaves_proof_of_both_steps(): void
    {
        Mail::fake();

        $this->withHeader('User-Agent', 'Firefox on a laptop')->post('/subscribe', ['email' => 'ada@example.com', 'name' => 'Ada']);

        $subscriber = Subscriber::query()->where('email', 'ada@example.com')->sole();
        $pending = $subscriber->consents()->sole();
        $this->assertNull($pending->granted_at);
        $this->assertNotNull($pending->requested_at);
        $this->assertSame('127.0.0.1', $pending->request_ip);
        $this->assertSame('Firefox on a laptop', $pending->request_user_agent);
        $this->assertStringContainsString('double opt-in', (string) $pending->wording);

        $this->travel(5)->minutes();
        $this->withHeader('User-Agent', 'Mail app on a phone')->get('/subscribe/confirm/'.$subscriber->confirmation_token)->assertOk();

        $consent = $subscriber->consents()->sole();
        $this->assertSame('form', $consent->source);
        $this->assertTrue($consent->proof_captured);
        $this->assertTrue($consent->granted_at->gt($consent->requested_at));
        $this->assertSame('Mail app on a phone', $consent->user_agent);
        $this->assertNull($consent->revoked_at);
    }

    public function test_asking_twice_keeps_one_pending_request(): void
    {
        Mail::fake();

        $this->post('/subscribe', ['email' => 'ada@example.com']);
        $this->post('/subscribe', ['email' => 'ada@example.com']);

        $this->assertSame(1, Consent::query()->count());
    }

    public function test_unsubscribing_withdraws_the_consent_and_subscribing_again_gives_a_new_one(): void
    {
        Mail::fake();
        $this->post('/subscribe', ['email' => 'ada@example.com']);
        $subscriber = Subscriber::query()->sole();
        $this->get('/subscribe/confirm/'.$subscriber->confirmation_token);

        $this->post("/unsubscribe/{$subscriber->id}")->assertNoContent();

        $withdrawn = $subscriber->consents()->sole();
        $this->assertNotNull($withdrawn->revoked_at);
        $this->assertSame('link', $withdrawn->revoked_source);

        $this->post('/subscribe', ['email' => 'ada@example.com']);
        $this->get('/subscribe/confirm/'.$subscriber->fresh()->confirmation_token);

        $this->assertSame(2, $subscriber->consents()->count());
        $this->assertSame(1, $subscriber->consents()->whereNull('revoked_at')->whereNotNull('granted_at')->count());
    }

    public function test_people_added_by_the_organisation_have_a_consent_it_vouches_for(): void
    {
        $admin = User::factory()->create(['name' => 'Grace']);
        $this->actingAs($admin);

        $this->post('/subscribers', ['email' => 'ada@example.com', 'name' => 'Ada', 'status' => 'confirmed', 'tags' => []])->assertSessionHasNoErrors();

        $subscriber = Subscriber::query()->sole();
        $consent = $subscriber->consents()->sole();
        $this->assertSame('admin', $consent->source);
        $this->assertFalse($consent->proof_captured);
        $this->assertSame($admin->id, $consent->recorded_by);

        $this->get("/subscribers/{$subscriber->id}")->assertInertia(fn (Assert $page) => $page
            ->has('consents', 1)
            ->where('consents.0.source', 'admin')
            ->where('consents.0.recorded_by', 'Grace')
            ->where('can', ['export' => true, 'erase' => true]));

        // Someone added as pending has agreed to nothing yet.
        $this->post('/subscribers', ['email' => 'pending@example.com', 'status' => 'pending', 'tags' => []]);
        $this->assertSame(0, Subscriber::query()->where('email', 'pending@example.com')->sole()->consents()->count());

        $this->put("/subscribers/{$subscriber->id}", ['email' => 'ada@example.com', 'name' => 'Ada', 'status' => 'unsubscribed', 'tags' => []]);
        $this->assertSame('admin', $subscriber->consents()->sole()->revoked_source);
    }

    public function test_imports_and_the_api_say_where_the_consent_came_from(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post('/subscribers/import', ['file' => UploadedFile::fake()->createWithContent('people.csv', "email,name\nada@example.com,Ada\n")])->assertSessionHasNoErrors();
        $this->assertSame('import', Subscriber::query()->where('email', 'ada@example.com')->sole()->consents()->sole()->source);

        Sanctum::actingAs(User::factory()->create(), ['api']);
        $this->postJson('/api/subscribers', ['email' => 'grace@example.com', 'status' => 'confirmed'])->assertCreated();
        $this->assertSame('api', Subscriber::query()->where('email', 'grace@example.com')->sole()->consents()->sole()->source);
    }

    public function test_a_bounce_withdraws_the_consent_as_a_bounce(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();
        $this->assertSame(1, $subscriber->consents()->count());

        $subscriber->update(['status' => SubscriberStatus::Bounced]);

        $this->assertSame('bounce', $subscriber->consents()->sole()->revoked_source);
    }

    public function test_the_suppression_list_keeps_a_keyed_hash_not_the_address(): void
    {
        $entry = $this->privacy()->suppress('  Ada@Example.COM ', Suppression::MANUAL);

        $this->assertTrue($this->privacy()->isSuppressed('ada@example.com'));
        $this->assertFalse($this->privacy()->isSuppressed('grace@example.com'));
        $this->assertSame(64, strlen($entry->email_hash));
        $this->assertNotSame(hash('sha256', 'ada@example.com'), $entry->email_hash, 'a plain hash could be reversed with a list of addresses');
        $this->assertStringNotContainsStringIgnoringCase('ada@', (string) json_encode(DB::table('suppressions')->get()), 'the hash is hexadecimal, so "ada" alone could turn up in it by chance');
        $this->assertSame(64, strlen((string) Settings::get('privacy.suppression_key')));

        // Suppressing twice is one entry.
        $this->privacy()->suppress('ada@example.com', Suppression::COMPLAINT);
        $this->assertSame(1, Suppression::query()->count());
    }

    public function test_a_suppressed_address_cannot_be_added_imported_or_created_through_the_api(): void
    {
        $this->privacy()->suppress('ada@example.com', Suppression::COMPLAINT);
        $this->actingAs(User::factory()->create());

        $this->post('/subscribers', ['email' => 'Ada@example.com', 'status' => 'confirmed', 'tags' => []])->assertSessionHasErrors('email');

        $existing = Subscriber::factory()->create(['email' => 'grace@example.com']);
        $this->put("/subscribers/{$existing->id}", ['email' => 'ada@example.com', 'status' => 'confirmed', 'tags' => []])->assertSessionHasErrors('email');

        $this->post('/subscribers/import', ['file' => UploadedFile::fake()->createWithContent('people.csv', "email\nADA@example.com\nnew@example.com\n")]);
        $this->assertSame(['grace@example.com', 'new@example.com'], Subscriber::query()->orderBy('email')->pluck('email')->all());
        $this->assertSame(1, Activity::query()->where('event', 'subscribers.imported')->sole()->properties['suppressed']);

        Sanctum::actingAs(User::factory()->create(), ['api']);
        $this->postJson('/api/subscribers', ['email' => 'ada@example.com', 'status' => 'confirmed'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_only_the_person_can_come_back_by_subscribing_and_confirming(): void
    {
        Mail::fake();
        $this->privacy()->suppress('ada@example.com', Suppression::ERASED);

        $this->post('/subscribe', ['email' => 'ada@example.com'])->assertOk();
        $this->assertTrue($this->privacy()->isSuppressed('ada@example.com'), 'asking is not enough');

        $this->get('/subscribe/confirm/'.Subscriber::query()->sole()->confirmation_token);

        $this->assertFalse($this->privacy()->isSuppressed('ada@example.com'));
        $this->assertSame(SubscriberStatus::Confirmed, Subscriber::query()->sole()->status);
    }

    public function test_the_suppression_page_checks_adds_and_removes_addresses(): void
    {
        $manager = User::factory()->manager()->create(['name' => 'Grace']);
        $subscriber = Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com']);
        $this->actingAs($manager);

        $this->post('/suppression', ['email' => 'ada@example.com', 'reason' => 'complaint', 'note' => 'Phone call'])->assertSessionHasNoErrors();
        $this->post('/suppression', ['email' => 'ada@example.com', 'reason' => 'erased'])->assertSessionHasErrors('reason');

        $this->assertSame(SubscriberStatus::Unsubscribed, $subscriber->fresh()->status);
        $this->assertSame('complaint', $subscriber->consents()->sole()->revoked_source);

        $this->get('/suppression?check=ADA@example.com')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('suppression/index')
            ->has('entries.data', 1)
            ->where('entries.data.0.reason', 'complaint')
            ->where('entries.data.0.note', 'Phone call')
            ->where('entries.data.0.added_by', 'Grace')
            ->missing('entries.data.0.email')
            ->where('check.suppressed', true)
            ->where('check.fingerprint', fn (string $fingerprint): bool => strlen($fingerprint) === 12));
        $this->get('/suppression?check=someone@example.com')->assertInertia(fn (Assert $page) => $page->where('check.suppressed', false));

        $added = Activity::query()->where('event', 'suppression.added')->sole();
        $this->assertStringNotContainsString('ada@', (string) json_encode($added->toArray()));

        $this->delete('/suppression/'.Suppression::query()->sole()->id)->assertSessionHas('success');
        $this->assertFalse($this->privacy()->isSuppressed('ada@example.com'));
        $this->assertSame(1, Activity::query()->where('event', 'suppression.removed')->count());

        $analyst = User::factory()->create();
        $analyst->assignSingleRole(Permissions::ANALYST);
        $this->actingAs($analyst)->get('/suppression')->assertForbidden();
        $this->post('/suppression', ['email' => 'x@example.com', 'reason' => 'manual'])->assertForbidden();
    }

    /**
     * A subscriber with everything that can be held about a person.
     */
    private function personWithHistory(): Subscriber
    {
        $subscriber = Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com', 'name' => 'Ada Lovelace']);
        $subscriber->tags()->attach(Tag::factory()->create(['name' => 'Customers']));

        $send = MessageSend::factory()->create(['subscriber_id' => $subscriber->id, 'sent_at' => now(), 'opens_count' => 1, 'clicks_count' => 1]);
        MessageOpen::query()->create(['message_send_id' => $send->id, 'opened_at' => now(), 'ip_address' => '203.0.113.7', 'user_agent' => 'Apple Mail']);
        MessageClick::query()->create(['message_send_id' => $send->id, 'url' => 'https://example.com/pricing', 'clicked_at' => now(), 'ip_address' => '203.0.113.7', 'user_agent' => 'Safari']);
        Bounce::query()->create(['message_send_id' => $send->id, 'email' => 'ada@example.com', 'type' => 'soft', 'raw_message' => 'Mailbox of ada@example.com is full', 'detected_at' => now()]);

        return $subscriber;
    }

    public function test_everything_held_about_a_person_can_be_downloaded(): void
    {
        $subscriber = $this->personWithHistory();
        $this->actingAs(User::factory()->manager()->create());

        $response = $this->get("/subscribers/{$subscriber->id}/personal-data")->assertOk();

        $this->assertStringContainsString('attachment; filename="personal-data-ada-at-examplecom.json"', (string) $response->headers->get('Content-Disposition'));
        $data = $response->json();
        $this->assertSame('ada@example.com', $data['subscriber']['email']);
        $this->assertSame('Ada Lovelace', $data['subscriber']['name']);
        $this->assertSame(['Customers'], $data['tags']);
        $this->assertCount(1, $data['consents']);
        $this->assertSame('203.0.113.7', $data['messages'][0]['opens'][0]['ip_address']);
        $this->assertSame('https://example.com/pricing', $data['messages'][0]['clicks'][0]['url']);
        $this->assertSame('soft', $data['bounces'][0]['type']);

        $this->assertSame((string) $subscriber->id, (string) Activity::query()->where('event', 'subscribers.personal-data-exported')->sole()->subject_id);
    }

    public function test_erasing_removes_the_person_and_keeps_the_numbers(): void
    {
        $subscriber = $this->personWithHistory();
        $admin = User::factory()->create();
        $this->actingAs($admin);
        // An edit made earlier is in the audit log with the old and new name.
        $this->put("/subscribers/{$subscriber->id}", ['email' => 'ada@example.com', 'name' => 'Ada King', 'status' => 'confirmed', 'tags' => $subscriber->tags->modelKeys()]);

        $this->post("/subscribers/{$subscriber->id}/erase", ['email' => 'wrong@example.com'])->assertSessionHasErrors('email');
        $this->assertNotNull(Subscriber::query()->find($subscriber->id));

        $this->post("/subscribers/{$subscriber->id}/erase", ['email' => 'ada@example.com'])->assertRedirect('/subscribers');

        $this->assertNull(Subscriber::query()->find($subscriber->id));
        $row = DB::table('subscribers')->where('id', $subscriber->id)->sole();
        $this->assertSame("erased-{$subscriber->id}@erased.invalid", $row->email);
        $this->assertNull($row->name);
        $this->assertNotNull($row->erased_at);
        $this->assertNotNull($row->deleted_at);

        $this->assertSame(0, Consent::query()->count());
        $this->assertSame(0, DB::table('subscriber_tag')->count());
        $this->assertSame(0, Bounce::query()->count());
        $this->assertNull(MessageOpen::query()->sole()->ip_address);
        $this->assertNull(MessageOpen::query()->sole()->user_agent);
        $this->assertNull(MessageClick::query()->sole()->ip_address);

        // The message keeps its numbers.
        $send = MessageSend::query()->sole();
        $this->assertSame([1, 1], [$send->opens_count, $send->clicks_count]);
        $this->assertNotNull($send->sent_at);

        // Nothing in the database still names the person, the audit log included.
        foreach (['subscribers', 'activity_log', 'suppressions', 'message_opens', 'message_clicks', 'bounces'] as $table) {
            $dump = (string) json_encode(DB::table($table)->get());
            $this->assertStringNotContainsStringIgnoringCase('ada@example.com', $dump, $table);
            $this->assertStringNotContainsStringIgnoringCase('Lovelace', $dump, $table);
            $this->assertStringNotContainsStringIgnoringCase('Ada King', $dump, $table);
        }

        $entry = Activity::query()->where('event', 'subscribers.erased')->sole();
        $this->assertSame($admin->id, (int) $entry->causer_id);
        $this->assertSame(1, $entry->properties['messages_kept_for_statistics']);

        // The address cannot come back through the organisation.
        $this->assertSame(Suppression::ERASED, Suppression::query()->sole()->reason);
        $this->post('/subscribers', ['email' => 'ada@example.com', 'status' => 'confirmed', 'tags' => []])->assertSessionHasErrors('email');
    }

    public function test_access_and_erasure_need_their_own_permissions(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();

        // An Analyst reads everything and exports reports, but does not erase people.
        $analyst = User::factory()->create();
        $analyst->assignSingleRole(Permissions::ANALYST);
        $this->actingAs($analyst);
        $this->post("/subscribers/{$subscriber->id}/erase", ['email' => $subscriber->email])->assertForbidden();
        $this->get("/subscribers/{$subscriber->id}")->assertInertia(fn (Assert $page) => $page->where('can.erase', false));

        $this->assertNotNull($subscriber->fresh());
    }
}
