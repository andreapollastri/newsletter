<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\Reports\OverviewReport;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

class ReportController extends Controller
{
    #[OA\Get(
        path: '/api/v1/reports/overview', operationId: 'reportsOverview', summary: 'How the newsletter is doing over a period', description: 'Headline numbers against the period before, activity over time, growth of the list, sources, engagement groups, best time to send, messages and campaigns. Days are those of the organisation\'s time zone.', tags: ['Reports'],
        parameters: [
            new OA\Parameter(name: 'days', in: 'query', required: false, schema: new OA\Schema(type: 'integer', enum: [7, 30, 90, 365], default: 30)),
            new OA\Parameter(name: 'campaign_id', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [new OA\Response(response: 200, description: 'The report')],
    )]
    public function overview(Request $request, OverviewReport $report): JsonResponse
    {
        abort_unless($request->user()->can('reports.view'), 403);

        $data = $request->validate([
            'days' => ['sometimes', 'integer', Rule::in(OverviewReport::PERIODS)],
            'campaign_id' => ['sometimes', 'uuid', Rule::exists(Campaign::class, 'id')],
        ]);

        return response()->json($report->build((int) ($data['days'] ?? 30), Timezones::organisation(), $data['campaign_id'] ?? null));
    }
}
