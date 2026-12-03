<?php

namespace App\Mcp\Tools;

use App\Models\Campaign;
use App\Services\Reports\OverviewReport;
use App\Support\Timezones;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('How the newsletter is doing over the last 7, 30, 90 or 365 days against the period before: emails sent, open, click, bounce and unsubscribe rates, new subscribers, activity over time, growth of the list, where new people came from, engagement groups (active, at risk, inactive), best time to send (weekday × hour), messages and campaigns of the period. The same numbers the Reports page shows. Opens by machines are left out; the open rate is an estimate, clicks are the firmer figure.')]
#[IsReadOnly]
class OverviewReportTool extends Tool
{
    public function handle(Request $request, OverviewReport $report): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->can('reports.view')) {
            return Response::error('This token belongs to someone who cannot read reports.');
        }

        $days = (int) ($request->get('days') ?? 30);
        $campaign = $request->get('campaign_id');

        if (! in_array($days, OverviewReport::PERIODS, true)) {
            return Response::error('days must be one of 7, 30, 90, 365.');
        }

        if ($campaign !== null && (! Str::isUuid($campaign) || ! Campaign::query()->whereKey($campaign)->exists())) {
            return Response::error('There is no campaign with this id.');
        }

        return Response::json($report->build($days, Timezones::organisation(), $campaign));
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
