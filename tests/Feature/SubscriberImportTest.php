<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Jobs\RunSubscriberImport;
use App\Mail\SubscriptionConfirmation;
use App\Models\Activity;
use App\Models\DataTransfer;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Services\SubscriberPrivacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\ImportsSubscribers;
use Tests\TestCase;

/**
 * Importing subscribers from a file. The rules of the import are the ones people's consent depends
 * on: each has its own test.
 */
class SubscriberImportTest extends TestCase
{
    use ImportsSubscribers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->actingAs(User::factory()->manager()->create(['name' => 'Mara']));
    }

    public function test_an_upload_reads_the_header_guesses_the_columns_and_adds_nobody(): void
    {
        $this->post('/imports', ['file' => UploadedFile::fake()->createWithContent('people.csv', "Indirizzo email;Nome;Etichette;Note\nada@example.com;Ada;news;x\ngrace@example.com;Grace;;y\n")])->assertRedirect();

        $import = DataTransfer::query()->sole();
        $this->assertSame([DataTransfer::UPLOADED, 2, ['Indirizzo email', 'Nome', 'Etichette', 'Note']], [$import->status, $import->total_rows, $import->columns]);
        $this->assertSame([0 => 'email', 1 => 'name', 2 => 'tags'], $import->options['mapping']);
        $this->assertSame(0, Subscriber::query()->count());

        $this->get("/imports/{$import->id}")->assertInertia(fn (Assert $page) => $page->component('imports/show')->where('import.status', 'uploaded')->where('import.report.sample.0.1', 'Ada'));
    }

    public function test_files_that_are_not_tables_of_people_are_refused(): void
    {
        $this->post('/imports', ['file' => UploadedFile::fake()->createWithContent('people.csv', '')])->assertSessionHasErrors('file');
        $this->post('/imports', ['file' => UploadedFile::fake()->create('people.pdf', 10, 'application/pdf')])->assertSessionHasErrors('file');
        $this->post('/imports', ['file' => UploadedFile::fake()->create('huge.csv', 10241)])->assertSessionHasErrors('file');

        $this->assertSame(0, DataTransfer::query()->count());
    }

    public function test_a_trial_run_says_what_the_file_would_do_and_writes_nothing(): void
    {
        Mail::fake();
        Subscriber::factory()->confirmed()->create(['email' => 'known@example.com', 'name' => 'Old name']);

        $import = $this->importFile("email,name,tags\nnew@example.com,New,vip\nknown@example.com,New name,\nnot-an-address,X,\nNEW@example.com,Again,\n", ['status' => 'pending'], start: false);

        $this->assertSame(DataTransfer::CHECKED, $import->status);
        $this->assertSame([1, 1, 1, 1, ['vip'], true], [$import->report['created'], $import->report['updated'], $import->report['invalid'], $import->report['duplicates'], $import->report['new_tags'], $import->report['trial']]);
        $this->assertSame([4, 'not-an-address'], [$import->report['left_out'][0]['line'], $import->report['left_out'][0]['email']]);

        $this->assertSame(['known@example.com'], Subscriber::query()->pluck('email')->all());
        $this->assertSame('Old name', Subscriber::query()->sole()->name);
        $this->assertSame(0, Tag::query()->count());
        Mail::assertNothingQueued();
    }

    public function test_the_address_column_must_be_chosen_once_and_confirmed_people_need_a_stated_basis(): void
    {
        $this->post('/imports', ['file' => UploadedFile::fake()->createWithContent('people.csv', "a,b\nada@example.com,Ada\n")]);
        $import = DataTransfer::query()->sole();
        $options = ['existing' => 'update', 'status' => 'pending', 'tag_ids' => []];

        $this->put("/imports/{$import->id}", $options + ['mapping' => [0 => '', 1 => 'name']])->assertSessionHasErrors('mapping');
        $this->put("/imports/{$import->id}", $options + ['mapping' => [0 => 'email', 1 => 'email']])->assertSessionHasErrors('mapping');
        $this->put("/imports/{$import->id}", $options + ['mapping' => [0 => 'email', 1 => 'password']])->assertSessionHasErrors('mapping.1');
        $this->put("/imports/{$import->id}", ['status' => 'confirmed', 'basis' => 'trust me'] + $options + ['mapping' => [0 => 'email']])->assertSessionHasErrors('basis');
        $this->post("/imports/{$import->id}/start")->assertSessionHas('error');

        $this->assertSame(DataTransfer::UPLOADED, $import->refresh()->status);
    }

    public function test_people_come_in_pending_and_are_asked_to_confirm_unless_a_basis_is_stated(): void
    {
        Mail::fake();

        $this->importFile("email,name,locale\nada@example.com,Ada,it\n", ['status' => 'pending']);

        $ada = Subscriber::query()->where('email', 'ada@example.com')->sole();
        $this->assertSame([SubscriberStatus::Pending, 'it', null], [$ada->status, $ada->locale, $ada->confirmed_at]);
        $this->assertNotNull($ada->confirmation_token);
        $this->assertSame(0, $ada->consents()->whereNotNull('granted_at')->count());
        Mail::assertQueued(SubscriptionConfirmation::class, fn (SubscriptionConfirmation $mail): bool => $mail->hasTo('ada@example.com') && $mail->locale === 'it');

        $import = $this->importFile("email\ngrace@example.com\n", ['status' => 'confirmed', 'basis' => 'Customers who ticked the newsletter box at checkout.']);

        $grace = Subscriber::query()->where('email', 'grace@example.com')->sole();
        $consent = $grace->consents()->sole();
        $this->assertSame(SubscriberStatus::Confirmed, $grace->status);
        $this->assertSame(['import', 'Customers who ticked the newsletter box at checkout.', $import->created_by, false], [$consent->source, $consent->wording, $consent->recorded_by, $consent->proof_captured]);
        Mail::assertQueuedCount(1);
    }

    public function test_an_import_never_brings_back_who_left_bounced_was_deleted_or_is_suppressed(): void
    {
        $left = Subscriber::factory()->unsubscribed()->create(['email' => 'left@example.com', 'name' => 'Left']);
        $bounced = Subscriber::factory()->bounced()->create(['email' => 'bounced@example.com']);
        Subscriber::factory()->create(['email' => 'gone@example.com'])->delete();
        app(SubscriberPrivacy::class)->suppress('never@example.com', 'manual');

        $import = $this->importFile("Email;Nome;Tags\nnew@example.com;New Person;news, vip\nLEFT@example.com;Left again;news\nbounced@example.com;;\ngone@example.com;Gone;\nnever@example.com;Never;\n");

        $this->assertSame(DataTransfer::DONE, $import->status);
        $this->assertSame([1, 2, 2, 1, 1, 2], [$import->report['created'], $import->report['updated'], $import->report['not_resubscribed'], $import->report['deleted'], $import->report['suppressed'], $import->report['left_out_total']]);

        $this->assertSame([SubscriberStatus::Unsubscribed, 'Left again'], [$left->refresh()->status, $left->name], 'details are updated, the status is theirs');
        $this->assertSame(['news'], $left->tags()->pluck('name')->all());
        $this->assertSame(SubscriberStatus::Bounced, $bounced->refresh()->status);
        $this->assertTrue(Subscriber::withTrashed()->where('email', 'gone@example.com')->sole()->trashed());
        $this->assertDatabaseMissing('subscribers', ['email' => 'never@example.com']);
        $this->assertEqualsCanonicalizing(['news', 'vip'], Subscriber::query()->where('email', 'new@example.com')->sole()->tags()->pluck('name')->all());

        $leftOut = (string) $this->get("/imports/{$import->id}/left-out")->assertOk()->streamedContent();
        $this->assertStringContainsString('gone@example.com', $leftOut);
        $this->assertStringContainsString('never@example.com', $leftOut);
        $this->assertSame(1, Activity::query()->where('event', 'subscribers.imported')->sole()->properties['created']);
    }

    public function test_people_already_on_the_list_can_be_left_untouched_and_everyone_can_get_a_tag(): void
    {
        $known = Subscriber::factory()->confirmed()->create(['email' => 'known@example.com', 'name' => 'Known']);
        $tag = Tag::factory()->create(['name' => 'Fair 2026']);

        $import = $this->importFile("email,name\nknown@example.com,Changed\nnew@example.com,New\n", ['existing' => 'skip', 'tag_ids' => [$tag->id]]);

        $this->assertSame([1, 0, 1], [$import->report['created'], $import->report['updated'], $import->report['unchanged']]);
        $this->assertSame(['Known', 0], [$known->refresh()->name, $known->tags()->count()]);
        $this->assertSame(['Fair 2026'], Subscriber::query()->where('email', 'new@example.com')->sole()->tags()->pluck('name')->all());
    }

    public function test_an_excel_file_and_a_file_in_an_old_encoding_are_read_like_any_other(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'people').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['email', 'name']));
        $writer->addRow(Row::fromValues(['ada@example.com', 'Ada']));
        $writer->close();

        $this->importFile((string) file_get_contents($path), name: 'people.xlsx');
        $this->importFile(mb_convert_encoding("email;name\njose@example.com;José Müller\n", 'Windows-1252', 'UTF-8'));

        $this->assertSame(['Ada', 'José Müller'], Subscriber::query()->orderBy('email')->pluck('name')->all());
    }

    public function test_an_import_runs_in_the_background_and_its_page_follows_it(): void
    {
        Queue::fake([RunSubscriberImport::class]);

        $import = $this->importFile("email\nada@example.com\n");

        $this->assertSame(DataTransfer::QUEUED, $import->status);
        Queue::assertPushed(RunSubscriberImport::class, fn (RunSubscriberImport $job): bool => $job->transferId === $import->id);
        $this->assertSame(0, Subscriber::query()->count());
        $this->post("/imports/{$import->id}/start")->assertSessionHas('error');
        $this->delete("/imports/{$import->id}")->assertStatus(409);

        app()->call([new RunSubscriberImport($import->id), 'handle']);

        $this->assertSame([DataTransfer::DONE, 1, 1], [$import->refresh()->status, $import->processed_rows, Subscriber::query()->count()]);
        $this->assertSame(1, $import->creator->notifications()->count());
    }

    public function test_an_import_can_be_undone_for_the_people_nobody_has_written_to_yet(): void
    {
        $known = Subscriber::factory()->confirmed()->create(['email' => 'known@example.com']);
        $import = $this->importFile("email\nknown@example.com\nada@example.com\ngrace@example.com\n");

        MessageSend::factory()->sent()->create(['subscriber_id' => Subscriber::query()->where('email', 'grace@example.com')->value('id')]);

        $this->post("/imports/{$import->id}/undo")->assertSessionHas('success');

        $this->assertSame(DataTransfer::UNDONE, $import->refresh()->status);
        $this->assertEquals(['removed' => 1, 'kept' => 1], $import->report['undo']);
        $this->assertEqualsCanonicalizing(['known@example.com', 'grace@example.com'], Subscriber::withTrashed()->pluck('email')->all());
        $this->assertSame(2, DB::table('consents')->count(), 'the consent of who was removed goes with them');
        $this->assertNotNull($known->fresh());
        $this->post("/imports/{$import->id}/undo")->assertStatus(409);
    }

    public function test_importing_the_same_file_twice_adds_nobody_twice_and_the_page_says_it_was_already_imported(): void
    {
        $first = $this->importFile("email\nada@example.com\n");
        $second = $this->importFile("email\nada@example.com\n", start: false);

        $this->assertSame($first->file_hash, $second->file_hash);
        $this->assertSame([0, 1], [$second->report['created'], $second->report['updated']]);
        $this->get("/imports/{$second->id}")->assertInertia(fn (Assert $page) => $page->where('earlier', $first->finished_at->toIso8601String()));
    }

    public function test_importing_needs_its_permission(): void
    {
        $import = $this->importFile("email\nada@example.com\n", start: false);

        $this->actingAs(User::factory()->editor()->create());

        $this->get('/imports')->assertForbidden();
        $this->post('/imports', ['file' => UploadedFile::fake()->createWithContent('people.csv', "email\nx@example.com\n")])->assertForbidden();
        $this->get("/imports/{$import->id}")->assertForbidden();
        $this->post("/imports/{$import->id}/start")->assertForbidden();
        $this->post("/imports/{$import->id}/undo")->assertForbidden();
    }
}
