<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Services\NewsletterReportingService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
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

#[Name('send-history-analysis')]
#[Title('Send history with highlights')]
#[Description('The delivery report between two dates (the same as newsletter-report) with a few sentences that read it: the totals, the message that went to the most people, how many days had sends. A quick way into a period before looking closer.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SendHistoryAnalysisTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function __construct(
        protected NewsletterReportingService $reporting,
    ) {}

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('reports.view')) {
            return $this->refuse('This token belongs to someone who cannot read reports.');
        }

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'campaign_id' => ['nullable', 'string'],
        ], [], [
            'start_date' => 'start date',
            'end_date' => 'end date',
        ]);

        $campaign = filled($validated['campaign_id'] ?? null) ? $scope->campaign($validated['campaign_id']) : null;

        $report = $this->reporting->build(
            $scope->user(),
            $campaign?->id,
            Carbon::parse($validated['start_date'])->startOfDay(),
            Carbon::parse($validated['end_date'])->endOfDay(),
        );

        $highlights = [];
        $summary = $report['summary'];

        $highlights[] = "Sends recorded: {$summary['sends']}, failed: {$summary['failed_sends']}, tracked opens (sum of per-send counters): {$summary['opens']}, clicks (sum): {$summary['clicks']}, bounces in window: {$summary['bounces']}.";

        $byMessage = $report['by_message'];
        if ($byMessage !== []) {
            $top = $byMessage[0];
            $highlights[] = "Top message by volume: «{$top['subject']}» ({$top['sends']} sends, campaign {$top['campaign_name']}).";
        } else {
            $highlights[] = 'No sends with sent_at in this period for the selected scope.';
        }

        if (($report['timeseries'] ?? []) !== []) {
            $days = count($report['timeseries']);
            $highlights[] = "Daily send series has {$days} day bucket(s) in range.";
        }

        return $this->answer([
            'report' => $report,
            'highlights' => $highlights,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'start_date' => $schema->string()
                ->description('Inclusive period start (YYYY-MM-DD).')
                ->required(),
            'end_date' => $schema->string()
                ->description('Inclusive period end (YYYY-MM-DD).')
                ->required(),
            'campaign_id' => $schema->string()
                ->description('Optional campaign UUID.')
                ->format('uuid'),
        ];
    }
}
