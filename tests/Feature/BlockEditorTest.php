<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\SavedBlock;
use App\Models\Template;
use App\Models\User;
use App\Support\BrandKit;
use App\Support\EmailBlocks;
use App\Support\NewsletterHtml;
use App\Support\Permissions;
use App\Support\Settings;
use App\Support\StarterTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Messages written in blocks, the brand kit they are drawn with, saved blocks, the media library and
 * the gallery of starter templates.
 */
class BlockEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    private function payload(Message $message, array $blocks): array
    {
        return ['campaign_id' => $message->campaign_id, 'template_id' => $message->template_id, 'subject' => 'News', 'status' => 'draft', 'blocks' => $blocks];
    }

    private function asAnalyst(): void
    {
        $analyst = User::factory()->create();
        $analyst->syncRoles([Permissions::ANALYST]);
        $this->actingAs($analyst);
    }

    public function test_a_message_written_in_blocks_is_stored_as_the_html_the_server_draws(): void
    {
        $message = Message::factory()->withTemplate()->create();

        $this->put("/messages/{$message->id}", $this->payload($message, [
            ['id' => 'x1', 'type' => 'heading', 'text' => 'Hello {{name}} <script>alert(1)</script>', 'level' => 1, 'align' => 'center', 'onclick' => 'x'],
            ['type' => 'text', 'html' => '<p>Fresh <strong>news</strong></p>'],
            ['type' => 'image', 'src' => 'https://cdn.example.com/a.png', 'alt' => 'A "quoted" cup', 'href' => '', 'width' => 50, 'align' => 'center'],
            ['type' => 'button', 'label' => 'Read more', 'href' => 'https://example.com/?a=1&b=2', 'align' => 'center', 'style' => 'filled'],
            ['type' => 'button', 'label' => 'Leave', 'href' => '{{unsubscribe_url}}'],
            ['type' => 'spacer', 'height' => 500],
            ['type' => 'divider'],
            ['type' => 'columns', 'left' => '<p>One</p>', 'right' => '<p>Two</p>'],
        ]))->assertSessionHasNoErrors();

        $message->refresh();
        $html = $message->html_content;

        $this->assertEquals(['type' => 'heading', 'text' => 'Hello {{name}} <script>alert(1)</script>', 'level' => 1, 'align' => 'center'], $message->blocks[0], 'only what a block is made of is kept');
        $this->assertSame(96, $message->blocks[5]['height']);
        $this->assertStringContainsString('Hello {{name}} &lt;script&gt;alert(1)&lt;/script&gt;</h1>', $html);
        $this->assertStringContainsString('<p>Fresh <strong>news</strong></p>', $html);
        $this->assertStringContainsString('alt="A &quot;quoted&quot; cup" width="300"', $html);
        $this->assertStringContainsString('href="https://example.com/?a=1&amp;b=2"', $html);
        $this->assertStringContainsString('href="{{unsubscribe_url}}"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<style', $html, 'inline styles only: many mail programs drop the rest');

        $this->get("/messages/{$message->id}/edit")->assertInertia(fn (Assert $page) => $page->has('message.blocks', 8)->has('savedBlocks', 0));
    }

    public function test_blocks_that_would_not_work_in_an_email_are_refused(): void
    {
        $message = Message::factory()->withTemplate()->create(['html_content' => '<p>before</p>']);

        foreach ([
            [['type' => 'button', 'label' => 'Go', 'href' => 'javascript:alert(1)']],
            [['type' => 'button', 'label' => '', 'href' => 'https://example.com']],
            [['type' => 'image', 'src' => '/relative.png']],
            [['type' => 'image', 'src' => 'https://example.com/a.png', 'href' => 'data:text/html,x']],
            [['type' => 'heading', 'text' => '   ']],
            [['type' => 'video', 'src' => 'https://example.com/v.mp4']],
            array_fill(0, EmailBlocks::MAX_BLOCKS + 1, ['type' => 'divider']),
            [],
        ] as $blocks) {
            $this->put("/messages/{$message->id}", $this->payload($message, $blocks))->assertSessionHasErrors();
        }

        $this->assertSame('<p>before</p>', $message->refresh()->html_content);
        $this->assertNull($message->blocks);
    }

    public function test_the_preview_is_what_will_be_stored_and_going_back_to_text_keeps_the_html(): void
    {
        $message = Message::factory()->withTemplate()->create();
        $blocks = [['type' => 'heading', 'text' => 'Preview me'], ['type' => 'button', 'label' => 'Go', 'href' => 'https://example.com']];

        $preview = $this->postJson('/messages/blocks/preview', ['blocks' => $blocks, 'template_id' => $message->template_id])->assertOk();
        $this->assertStringContainsString('sandbox', $preview->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('Preview me</h2>', $preview->getContent());
        $this->assertStringNotContainsString('{{body}}', $preview->getContent());

        $body = $this->postJson('/messages/blocks/preview', ['blocks' => $blocks, 'body' => true])->assertOk()->json('html');
        $this->put("/messages/{$message->id}", $this->payload($message, $blocks))->assertSessionHasNoErrors();
        $this->assertSame($body, $message->refresh()->html_content);

        $this->postJson('/messages/blocks/preview', ['blocks' => [['type' => 'button', 'label' => 'Go', 'href' => 'nope']]])->assertStatus(422);

        $this->put("/messages/{$message->id}", ['html_content' => $body.'<p>edited as text</p>'] + array_diff_key($this->payload($message, []), ['blocks' => true]))->assertSessionHasNoErrors();
        $this->assertNull($message->refresh()->blocks);
        $this->assertStringEndsWith('<p>edited as text</p>', $message->html_content);

        $this->asAnalyst();
        $this->postJson('/messages/blocks/preview', ['blocks' => $blocks])->assertForbidden();
    }

    public function test_a_version_brings_its_blocks_back(): void
    {
        $message = Message::factory()->withTemplate()->create();
        $this->put("/messages/{$message->id}", $this->payload($message, [['type' => 'heading', 'text' => 'In blocks']]));
        $inBlocks = $message->latestVersion()->number;

        $this->travel(20)->minutes();
        $this->put("/messages/{$message->id}", ['html_content' => '<p>As text</p>'] + array_diff_key($this->payload($message, []), ['blocks' => true]));
        $this->assertNull($message->refresh()->blocks);

        $this->post("/messages/{$message->id}/versions/{$inBlocks}/restore")->assertSessionHasNoErrors();

        $this->assertSame('In blocks', $message->refresh()->blocks[0]['text']);
        $this->assertStringContainsString('In blocks</h2>', $message->html_content);
    }

    public function test_the_brand_kit_colours_what_blocks_and_starters_produce(): void
    {
        $this->put('/brand', ['accent' => '#FFDD00', 'text' => '#101010', 'background' => '#eeeeee', 'surface' => '#ffffff', 'font' => 'georgia', 'radius' => 12, 'logo_url' => ''])->assertSessionHas('success');
        Settings::flush();

        $this->assertSame('#ffdd00', BrandKit::get()['accent']);
        $html = EmailBlocks::render([['type' => 'button', 'label' => 'Go', 'href' => 'https://example.com', 'align' => 'center', 'style' => 'filled']]);
        $this->assertStringContainsString('bgcolor="#ffdd00"', $html);
        $this->assertStringContainsString('color:#111827', $html, 'dark text on a light accent');
        $this->assertStringContainsString('border-radius:12px', $html);
        $this->assertStringContainsString('Georgia', $html);
        $this->assertStringContainsString('#ffdd00', StarterTemplates::html('banner'));
        $this->assertSame('#ffffff', BrandKit::inkOn('#1d4ed8'));

        $this->put('/brand', ['accent' => 'red;}', 'text' => '#101010', 'background' => '#eeeeee', 'surface' => '#ffffff', 'font' => 'comic', 'radius' => 99, 'logo_url' => 'javascript:x'])
            ->assertSessionHasErrors(['accent', 'font', 'radius', 'logo_url']);
        $this->postJson('/brand/preview', BrandKit::DEFAULTS)->assertOk()->assertSee('Call to action');
        $this->get('/brand')->assertInertia(fn (Assert $page) => $page->component('brand/edit')->where('brand.radius', 12)->has('fonts', 6));

        $this->asAnalyst();
        $this->get('/brand')->assertForbidden();
        $this->put('/brand', BrandKit::DEFAULTS)->assertForbidden();
    }

    public function test_a_block_can_be_saved_with_a_name_and_reused(): void
    {
        $block = ['type' => 'text', 'html' => '<p>— Ada, Acme Coffee</p>', 'junk' => true];

        $this->postJson('/saved-blocks', ['name' => 'Signature', 'block' => $block])->assertCreated()->assertJsonPath('block', ['type' => 'text', 'html' => '<p>— Ada, Acme Coffee</p>']);
        $this->postJson('/saved-blocks', ['name' => 'Signature', 'block' => $block])->assertStatus(422);
        $this->postJson('/saved-blocks', ['name' => 'Broken', 'block' => ['type' => 'button', 'label' => 'x', 'href' => 'ftp://x']])->assertStatus(422);

        $saved = SavedBlock::query()->sole();
        $this->get('/messages/create')->assertInertia(fn (Assert $page) => $page->where('savedBlocks.0.name', 'Signature'));

        $this->asAnalyst();
        $this->postJson('/saved-blocks', ['name' => 'Mine', 'block' => $block])->assertForbidden();
        $this->deleteJson("/saved-blocks/{$saved->id}")->assertForbidden();

        $this->actingAs(User::factory()->create());
        $this->deleteJson("/saved-blocks/{$saved->id}")->assertNoContent();
        $this->assertSame(0, SavedBlock::query()->count());
    }

    public function test_the_gallery_adds_a_starter_as_a_template_of_ours(): void
    {
        $this->get('/templates/starters')->assertInertia(fn (Assert $page) => $page
            ->component('templates/starters')
            ->has('starters', 12)
            ->where('starters.0.colours', ['primary' => '#2563eb', 'secondary' => '#0f172a', 'background' => '#f3f4f6', 'surface' => '#ffffff', 'text' => '#1f2937']));

        foreach (array_keys(StarterTemplates::catalogue()) as $key) {
            $html = StarterTemplates::html($key);
            foreach (['{{unsubscribe_url}}', '{{preferences_url}}', '{{organisation_address}}', 'role="presentation"'] as $needed) {
                $this->assertStringContainsString($needed, $html, "{$key} lacks {$needed}");
            }
            // Once and only once: a second one — in the comment that lists the colours, say — would print the message twice.
            $this->assertSame(1, substr_count($html, '{{body}}'), "{$key} must hold the body exactly once");

            $preview = $this->get("/templates/starters/{$key}/preview")->assertOk();
            $this->assertStringContainsString('sandbox', $preview->headers->get('Content-Security-Policy'));
            $this->assertStringNotContainsString('{{', $preview->getContent(), "{$key} leaves a merge tag in its preview");
        }

        $this->post('/templates/starters/banner')->assertRedirect();
        $this->post('/templates/starters/banner')->assertRedirect();
        $this->post('/templates/starters/nope')->assertNotFound();

        $this->assertSame(['Banner', 'Banner 2'], Template::query()->where('name', 'like', 'Banner%')->orderBy('name')->pluck('name')->all());
        $this->assertSame(StarterTemplates::html('banner'), Template::query()->where('name', 'Banner')->sole()->html_content);

        $this->asAnalyst();
        $this->get('/templates/starters')->assertForbidden();
        $this->post('/templates/starters/banner')->assertForbidden();
    }

    public function test_a_starter_takes_the_colours_chosen_in_the_gallery(): void
    {
        $colours = ['primary' => '#B91C1C', 'secondary' => '#fde68a', 'background' => '#fff7ed', 'surface' => '#fffbeb', 'text' => '#292524'];

        // The template itself: the "Powered by newsletter" mark that closes every preview has colours of its own.
        $preview = str_replace(NewsletterHtml::badge(), '', $this->get('/templates/starters/duo/preview?'.http_build_query($colours + ['font' => 'x', 'junk' => '#000000']))->assertOk()->getContent());
        $this->assertStringContainsString('bgcolor="#fde68a"', $preview, 'the band takes the secondary colour');
        $this->assertStringContainsString('background-color:#b91c1c', $preview, 'the rule and the button take the primary colour');
        $this->assertStringNotContainsString('#2563eb', $preview);

        $this->post('/templates/starters/duo', ['colours' => $colours])->assertRedirect();
        $html = Template::query()->where('name', 'Duo')->sole()->html_content;

        // The colours are listed, with what each one does, in a comment at the top of the HTML.
        $this->assertMatchesRegularExpression('/<!--.*primary\s+#b91c1c\s+bands, links, buttons.*on secondary\s+#111827.*-->/s', $html);
        $this->assertStringContainsString('<!-- HEADER', $html);
        $this->assertStringContainsString('<!-- FOOTER', $html);
        $this->assertStringNotContainsString('#2563eb', $html);
        $this->assertStringNotContainsString('#0f172a', $html);

        // A colour left out comes from the brand kit; one that is not a colour is refused.
        $this->post('/templates/starters/banner', ['colours' => ['primary' => '#16a34a']])->assertRedirect();
        $banner = Template::query()->where('name', 'Banner')->sole()->html_content;
        $this->assertStringContainsString('bgcolor="#16a34a"', $banner);
        $this->assertStringContainsString('#f3f4f6', $banner);

        $this->post('/templates/starters/banner', ['colours' => ['primary' => 'red;}</style>']])->assertSessionHasErrors('colours.primary');
        $this->post('/templates/starters/banner', ['colours' => ['accent' => '#16a34a']])->assertSessionHasErrors('colours');
        // In the preview, a colour that is not one is left out, never written into the page.
        $this->assertStringNotContainsString('<script>', $this->get('/templates/starters/banner/preview?primary='.urlencode('red;}</style><script>'))->assertOk()->getContent());
        $this->assertSame(1, Template::query()->where('name', 'like', 'Banner%')->count());
    }

    public function test_midnight_keeps_its_dark_colours_whatever_the_brand_kit(): void
    {
        $this->assertSame(['background' => '#0b1120', 'surface' => '#111827', 'text' => '#e5e7eb', 'primary' => '#2563eb', 'secondary' => '#0f172a'], StarterTemplates::colours('midnight'));
        $this->assertStringContainsString('content="dark"', StarterTemplates::html('midnight'));
        $this->assertStringContainsString('content="light"', StarterTemplates::html('essential'));
    }

    public function test_the_media_library_keeps_pictures_and_only_pictures(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('newsletter-images/from-version-2.png', UploadedFile::fake()->image('old.png')->getContent());
        Storage::disk('public')->put('newsletter-images/notes.txt', 'not a picture');

        $uploaded = $this->postJson('/media', ['image' => UploadedFile::fake()->image('Autumn Blend — hero.PNG', 600, 300)])->assertOk()->json();
        $this->assertMatchesRegularExpression('/^autumn-blend-hero-[a-z0-9]{8}\.png$/', $uploaded['name']);
        Storage::disk('public')->assertExists('newsletter-images/'.$uploaded['name']);

        $this->postJson('/media', ['image' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php')])->assertStatus(422);
        $this->postJson('/media', ['image' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])->assertStatus(422);
        $this->postJson('/media', ['image' => UploadedFile::fake()->image('huge.jpg')->size(6000)])->assertStatus(422);

        $this->assertEqualsCanonicalizing(['from-version-2.png', $uploaded['name']], array_column($this->getJson('/media')->assertOk()->json('files'), 'name'));
        $this->get('/media')->assertInertia(fn (Assert $page) => $page->component('media/index')->has('files', 2)->where('canDelete', true));

        $this->delete('/media/notes.txt')->assertSessionHas('success');
        $this->delete('/media/..%2F..%2F.env')->assertNotFound();
        $this->delete('/media/missing.png')->assertNotFound();

        $editor = User::factory()->create();
        $editor->syncRoles([Permissions::EDITOR]);
        $this->actingAs($editor);
        $this->postJson('/media', ['image' => UploadedFile::fake()->image('mine.jpg')])->assertOk();
        $this->delete('/media/'.$uploaded['name'])->assertForbidden();

        $this->asAnalyst();
        $this->getJson('/media')->assertForbidden();
        $this->postJson('/media', ['image' => UploadedFile::fake()->image('x.jpg')])->assertForbidden();
    }
}
