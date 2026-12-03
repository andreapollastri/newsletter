<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Models\Activity;
use App\Models\Campaign;
use App\Models\CustomField;
use App\Models\Message;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Services\ConfigurationBundle;
use App\Support\SegmentRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

/**
 * Moving the set-up between installations as one file.
 */
class ConfigurationBundleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->actingAs(User::factory()->create());
    }

    /**
     * An installation with a bit of everything, exported; returns the bundle as an upload.
     */
    private function bundleOfAFullInstallation(): UploadedFile
    {
        $vip = Tag::factory()->create(['name' => 'VIP', 'is_public' => true]);
        CustomField::create(['key' => 'plan', 'label' => 'Plan', 'type' => 'choice', 'options' => ['Free', 'Pro'], 'position' => 1]);
        Segment::create(['name' => 'Paying VIPs', 'rules' => SegmentRules::normalise(['match' => 'all', 'rules' => [['field' => 'tag', 'operator' => 'has', 'value' => $vip->id], ['field' => 'field:plan', 'operator' => 'is', 'value' => 'Pro']]])]);
        $template = Template::factory()->create(['name' => 'Monthly', 'html_content' => '<html><body>{{body}}</body></html>']);
        $campaign = Campaign::factory()->create(['name' => 'Digest']);
        $message = Message::factory()->sent()->create(['campaign_id' => $campaign->id, 'template_id' => $template->id, 'subject' => 'March digest', 'preheader' => 'News', 'html_content' => '<p>Hello</p>', 'segment_id' => Segment::query()->value('id')]);
        $message->tags()->attach($vip);
        Subscriber::factory()->confirmed()->create(['email' => 'ada@example.com']);

        $response = $this->get('/settings/transfer/export?parts[]=tags&parts[]=fields&parts[]=segments&parts[]=templates&parts[]=campaigns')->assertOk();

        return UploadedFile::fake()->createWithContent('setup.zip', (string) file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    private function emptyTheInstallation(): void
    {
        Message::query()->forceDelete();
        Campaign::query()->forceDelete();
        Segment::query()->delete();
        Template::query()->forceDelete();
        CustomField::query()->delete();
        Tag::query()->forceDelete();
    }

    public function test_a_bundle_holds_the_set_up_with_a_manifest_and_no_people(): void
    {
        $upload = $this->bundleOfAFullInstallation();

        $zip = new ZipArchive;
        $zip->open($upload->getRealPath());
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $everything = implode('', array_map(fn (int $index): string => (string) $zip->getFromIndex($index), range(0, $zip->numFiles - 1)));

        $this->assertSame([ConfigurationBundle::FORMAT, 1], [$manifest['format'], $manifest['schema']]);
        $this->assertSame(['tags.json', 'fields.json', 'segments.json', 'templates.json', 'campaigns.json'], array_keys($manifest['files']));
        $this->assertSame(hash('sha256', (string) $zip->getFromName('tags.json')), $manifest['files']['tags.json']['sha256']);
        $this->assertStringNotContainsString('ada@example.com', $everything);
        $this->assertStringNotContainsString(Tag::query()->value('id'), $everything, 'ids mean nothing elsewhere: tags travel by name');
        $this->assertSame('VIP', json_decode((string) $zip->getFromName('segments.json'), true)[0]['rules']['rules'][0]['value']);
        $this->assertSame(1, Activity::query()->where('event', 'data.bundle-exported')->count());
    }

    public function test_a_bundle_rebuilds_the_set_up_elsewhere_with_messages_as_drafts(): void
    {
        Queue::fake();
        $upload = $this->bundleOfAFullInstallation();
        $this->emptyTheInstallation();

        $this->post('/settings/transfer', ['file' => $upload])->assertSessionHasNoErrors();
        $this->get('/settings/transfer')->assertInertia(fn (Assert $page) => $page
            ->where('pending.file', 'setup.zip')
            ->where('pending.parts.tags', ['total' => 1, 'new' => 1, 'existing' => 0])
            ->where('pending.parts.campaigns.new', 1));
        $this->assertSame(0, Tag::query()->count(), 'looking inside brings nothing in');

        $this->post('/settings/transfer/apply', ['existing' => 'skip'])->assertSessionHas('success');

        $tag = Tag::query()->sole();
        $segment = Segment::query()->sole();
        $message = Message::query()->sole();

        $this->assertSame(['VIP', true], [$tag->name, $tag->is_public]);
        $this->assertSame(['plan', ['Free', 'Pro']], [CustomField::query()->sole()->key, CustomField::query()->sole()->options]);
        $this->assertSame($tag->id, $segment->rules['rules'][0]['value'], 'the rule points at the tag of this installation');
        $this->assertSame([MessageStatus::Draft, 'March digest', 'News', null, $segment->id], [$message->status, $message->subject, $message->preheader, $message->sent_at, $message->segment_id]);
        $this->assertSame(['Monthly', 'Digest', ['VIP']], [$message->template->name, $message->campaign->name, $message->tags->pluck('name')->all()]);
        $this->assertSame(1, $message->versions()->count());
        Queue::assertNothingPushed();

        $entry = Activity::query()->where('event', 'data.bundle-imported')->sole();
        $this->assertEquals(['created' => 1, 'updated' => 0, 'skipped' => 0], $entry->properties['result']['templates']);
    }

    public function test_what_exists_is_kept_unless_overwriting_is_asked_and_nothing_is_added_twice(): void
    {
        $upload = $this->bundleOfAFullInstallation();
        Template::query()->where('name', 'Monthly')->update(['html_content' => '<html><body>Edited here {{body}}</body></html>']);
        CustomField::query()->where('key', 'plan')->update(['options' => json_encode(['Free', 'Team'])]);

        $this->post('/settings/transfer', ['file' => $upload]);
        $this->post('/settings/transfer/apply', ['existing' => 'skip'])->assertSessionHas('success');

        $this->assertStringContainsString('Edited here', Template::query()->sole()->html_content);
        $this->assertSame([1, 1, 1, 1], [Tag::query()->count(), Campaign::query()->count(), Segment::query()->count(), Message::query()->count()]);

        $this->post('/settings/transfer', ['file' => $upload]);
        $this->post('/settings/transfer/apply', ['existing' => 'update'])->assertSessionHas('success');

        $this->assertStringNotContainsString('Edited here', Template::query()->sole()->html_content);
        $this->assertSame(['Free', 'Team', 'Pro'], CustomField::query()->sole()->options, 'choices people may already have are never removed');
        $this->assertSame(1, Message::query()->count(), 'the same message is not added again');
    }

    public function test_a_file_that_is_not_a_bundle_or_was_tampered_with_is_refused(): void
    {
        $upload = $this->bundleOfAFullInstallation();
        $this->emptyTheInstallation();

        $this->post('/settings/transfer', ['file' => UploadedFile::fake()->createWithContent('setup.zip', 'not a zip')])->assertSessionHasErrors('file');
        $this->post('/settings/transfer', ['file' => UploadedFile::fake()->createWithContent('setup.txt', 'x')])->assertSessionHasErrors('file');

        $zip = new ZipArchive;
        $zip->open($upload->getRealPath());
        $zip->addFromString('templates.json', '[{"name":"Evil","html_content":"<script>alert(1)</script>"}]');
        $zip->close();
        $this->post('/settings/transfer', ['file' => $upload])->assertSessionHasErrors('file');

        $newer = tempnam(sys_get_temp_dir(), 'bundle').'.zip';
        $zip->open($newer, ZipArchive::CREATE);
        $zip->addFromString('manifest.json', (string) json_encode(['format' => ConfigurationBundle::FORMAT, 'schema' => 99, 'files' => []]));
        $zip->close();
        $this->post('/settings/transfer', ['file' => UploadedFile::fake()->createWithContent('newer.zip', (string) file_get_contents($newer))])->assertSessionHasErrors('file');

        $this->post('/settings/transfer/apply', ['existing' => 'skip'])->assertSessionHas('error');
        $this->assertSame([0, 0], [Template::query()->count(), Tag::query()->count()]);
        $this->assertSame([], Storage::disk('local')->allFiles('bundles'), 'refused files are not kept');
    }

    public function test_a_segment_this_installation_cannot_resolve_is_left_out_and_the_rest_comes_in(): void
    {
        $upload = $this->bundleOfAFullInstallation();
        $this->emptyTheInstallation();

        // Only segments and templates are brought over: the tag and the field the segment needs are not here.
        $zip = new ZipArchive;
        $zip->open($upload->getRealPath());
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        unset($manifest['files']['tags.json'], $manifest['files']['fields.json'], $manifest['files']['campaigns.json']);
        $zip->addFromString('manifest.json', (string) json_encode($manifest));
        $zip->close();

        $this->post('/settings/transfer', ['file' => $upload])->assertSessionHasNoErrors();
        $this->post('/settings/transfer/apply', ['existing' => 'skip'])->assertSessionHas('bundle_result', fn (array $result): bool => $result['segments'] === ['created' => 0, 'updated' => 0, 'skipped' => 1] && $result['templates']['created'] === 1);

        $this->assertSame([0, 1], [Segment::query()->count(), Template::query()->count()]);
    }

    public function test_only_who_may_back_up_data_moves_the_set_up(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/settings/transfer')->assertForbidden();
        $this->get('/settings/transfer/export?parts[]=tags')->assertForbidden();
        $this->post('/settings/transfer', ['file' => UploadedFile::fake()->create('setup.zip', 1)])->assertForbidden();
        $this->post('/settings/transfer/apply', ['existing' => 'skip'])->assertForbidden();
    }
}
