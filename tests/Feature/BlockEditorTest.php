<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\SavedBlock;
use App\Models\Template;
use App\Models\User;
use App\Support\BrandKit;
use App\Support\EmailBlocks;
use App\Support\EmailTheme;
use App\Support\Permissions;
use App\Support\Settings;
use App\Support\StarterTemplates;
use App\Support\TemplateDesign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Messages written in blocks, the brand kit and template designs they are drawn with, saved blocks,
 * the media library and the gallery of starter templates.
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
            [['type' => 'hero', 'title' => '']],
            [['type' => 'hero', 'title' => 'Sale', 'label' => 'Shop']],
            [['type' => 'hero', 'title' => 'Sale', 'background' => 'image']],
            [['type' => 'card', 'title' => ' ', 'text' => 'No title']],
            [['type' => 'quote', 'text' => '', 'author' => 'Ada']],
            [['type' => 'stats', 'items' => []]],
            [['type' => 'stats', 'items' => array_fill(0, 5, ['value' => '1', 'label' => 'x'])]],
            [['type' => 'coupon', 'code' => '', 'title' => '20% off']],
            [['type' => 'html', 'html' => str_repeat('x', 100_001)]],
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

    public function test_the_new_blocks_are_kept_as_they_are_made_and_drawn(): void
    {
        $message = Message::factory()->withTemplate()->create();

        $this->put("/messages/{$message->id}", $this->payload($message, [
            ['type' => 'hero', 'kicker' => 'New', 'title' => 'Autumn blend', 'text' => "Roasted\nslowly", 'label' => 'Order', 'href' => 'https://acme.test/order', 'background' => 'gradient', 'align' => 'center', 'onclick' => 'x'],
            ['type' => 'card', 'image' => 'https://cdn.example.com/cup.png', 'alt' => 'A cup', 'title' => 'The cup', 'text' => 'Handmade.', 'meta' => '€ 29', 'label' => 'Buy', 'href' => 'https://acme.test/cup', 'layout' => 'side'],
            ['type' => 'quote', 'text' => 'Best coffee in town.', 'author' => 'Ada', 'role' => 'CEO', 'style' => 'highlight'],
            ['type' => 'stats', 'items' => [['value' => '12k', 'label' => 'Readers'], ['value' => '', 'label' => 'Left out'], ['value' => '48%', 'label' => 'Open rate']]],
            ['type' => 'coupon', 'code' => 'WELCOME20', 'title' => '20% off', 'text' => 'Until Friday', 'label' => 'Use it', 'href' => 'https://acme.test/shop'],
            ['type' => 'html', 'html' => '<table id="mine"><tr><td style="color:#ff0000">{{name}}</td></tr></table>'],
        ]))->assertSessionHasNoErrors();

        $message->refresh();
        $html = $message->html_content;

        $this->assertArrayNotHasKey('onclick', $message->blocks[0]);
        // assertEquals: MySQL stores the keys of a JSON object in an order of its own.
        $this->assertEquals([['value' => '12k', 'label' => 'Readers'], ['value' => '48%', 'label' => 'Open rate']], $message->blocks[3]['items'], 'a figure without a value is left out');
        $this->assertStringContainsString('Autumn blend', $html);
        $this->assertStringContainsString("Roasted<br>\nslowly", $html);
        $this->assertStringContainsString('linear-gradient(135deg', $html);
        $this->assertStringContainsString('href="https://acme.test/order"', $html);
        $this->assertStringContainsString('alt="A cup"', $html);
        $this->assertStringContainsString('€ 29', $html);
        $this->assertStringContainsString('Best coffee in town.', $html);
        $this->assertStringContainsString('48%', $html);
        $this->assertStringNotContainsString('Left out', $html);
        $this->assertStringContainsString('WELCOME20', $html);
        $this->assertStringContainsString('<table id="mine"><tr><td style="color:#ff0000">{{name}}</td></tr></table>', $html, 'the HTML block is sent as it is written');

        $this->get("/messages/{$message->id}/edit")->assertInertia(fn (Assert $page) => $page->has('message.blocks', 6)->where('message.blocks.5.type', 'html'));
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
        $this->assertStringContainsString('#ffdd00', StarterTemplates::html('aurora'));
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
            ->has('starters', 10)
            ->where('starters.0.key', 'essential')
            ->where('starters.0.design.colours', ['primary' => '#2563eb', 'secondary' => '#0f172a', 'background' => '#f3f4f6', 'surface' => '#ffffff', 'text' => '#1f2937'])
            ->has('options.layouts', 10));

        foreach (array_keys(StarterTemplates::catalogue()) as $key) {
            foreach (EmailTheme::MODES as $mode) {
                $html = StarterTemplates::html(['mode' => $mode] + TemplateDesign::defaults($key));
                foreach (['{{unsubscribe_url}}', '{{preferences_url}}', '{{organisation_address}}', 'role="presentation"'] as $needed) {
                    $this->assertStringContainsString($needed, $html, "{$key} ({$mode}) lacks {$needed}");
                }
                // Once and only once: a second one — in the comment that lists the colours, say — would print the message twice.
                $this->assertSame(1, substr_count($html, '{{body}}'), "{$key} ({$mode}) must hold the body exactly once");
            }

            $preview = $this->get("/templates/starters/{$key}/preview?mode=dark")->assertOk();
            $this->assertStringContainsString('sandbox', $preview->headers->get('Content-Security-Policy'));
            $this->assertStringNotContainsString('{{', $preview->getContent(), "{$key} leaves a merge tag in its preview");
        }

        $this->post('/templates/starters/aurora')->assertRedirect();
        $this->post('/templates/starters/aurora')->assertRedirect();
        $this->post('/templates/starters/nope')->assertNotFound();

        $this->assertSame(['Aurora', 'Aurora 2'], Template::query()->where('name', 'like', 'Aurora%')->orderBy('name')->pluck('name')->all());
        $aurora = Template::query()->where('name', 'Aurora')->sole();
        $this->assertSame(StarterTemplates::html('aurora'), $aurora->html_content);
        $this->assertEquals(TemplateDesign::defaults('aurora'), $aurora->design, 'the template keeps the design it was drawn from');

        $this->get("/templates/{$aurora->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->component('templates/edit')
            ->where('template.design.layout', 'aurora')
            ->where('generated', $aurora->html_content)
            ->has('options.layouts', 10));

        $this->asAnalyst();
        $this->get('/templates/starters')->assertForbidden();
        $this->post('/templates/starters/aurora')->assertForbidden();
    }

    public function test_a_starter_takes_the_design_chosen_in_the_gallery(): void
    {
        $this->post('/templates/starters/duo', ['design' => [
            // The address says which layout: the one in the design is not taken.
            'layout' => 'neon',
            'mode' => 'auto',
            'colours' => ['primary' => '#B91C1C', 'secondary' => '#fde68a'],
            'heading_font' => 'georgia',
            'tagline' => 'Weekly notes on coffee',
            'social' => ['instagram' => 'https://instagram.com/acme'],
            'footer_note' => 'You get this because you love coffee.',
        ]])->assertRedirect();

        $template = Template::query()->where('name', 'Duo')->sole();
        $html = $template->html_content;

        $this->assertSame(['duo', 'auto', '#b91c1c'], [$template->design['layout'], $template->design['mode'], $template->design['colours']['primary']]);
        $this->assertSame('#f3f4f6', $template->design['colours']['background'], 'a colour left out comes from the brand kit');
        $this->assertSame(StarterTemplates::html($template->design), $html);
        $this->assertStringContainsString('bgcolor="#fde68a"', $html, 'the band takes the secondary colour');
        $this->assertStringContainsString('content="light dark"', $html);
        $this->assertStringContainsString('Weekly notes on coffee', $html);
        $this->assertStringContainsString('href="https://instagram.com/acme"', $html);
        $this->assertStringContainsString('You get this because you love coffee.', $html);
        $this->assertStringContainsString('Georgia', $html);
        $this->assertStringNotContainsString('#2563eb', $html);
        // The colours are listed, with what each one does, in a comment at the top of the HTML.
        $this->assertMatchesRegularExpression('/<!--.*primary\s+#b91c1c\s+bands, links, buttons.*-->/s', $html);

        $this->post('/templates/starters/aurora', ['design' => ['colours' => ['primary' => 'red;}</style>']]])->assertSessionHasErrors('design.colours.primary');
        $this->post('/templates/starters/aurora', ['design' => ['colours' => ['accent' => '#16a34a']]])->assertSessionHasErrors('design.colours');
        $this->post('/templates/starters/aurora', ['design' => ['mode' => 'sepia']])->assertSessionHasErrors('design.mode');
        $this->post('/templates/starters/aurora', ['design' => ['social' => ['instagram' => 'javascript:alert(1)']]])->assertSessionHasErrors('design.social.instagram');
        $this->assertSame(0, Template::query()->where('name', 'like', 'Aurora%')->count());
    }

    public function test_the_design_panel_draws_a_design_as_it_changes(): void
    {
        $response = $this->postJson('/templates/design', ['design' => ['layout' => 'neon', 'mode' => 'auto', 'tagline' => 'Weekly notes', 'social' => ['instagram' => 'https://instagram.com/acme']]])->assertOk();

        $this->assertSame('auto', $response->json('design.mode'));
        $this->assertSame(TemplateDesign::defaults('neon')['colours'], $response->json('design.colours'));
        $this->assertStringContainsString('@media (prefers-color-scheme: dark)', $response->json('html'));
        $this->assertStringContainsString('Weekly notes', $response->json('html'));
        $this->assertStringContainsString('href="https://instagram.com/acme"', $response->json('html'));
        $this->assertStringContainsString('Your headline goes here', $response->json('sample'));
        $this->assertStringNotContainsString('{{', $response->json('preview'));

        $this->postJson('/templates/design', ['design' => ['colours' => ['primary' => 'red;}</style>']]])->assertStatus(422)->assertJsonValidationErrors('design.colours.primary');
        $this->postJson('/templates/design', ['design' => ['layout' => 'nope']])->assertStatus(422)->assertJsonValidationErrors('design.layout');
        $this->postJson('/templates/design', ['design' => ['social' => ['myspace' => 'https://myspace.com/acme']]])->assertStatus(422)->assertJsonValidationErrors('design.social');

        $this->asAnalyst();
        $this->postJson('/templates/design', ['design' => []])->assertForbidden();
    }

    public function test_a_template_is_light_dark_or_automatic_and_its_blocks_follow(): void
    {
        $this->assertStringContainsString('content="dark"', StarterTemplates::html('neon'), 'neon is dark by design');
        $this->assertStringContainsString('content="light"', StarterTemplates::html('essential'));
        $this->assertStringNotContainsString('prefers-color-scheme', StarterTemplates::html('essential'));

        $auto = ['mode' => 'auto'] + TemplateDesign::defaults('essential');
        $html = StarterTemplates::html($auto);
        $this->assertStringContainsString('content="light dark"', $html);
        $this->assertStringContainsString(".nl-bg { background-color: {$auto['dark']['background']} !important; }", $html);
        $this->assertStringContainsString('[data-ogsc]', $html, 'Outlook.com marks what it darkens itself');

        // Blocks take the colours of the template they go in: light text on a dark one.
        $dark = TemplateDesign::theme(['mode' => 'dark'] + TemplateDesign::defaults('essential'));
        $this->assertTrue(BrandKit::isDark($dark['surface']));
        $this->assertFalse(BrandKit::isDark($dark['heading']));
        $this->assertStringContainsString("color:{$dark['heading']}", EmailBlocks::render([['type' => 'heading', 'text' => 'Hi', 'level' => 2, 'align' => 'left']], $dark));

        // In dark mode the label of a filled button keeps the colour that reads on its fill.
        $button = EmailBlocks::render([['type' => 'button', 'label' => 'Go', 'href' => 'https://acme.test', 'align' => 'left', 'style' => 'filled']], TemplateDesign::theme($auto));
        $this->assertStringContainsString('color:#ffffff !important', $button);
    }

    public function test_changing_the_design_restyles_the_drafts_written_in_blocks_and_never_what_was_sent(): void
    {
        $this->post('/templates/starters/essential')->assertRedirect();
        $template = Template::query()->where('name', 'Essential')->sole();
        $blocks = [['type' => 'button', 'label' => 'Go', 'href' => 'https://acme.test', 'align' => 'left', 'style' => 'filled']];
        $draft = Message::factory()->create(['template_id' => $template->id, 'blocks' => $blocks, 'html_content' => EmailBlocks::render(EmailBlocks::normalise($blocks), EmailTheme::forTemplate($template))]);
        $sent = Message::factory()->sent()->create(['template_id' => $template->id, 'blocks' => $blocks, 'html_content' => '<p>As it went out</p>']);
        $this->assertStringContainsString('bgcolor="#2563eb"', $draft->html_content);

        $design = $template->design;
        $design['colours']['primary'] = '#16a34a';
        $this->put("/templates/{$template->id}", ['name' => 'Essential', 'html_content' => StarterTemplates::html($design), 'design' => $design])->assertSessionHasNoErrors();

        $this->assertSame('#16a34a', $template->refresh()->design['colours']['primary']);
        $this->assertStringContainsString('bgcolor="#16a34a"', $draft->refresh()->html_content);
        $this->assertSame('<p>As it went out</p>', $sent->refresh()->html_content);

        // Saved without a design, the template keeps it; sent with none, it becomes a template written by hand.
        $this->put("/templates/{$template->id}", ['name' => 'Essential', 'html_content' => '<p>{{body}}</p>'])->assertSessionHasNoErrors();
        $this->assertTrue($template->refresh()->hasDesign());

        $this->put("/templates/{$template->id}", ['name' => 'Essential', 'html_content' => '<p>{{body}}</p>', 'design' => null])->assertSessionHasNoErrors();
        $this->assertFalse($template->refresh()->hasDesign());
        $this->assertStringContainsString('bgcolor="#2563eb"', $draft->refresh()->html_content, 'back to the colours of the brand kit');

        $this->put("/templates/{$template->id}", ['name' => 'Essential', 'html_content' => '<p>{{body}}</p>', 'design' => ['radius' => 99]])->assertSessionHasErrors('design.radius');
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
