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

#[Name('newsletter-report')]
#[Title('Delivery report between two dates')]
#[Description('Delivery figures between two dates of your choice, for every campaign or one: totals (sends, failed sends, opens, clicks, bounces), the same per message, and sends day by day. Opens and clicks here are sums of what each send counted, not people: for people and rates use overview-report (a period against the one before) or message-report (one message).')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class NewsletterReportTool extends Tool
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

        return $this->answer($this->reporting->build(
            $scope->user(),
            $campaign?->id,
            Carbon::parse($validated['start_date'])->startOfDay(),
            Carbon::parse($validated['end_date'])->endOfDay(),
        ));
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
                ->description('Optional campaign UUID to scope the report.')
                ->format('uuid'),
        ];
    }
}
