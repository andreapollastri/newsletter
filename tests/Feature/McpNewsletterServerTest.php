<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Mcp\Servers\NewsletterMcpServer;
use App\Mcp\Tools\ListCampaignsTool;
use App\Mcp\Tools\MessageReportTool;
use App\Mcp\Tools\OverviewReportTool;
use App\Mcp\Tools\SegmentsTool;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
