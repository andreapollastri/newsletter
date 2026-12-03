<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Template;
use App\Models\User;
use App\Support\NewsletterHtml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));
    }

    public function test_message_preview_renders_template_and_body_in_a_sandboxed_frame(): void
    {
        $template = Template::factory()->create(['html_content' => '<div class="frame">Hi {{name}} {{body}}</div>']);
        $message = Message::factory()->create(['template_id' => $template->id, 'html_content' => '<p>Preview body</p>']);

        $response = $this->get("/messages/{$message->id}/preview")->assertOk();

        $this->assertSame('<div class="frame">Hi Ada Lovelace <p>Preview body</p></div>'.NewsletterHtml::badge(), $response->getContent());
        // The HTML is served sandboxed: it cannot run scripts nor act as the signed-in person.
        $this->assertStringStartsWith('sandbox;', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_message_preview_is_available_on_the_view_page(): void
    {
        $message = Message::factory()->sent()->create(['html_content' => '<p>Sent body</p>']);

        $this->get("/messages/{$message->id}")->assertOk();
        $this->get("/messages/{$message->id}/preview")->assertOk()->assertSee('Sent body', false);
    }

    public function test_template_preview_uses_sample_content(): void
    {
        $response = $this->post('/templates/preview', ['html_content' => '<main>{{body}}<footer>{{email}} <a href="{{unsubscribe_url}}">x</a></footer></main>'])->assertOk();

        $response->assertSee('Your headline goes here', false);
        $response->assertSee('ada@example.com', false);
        $response->assertSee('href="#"', false);
        $this->assertStringStartsWith('sandbox;', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_editors_cannot_preview_what_was_sent(): void
    {
        $message = Message::factory()->sent()->create();
        $this->actingAs(User::factory()->editor()->create());

        $this->get("/messages/{$message->id}/preview")->assertForbidden();
    }
}
