<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Services\Reports\OverviewReport;
use App\Support\Timezones;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('overview-report')]
#[Title('Overview of a period')]
#[Description('How the newsletter is doing over the last 7, 30, 90 or 365 days against the period before: emails sent, open, click, bounce and unsubscribe rates, new subscribers, activity over time, growth of the list, where new people came from, engagement groups (active, at risk, inactive), best time to send (weekday × hour), messages and campaigns of the period. The same numbers the Reports page shows. Opens by machines are left out; the open rate is an estimate, clicks are the firmer figure.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class OverviewReportTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, OverviewReport $report, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('reports.view')) {
            return $this->refuse('This token belongs to someone who cannot read reports.');
        }

        $days = (int) ($request->get('days') ?? 30);

        if (! in_array($days, OverviewReport::PERIODS, true)) {
            return $this->refuse('days must be one of 7, 30, 90, 365.');
        }

        $campaign = filled($request->get('campaign_id')) ? $scope->campaign($request->get('campaign_id')) : null;

        return $this->answer($report->build($days, Timezones::organisation(), $campaign?->id));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->description('Length of the period in days: 7, 30 (default), 90 or 365.'),
            'campaign_id' => $schema->string()->description('Optional campaign UUID to look at one campaign only.')->format('uuid'),
        ];
    }
}
