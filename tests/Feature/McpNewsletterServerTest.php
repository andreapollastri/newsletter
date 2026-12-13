<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Mcp\Prompts\AnalyseLastSendPrompt;
use App\Mcp\Prompts\NewsletterAssistantPrompt;
use App\Mcp\Prompts\WriteMessagePrompt;
use App\Mcp\Servers\NewsletterMcpServer;
use App\Mcp\Tools\ContentGuideTool;
use App\Mcp\Tools\CreateNewsletterMessageTool;
use App\Mcp\Tools\GenerateEmailTemplateHtmlTool;
use App\Mcp\Tools\GetMessageTool;
use App\Mcp\Tools\ListCampaignsTool;
use App\Mcp\Tools\ListMessagesTool;
use App\Mcp\Tools\ListTagsTool;
use App\Mcp\Tools\ListTemplatesTool;
use App\Mcp\Tools\MessageReportTool;
use App\Mcp\Tools\NewsletterReportTool;
use App\Mcp\Tools\OverviewReportTool;
use App\Mcp\Tools\SegmentsTool;
use App\Mcp\Tools\SendHistoryAnalysisTool;
use App\Mcp\Tools\SubscriberInsightsTool;
use App\Mcp\Tools\UpdateMessageTool;
use App\Models\Campaign;
use App\Models\CustomField;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Sanctum\TokenAbility;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class McpNewsletterServerTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_campaigns_tool_returns_user_campaigns(): void
    {
        $user = User::factory()->create();
        Campaign::factory()->create(['user_id' => $user->id, 'name' => 'Alpha']);
        Campaign::factory()->create();

        $response = NewsletterMcpServer::actingAs($user)->tool(ListCampaignsTool::class);

        $response->assertOk();
        $response->assertSee('Alpha');
    }

    public function test_the_report_tools_give_the_numbers_of_the_interface_without_addresses(): void
    {
        $message = Message::factory()->sent()->create(['subject' => 'December news', 'sent_at' => now()->subDay()]);
        MessageSend::factory()->count(2)->create(['message_id' => $message->id, 'sent_at' => now()->subDay(), 'opens_count' => 1, 'subscriber_id' => fn () => Subscriber::factory()->confirmed()->create(['email' => fake()->unique()->userName().'@secret.example'])]);
        $server = NewsletterMcpServer::actingAs(User::factory()->create());

        $server->tool(OverviewReportTool::class, ['days' => 7])->assertOk()->assertSee('"emails_sent"')->assertSee('December news')->assertDontSee('secret.example');
        $server->tool(OverviewReportTool::class, ['days' => 12])->assertHasErrors();
        $server->tool(MessageReportTool::class, ['message_id' => $message->id])->assertOk()->assertSee('"open_rate":100')->assertDontSee('@secret.example');
        $server->tool(MessageReportTool::class, ['message_id' => 'nonsense'])->assertHasErrors();

        $draft = Message::factory()->withTemplate()->create(['status' => MessageStatus::Draft]);
        $server->tool(MessageReportTool::class, ['message_id' => $draft->id])->assertOk()->assertSee('"checklist"')->assertSee('"status":"draft"')->assertDontSee('"summary"');

        NewsletterMcpServer::actingAs(User::factory()->editor()->create())->tool(OverviewReportTool::class)->assertHasErrors();
    }

    public function test_the_segments_tool_lists_previews_and_creates_within_the_permissions_of_the_token(): void
    {
        $vip = Tag::factory()->create(['name' => 'VIP']);
        Subscriber::factory()->confirmed()->create()->tags()->attach($vip);
        Subscriber::factory()->confirmed()->create();
        $rules = ['match' => 'all', 'rules' => [['field' => 'tag', 'operator' => 'has', 'value' => $vip->id]]];
        $server = NewsletterMcpServer::actingAs(User::factory()->create());

        $server->tool(SegmentsTool::class, ['action' => 'fields'])->assertOk()->assertSee('"has_not"');
        $server->tool(SegmentsTool::class, ['action' => 'preview', 'rules' => $rules])->assertOk()->assertSee('"matching":1');
        $server->tool(SegmentsTool::class, ['action' => 'preview', 'rules' => ['match' => 'all', 'rules' => [['field' => 'password', 'operator' => 'is', 'value' => 'x']]]])->assertHasErrors();
        $server->tool(SegmentsTool::class, ['action' => 'create', 'name' => 'VIPs', 'rules' => $rules])->assertOk();
        $server->tool(SegmentsTool::class, ['action' => 'create', 'name' => 'VIPs', 'rules' => $rules])->assertHasErrors();
        $server->tool(SegmentsTool::class)->assertOk()->assertSee('VIPs')->assertSee('"subscribers":1');

        $analyst = User::factory()->create();
        $analyst->syncRoles([Permissions::ANALYST]);
        NewsletterMcpServer::actingAs($analyst)->tool(SegmentsTool::class, ['action' => 'create', 'name' => 'More', 'rules' => $rules])->assertHasErrors();
        $this->assertSame(1, Segment::query()->count());
    }

    public function test_tools_and_prompts_answer_to_the_names_the_documentation_gives(): void
    {
        $token = User::factory()->create()->createToken('Assistant', [TokenAbility::Mcp])->plainTextToken;

        $tools = collect($this->rpc($token, 'tools/list')->assertOk()->json('result.tools'));
        $this->assertEqualsCanonicalizing([
            'list-campaigns', 'list-messages', 'get-message', 'message-report', 'overview-report', 'newsletter-report',
            'send-history-analysis', 'subscriber-insights', 'list-tags', 'segments', 'list-templates', 'content-guide',
            'generate-email-template-html', 'create-newsletter-message', 'update-message',
        ], $tools->pluck('name')->all());

        // Clients are told which tools only read: everything but the three that save something.
        $this->assertEqualsCanonicalizing(
            ['segments', 'create-newsletter-message', 'update-message'],
            $tools->reject(fn (array $tool): bool => (bool) ($tool['annotations']['readOnlyHint'] ?? false))->pluck('name')->all(),
        );

        $this->assertEqualsCanonicalizing(
            ['newsletter-assistant', 'analyse-last-send', 'write-message'],
            collect($this->rpc($token, 'prompts/list')->assertOk()->json('result.prompts'))->pluck('name')->all(),
        );
    }

    public function test_the_server_needs_a_token_made_for_it_and_can_be_switched_off(): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace']);
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        // No token: an answer in JSON even to a client that did not ask for it, never a page to sign in.
        $this->post('/mcp/newsletter', $call)->assertUnauthorized()->assertJsonStructure(['message']);
        $this->rpc($user->createToken('Script', [TokenAbility::Api])->plainTextToken, 'tools/list')->assertForbidden();

        $instructions = $this->rpc($user->createToken('Assistant', [TokenAbility::Mcp])->plainTextToken, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'Newsletter')
            ->assertJsonPath('result.serverInfo.version', trim((string) file_get_contents(base_path('VERSION'))))
            ->json('result.instructions');
        $this->assertStringContainsString('Ada Lovelace', $instructions);
        $this->assertStringContainsString('Nothing is sent or scheduled from here', $instructions);

        config(['newsletter.mcp.enabled' => false]);
        $this->rpc($user->createToken('Later', [TokenAbility::Mcp])->plainTextToken, 'tools/list')->assertNotFound();
    }

    public function test_a_token_that_only_reads_changes_nothing(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->create(['user_id' => $user->id]);
        $template = Template::factory()->create();
        $draft = Message::factory()->create(['campaign_id' => $campaign->id, 'subject' => 'Untouched']);
        $token = $user->createToken('Analyst assistant', [TokenAbility::McpRead])->plainTextToken;

        $this->assertStringContainsString('It only reads', $this->rpc($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])->json('result.instructions'));

        $names = collect($this->rpc($token, 'tools/list')->json('result.tools'))->pluck('name');
        $this->assertContains('list-messages', $names);
        $this->assertNotContains('create-newsletter-message', $names);
        $this->assertNotContains('update-message', $names);

        // Reading works as with any other token.
        $this->assertSame('Untouched', $this->call_tool($token, 'list-messages')->json('result.structuredContent.messages.0.subject'));

        // Asked for by name all the same, the tools that save refuse.
        $this->assertToolFails($this->call_tool($token, 'create-newsletter-message', ['campaign_id' => $campaign->id, 'template_id' => $template->id, 'subject' => 'New', 'html_content' => '<p>Hi</p>']));
        $this->assertToolFails($this->call_tool($token, 'update-message', ['message_id' => $draft->id, 'subject' => 'Changed']));
        $this->assertToolFails($this->call_tool($token, 'segments', ['action' => 'create', 'name' => 'VIPs', 'rules' => ['match' => 'all', 'rules' => [['field' => 'status', 'operator' => 'is', 'value' => 'confirmed']]]]));

        $this->assertSame(1, Message::query()->count());
        $this->assertSame('Untouched', $draft->refresh()->subject);
        $this->assertSame(0, Segment::query()->count());
    }

    public function test_an_editor_works_on_their_own_campaigns_and_reads_no_reports(): void
    {
        $editor = User::factory()->editor()->create();
        $mine = Campaign::factory()->create(['user_id' => $editor->id, 'name' => 'Mine']);
        $theirs = Campaign::factory()->create(['name' => 'Theirs']);
        Message::factory()->create(['campaign_id' => $mine->id, 'subject' => 'My draft']);
        Message::factory()->sent()->create(['campaign_id' => $mine->id, 'subject' => 'My sent one']);
        $other = Message::factory()->create(['campaign_id' => $theirs->id, 'subject' => 'Their draft']);

        $server = NewsletterMcpServer::actingAs($editor);

        $server->tool(ListCampaignsTool::class)->assertOk()->assertSee('Mine')->assertDontSee('Theirs')->assertStructuredContentPath('count', 1);
        // Without the permission to see what went out, the history stops at what is still being written.
        $server->tool(ListMessagesTool::class)->assertOk()->assertSee('My draft')->assertDontSee('My sent one')->assertDontSee('Their draft');
        $server->tool(ListMessagesTool::class, ['campaign_id' => $theirs->id])->assertHasErrors();
        $server->tool(GetMessageTool::class, ['message_id' => $other->id])->assertHasErrors();
        $server->tool(MessageReportTool::class, ['message_id' => $other->id])->assertHasErrors();

        foreach ([NewsletterReportTool::class, SendHistoryAnalysisTool::class] as $tool) {
            $server->tool($tool, ['start_date' => now()->subMonth()->toDateString(), 'end_date' => now()->toDateString()])->assertHasErrors();
        }
        $server->tool(SubscriberInsightsTool::class)->assertHasErrors();
        $server->tool(SegmentsTool::class)->assertHasErrors();
    }

    public function test_the_history_of_messages_is_filtered_and_counts_people_not_addresses(): void
    {
        $launch = Campaign::factory()->create(['name' => 'Launch']);
        $news = Campaign::factory()->create(['name' => 'News']);
        $sent = Message::factory()->sent()->create(['campaign_id' => $launch->id, 'subject' => 'We are live', 'sent_at' => now()->subDay()]);
        Message::factory()->create(['campaign_id' => $launch->id, 'subject' => 'Follow-up idea']);
        Message::factory()->scheduled()->create(['campaign_id' => $news->id, 'subject' => 'December news']);
        MessageSend::factory()->sent()->count(3)->sequence(['opens_count' => 2, 'clicks_count' => 1], ['opens_count' => 1], [])->create(['message_id' => $sent->id, 'subscriber_id' => fn () => Subscriber::factory()->confirmed()->create(['email' => fake()->unique()->userName().'@secret.example'])]);

        // What only went to testing tags is not part of the history, as in the interface.
        $trial = Message::factory()->sent()->create(['campaign_id' => $launch->id, 'subject' => 'Trial run']);
        $trial->tags()->attach(Tag::factory()->testing()->create());

        $server = NewsletterMcpServer::actingAs(User::factory()->create());

        $server->tool(ListMessagesTool::class)->assertOk()->assertStructuredContentPath('total', 3)->assertSee('We are live')->assertSee('December news')->assertDontSee('Trial run')->assertDontSee('secret.example');
        $server->tool(ListMessagesTool::class, ['campaign_id' => $launch->id, 'status' => 'sent'])
            ->assertOk()
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('messages.0.subject', 'We are live')
            ->assertStructuredContentPath('messages.0.emails_sent', 3)
            ->assertStructuredContentPath('messages.0.people_who_opened', 2)
            ->assertStructuredContentPath('messages.0.people_who_clicked', 1);
        $server->tool(ListMessagesTool::class, ['search' => 'december'])->assertOk()->assertStructuredContentPath('total', 1)->assertStructuredContentPath('messages.0.status', 'ready');
        $server->tool(ListMessagesTool::class, ['limit' => 1])->assertOk()->assertStructuredContentCount(1, 'messages')->assertStructuredContentPath('more', true);
        $server->tool(ListMessagesTool::class, ['status' => 'flying'])->assertHasErrors();
    }

    public function test_a_message_is_read_with_its_audience_and_versions_and_long_html_is_cut(): void
    {
        $user = User::factory()->create();
        $vip = Tag::factory()->create(['name' => 'VIP']);
        $message = Message::factory()->withTemplate()->create(['subject' => 'Hello there', 'preheader' => 'Inside: news', 'html_content' => '<p>First words</p>']);
        $message->tags()->attach($vip);
        $message->recordVersion($user);

        $server = NewsletterMcpServer::actingAs($user);

        $server->tool(GetMessageTool::class, ['message_id' => $message->id])
            ->assertOk()
            ->assertStructuredContentPath('subject', 'Hello there')
            ->assertStructuredContentPath('preheader', 'Inside: news')
            ->assertStructuredContentPath('status', 'draft')
            ->assertStructuredContentPath('editable', true)
            ->assertStructuredContentPath('html_content', '<p>First words</p>')
            ->assertStructuredContentPath('html_truncated', false)
            ->assertStructuredContentPath('audience.tags.0.name', 'VIP')
            ->assertStructuredContentPath('template.id', $message->template_id)
            ->assertStructuredContentCount(1, 'versions');

        $message->update(['html_content' => str_repeat('a', 25000)]);
        $server->tool(GetMessageTool::class, ['message_id' => $message->id])->assertOk()->assertStructuredContentPath('html_truncated', true)->assertStructuredContentPath('html_length', 25000);

        $server->tool(GetMessageTool::class, ['message_id' => 'nonsense'])->assertHasErrors();
        $server->tool(GetMessageTool::class)->assertHasErrors();
    }

    public function test_a_message_is_saved_as_a_draft_and_never_scheduled(): void
    {
        $manager = User::factory()->manager()->create();
        $campaign = Campaign::factory()->create(['user_id' => $manager->id]);
        $template = Template::factory()->create();
        $vip = Tag::factory()->create();
        $staff = Tag::factory()->testing()->create();
        $content = ['campaign_id' => $campaign->id, 'template_id' => $template->id, 'subject' => 'Weekly digest', 'html_content' => '<p>Hello {{name|there}}</p>'];

        $server = NewsletterMcpServer::actingAs($manager);

        $server->tool(CreateNewsletterMessageTool::class, $content + ['preheader' => ' What happened this week ', 'tag_ids' => [$vip->id]])
            ->assertOk()
            ->assertStructuredContentPath('message.status', 'draft')
            ->assertStructuredContentPath('message.preheader', 'What happened this week')
            ->assertStructuredContentPath('message.tag_ids', [$vip->id]);

        // Who may send can leave it ready, but a time to go out is never set from here.
        $server->tool(CreateNewsletterMessageTool::class, $content + ['status' => 'ready', 'scheduled_at' => now()->addHour()->toIso8601String()])->assertOk()->assertStructuredContentPath('message.status', 'ready');
        $this->assertSame(0, Message::query()->whereNotNull('scheduled_at')->count());
        $this->assertSame(2, Message::query()->count());
        $this->assertSame(1, Message::query()->where('status', MessageStatus::Draft)->firstOrFail()->versions()->count());

        $server->tool(CreateNewsletterMessageTool::class, $content + ['tag_ids' => [$vip->id], 'excluded_tag_ids' => [$vip->id]])->assertHasErrors();
        $server->tool(CreateNewsletterMessageTool::class, $content + ['tag_ids' => [$vip->id, $staff->id]])->assertHasErrors();
        $server->tool(CreateNewsletterMessageTool::class, ['template_id' => fake()->uuid()] + $content)->assertHasErrors();
        $server->tool(CreateNewsletterMessageTool::class, ['subject' => ''] + $content)->assertHasErrors();
        $this->assertSame(2, Message::query()->count());

        // An editor may write but not send: asked for "ready", the message stays a draft; and only in their campaigns.
        $editor = User::factory()->editor()->create();
        $own = Campaign::factory()->create(['user_id' => $editor->id]);
        $server = NewsletterMcpServer::actingAs($editor);
        $server->tool(CreateNewsletterMessageTool::class, ['campaign_id' => $own->id, 'status' => 'ready'] + $content)->assertOk()->assertStructuredContentPath('message.status', 'draft');
        $server->tool(CreateNewsletterMessageTool::class, $content)->assertHasErrors();

        // An analyst reads and writes nothing: the tool is not even offered.
        $analyst = User::factory()->create();
        $analyst->syncRoles([Permissions::ANALYST]);
        $server = NewsletterMcpServer::actingAs($analyst);
        $server->tool(CreateNewsletterMessageTool::class, $content)->assertHasErrors();
        $this->assertNotContains('create-newsletter-message', collect($this->rpc($analyst->createToken('Analyst', [TokenAbility::Mcp])->plainTextToken, 'tools/list')->json('result.tools'))->pluck('name'));

        $this->assertSame(3, Message::query()->count());
    }

    public function test_a_draft_is_rewritten_and_what_was_there_stays_in_its_versions(): void
    {
        $user = User::factory()->create();
        $vip = Tag::factory()->create(['name' => 'VIP']);
        $draft = Message::factory()->withTemplate()->create(['subject' => 'First idea', 'html_content' => '<p>Written by a person</p>']);

        $server = NewsletterMcpServer::actingAs($user);

        $server->tool(UpdateMessageTool::class, ['message_id' => $draft->id, 'subject' => 'Better idea', 'html_content' => '<p>Rewritten</p>', 'tag_ids' => [$vip->id]])
            ->assertOk()
            ->assertStructuredContentPath('message.subject', 'Better idea')
            ->assertStructuredContentPath('message.status', 'draft')
            ->assertStructuredContentPath('message.version', 2)
            ->assertStructuredContentPath('changed', ['subject', 'html_content', 'tag_ids']);

        $draft->refresh();
        $this->assertSame('<p>Rewritten</p>', $draft->html_content);
        $this->assertSame([$vip->id], $draft->tags()->pluck('tags.id')->all());
        // The person's words are a version of their own, there to be brought back.
        $this->assertSame('First idea', $draft->version(1)->snapshot['subject']);
        $this->assertSame('<p>Written by a person</p>', $draft->version(1)->snapshot['html_content']);
        $this->assertSame('Better idea', $draft->version(2)->snapshot['subject']);

        // A second rewrite right after does not swallow the first.
        $server->tool(UpdateMessageTool::class, ['message_id' => $draft->id, 'preheader' => 'And a preheader'])->assertOk()->assertStructuredContentPath('message.version', 3);
        $this->assertSame([$vip->id], $draft->refresh()->tags()->pluck('tags.id')->all());

        $server->tool(UpdateMessageTool::class, ['message_id' => $draft->id])->assertHasErrors();
        $server->tool(UpdateMessageTool::class, ['message_id' => $draft->id, 'status' => 'ready', 'scheduled_at' => now()->addHour()->toIso8601String()])->assertHasErrors();
        $server->tool(UpdateMessageTool::class, ['message_id' => $draft->id, 'excluded_tag_ids' => [$vip->id]])->assertHasErrors();
        $this->assertSame(MessageStatus::Draft, $draft->refresh()->status);
        $this->assertNull($draft->scheduled_at);

        // Only drafts: what is ready, going out or gone is left alone.
        foreach ([Message::factory()->ready()->create(), Message::factory()->sent()->create()] as $message) {
            $server->tool(UpdateMessageTool::class, ['message_id' => $message->id, 'subject' => 'Changed'])->assertHasErrors();
            $this->assertNotSame('Changed', $message->refresh()->subject);
        }
    }

    public function test_templates_tags_and_the_guide_give_what_writing_a_message_needs(): void
    {
        $template = Template::factory()->create(['name' => 'Monthly', 'html_content' => '<html><body>{{body}}<a href="{{unsubscribe_url}}">Leave</a></body></html>']);
        $vip = Tag::factory()->create(['name' => 'VIP']);
        Tag::factory()->testing()->create(['name' => 'Staff']);
        Subscriber::factory()->confirmed()->create(['email' => 'reader@secret.example'])->tags()->attach($vip);
        CustomField::query()->create(['key' => 'city', 'label' => 'City', 'type' => 'text', 'position' => 1]);

        $server = NewsletterMcpServer::actingAs(User::factory()->create());

        $server->tool(ListTemplatesTool::class)->assertOk()->assertStructuredContentPath('count', 1)->assertStructuredContentPath('templates.0.name', 'Monthly')->assertStructuredContentPath('templates.0.has_body_placeholder', true)->assertStructuredContentPath('templates.0.has_unsubscribe_link', true)->assertDontSee('<html>');
        $server->tool(ListTemplatesTool::class, ['template_id' => $template->id])->assertOk()->assertSee('{{body}}');
        $server->tool(ListTemplatesTool::class, ['template_id' => fake()->uuid()])->assertHasErrors();

        $server->tool(ListTagsTool::class)->assertOk()->assertStructuredContentPath('count', 2)->assertDontSee('secret.example');
        $server->tool(ListTagsTool::class, ['search' => 'vip'])->assertOk()->assertStructuredContentPath('count', 1)->assertStructuredContentPath('tags.0.id', $vip->id)->assertStructuredContentPath('tags.0.subscribers', 1)->assertStructuredContentPath('tags.0.is_testing', false);

        $server->tool(SubscriberInsightsTool::class)->assertOk()->assertStructuredContentPath('total_subscribers', 1)->assertStructuredContentPath('subscribers_by_status.confirmed', 1)->assertDontSee('secret.example');

        $server->tool(ContentGuideTool::class)->assertOk()->assertSee('{{unsubscribe_url}}')->assertSee('{{field.city}}')->assertStructuredContentPath('brand.accent', '#2563eb');
    }

    public function test_the_starter_html_carries_the_legal_footer_and_writes_what_it_is_given_as_text(): void
    {
        $server = NewsletterMcpServer::actingAs(User::factory()->create());

        $server->tool(GenerateEmailTemplateHtmlTool::class, ['title' => '</title><script>alert(1)</script>', 'brand_color' => 'FF8800', 'theme' => 'dark'])
            ->assertOk()
            ->assertDontSee('<script>')
            ->assertSee('#ff8800')
            ->assertSee('{{unsubscribe_url}}')
            ->assertSee('{{organisation_address}}')
            ->assertStructuredContentPath('merge_tags', ['organisation_name', 'organisation_address', 'unsubscribe_url']);

        // Without a colour, the accent of the brand kit.
        $server->tool(GenerateEmailTemplateHtmlTool::class)->assertOk()->assertSee('#2563eb');
        $server->tool(GenerateEmailTemplateHtmlTool::class, ['brand_color' => 'red;}</style>'])->assertHasErrors();
    }

    public function test_the_prompts_name_tools_that_exist_and_leave_sending_to_people(): void
    {
        $server = NewsletterMcpServer::actingAs(User::factory()->create());

        $server->prompt(NewsletterAssistantPrompt::class, ['goal' => 'Grow clicks'])->assertOk()->assertSee('Grow clicks')->assertSee('`list-messages`')->assertSee('nothing is sent or scheduled');
        $server->prompt(AnalyseLastSendPrompt::class)->assertOk()->assertSee('`message-report`')->assertSee('most recent');
        $server->prompt(AnalyseLastSendPrompt::class, ['message' => 'December news'])->assertOk()->assertSee('December news');
        $server->prompt(WriteMessagePrompt::class, ['brief' => 'Black Friday for VIPs', 'campaign' => 'Promotions'])->assertOk()->assertSee('Black Friday for VIPs')->assertSee('Promotions')->assertSee('nothing is sent from here');
    }

    /**
     * A JSON-RPC call to the server over HTTP, as a client with this token makes it.
     *
     * @param  array<string, mixed>  $params
     */
    private function rpc(string $token, string $method, array $params = []): TestResponse
    {
        // Each call is a request of its own: the person of the previous one is not carried over.
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->postJson('/mcp/newsletter', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function call_tool(string $token, string $name, array $arguments = []): TestResponse
    {
        return $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    /**
     * A tool that refuses answers with an error of the protocol or marks its result as one.
     */
    private function assertToolFails(TestResponse $response): void
    {
        $this->assertTrue($response->json('error') !== null || $response->json('result.isError') === true, 'The tool was expected to refuse: '.$response->getContent());
    }
}
