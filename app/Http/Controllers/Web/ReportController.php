<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\ReportSchedule;
use App\Models\ReportShare;
use App\Services\Reports\MessageReport;
use App\Services\Reports\OverviewReport;
use App\Services\Reports\ReportExporter;
use App\Support\Timezones;
use App\Support\UserLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Reports: on screen, as files, as read-only links for people without an account, and by email on
 * a schedule. Every one of them is written from the same numbers.
 */
class ReportController extends Controller
{
    public function __construct(
        private readonly OverviewReport $overview,
        private readonly MessageReport $messages,
        private readonly ReportExporter $exporter,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('reports.view'), 403);

        [$days, $campaignId] = $this->filters($request);

        return Inertia::render('reports/index', [
            'report' => $this->overview->build($days, Timezones::organisation(), $campaignId),
            'filters' => ['days' => $days, 'campaign' => $campaignId],
            'periods' => OverviewReport::PERIODS,
            'campaigns' => Campaign::query()->orderBy('name')->get(['id', 'name']),
            'labels' => ['cohorts' => collect(['active', 'at_risk', 'inactive', 'new', 'never_sent'])->mapWithKeys(fn (string $key): array => [$key => ReportExporter::cohort($key)]), 'weekdays' => ReportExporter::weekdays()],
            'shares' => $request->user()->can('reports.export') ? $this->shares(ReportShare::OVERVIEW) : [],
            'schedules' => $request->user()->can('reports.export')
                ? ReportSchedule::query()->with('creator:id,name')->latest('id')->get()->map(fn (ReportSchedule $schedule): array => [
                    'id' => $schedule->id,
                    'frequency' => $schedule->frequency,
                    'recipients' => $schedule->recipients,
                    'locale' => $schedule->locale,
                    'created_by' => $schedule->creator?->name,
                    'last_sent_at' => $schedule->last_sent_at?->toIso8601String(),
                ])
                : [],
            'can' => ['export' => $request->user()->can('reports.export')],
        ]);
    }

    public function download(Request $request): HttpResponse
    {
        abort_unless($request->user()->can('reports.export'), 403);

        $format = $this->format($request);
        [$days, $campaignId] = $this->filters($request);

        Audit::action('reports.downloaded', null, ['report' => 'overview', 'format' => $format, 'days' => $days]);

        return $this->exporter->download($format, 'overview', $this->overview->build($days, Timezones::organisation(), $campaignId), Timezones::organisation());
    }

    public function message(Request $request, Message $message): HttpResponse
    {
        $this->authorize('view', $message);
        abort_unless($request->user()->can('reports.export'), 403);

        $format = $this->format($request);

        Audit::action('reports.downloaded', $message, ['report' => 'message', 'format' => $format]);

        return $this->exporter->download($format, 'message', $this->messages->build($message), Timezones::organisation());
    }

    /**
     * Creates a read-only link. The address is shown once: only a hash of its token is kept.
     */
    public function share(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('reports.export'), 403);

        $data = $request->validate([
            'kind' => ['required', Rule::in([ReportShare::MESSAGE, ReportShare::OVERVIEW])],
            'message_id' => ['required_if:kind,message', 'nullable', 'uuid', 'exists:messages,id'],
            'days' => ['required_if:kind,overview', 'nullable', Rule::in(OverviewReport::PERIODS)],
            'campaign_id' => ['nullable', 'uuid', 'exists:campaigns,id'],
            'expires_in_days' => ['required', Rule::in([1, 7, 30, 90])],
        ]);

        $message = $data['kind'] === ReportShare::MESSAGE ? Message::query()->findOrFail($data['message_id']) : null;

        if ($message !== null) {
            $this->authorize('view', $message);
        }

        $token = Str::random(48);

        $share = ReportShare::create([
            'token_hash' => hash('sha256', $token),
            'kind' => $data['kind'],
            'message_id' => $message?->id,
            'campaign_id' => $message === null ? ($data['campaign_id'] ?? null) : null,
            'days' => $message === null ? (int) $data['days'] : null,
            'expires_at' => now()->addDays((int) $data['expires_in_days']),
            'created_by' => $request->user()->id,
        ]);

        Audit::action('reports.shared', $message, ['report' => $share->kind, 'share' => $share->id, 'expires_at' => $share->expires_at->toIso8601String()]);

        return back()->with('success', __('Link created. Copy it now: it is not shown again.'))->with('shared_link', route('reports.shared', $token));
    }

    public function revoke(Request $request, ReportShare $share): RedirectResponse
    {
        abort_unless($request->user()->can('reports.export'), 403);

        $share->update(['revoked_at' => now()]);

        Audit::action('reports.share-revoked', $share->message, ['share' => $share->id]);

        return back()->with('success', __('The link no longer works.'));
    }

    public function schedule(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('reports.export'), 403);

        $data = $request->validate([
            'frequency' => ['required', Rule::in(ReportSchedule::FREQUENCIES)],
            'recipients' => ['required', 'array', 'min:1', 'max:20'],
            'recipients.*' => ['required', 'email', 'max:255', 'distinct'],
            'locale' => ['required', Rule::in(UserLocale::ALLOWED)],
        ]);

        $schedule = ReportSchedule::create($data + ['created_by' => $request->user()->id]);

        Audit::action('reports.scheduled', null, ['schedule' => $schedule->id, 'frequency' => $schedule->frequency, 'recipients' => $schedule->recipients]);

        return back()->with('success', __('The report will be sent by email.'));
    }

    public function unschedule(Request $request, ReportSchedule $schedule): RedirectResponse
    {
        abort_unless($request->user()->can('reports.export'), 403);

        $schedule->delete();

        Audit::action('reports.unscheduled', null, ['schedule' => $schedule->id]);

        return back()->with('success', __('The report will no longer be sent.'));
    }

    /**
     * The links to a report that still work, for whoever may revoke them.
     *
     * @return list<array<string, mixed>>
     */
    public function shares(string $kind, ?Message $message = null): array
    {
        return ReportShare::query()
            ->where('kind', $kind)
            ->when($message, fn ($query) => $query->where('message_id', $message->id))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->with('creator:id,name')
            ->latest('id')
            ->get()
            ->map(fn (ReportShare $share): array => [
                'id' => $share->id,
                'days' => $share->days,
                'created_by' => $share->creator?->name,
                'created_at' => $share->created_at?->toIso8601String(),
                'expires_at' => $share->expires_at->toIso8601String(),
                'views' => $share->views,
                'last_viewed_at' => $share->last_viewed_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array{int, ?string}
     */
    private function filters(Request $request): array
    {
        $days = (int) $request->query('days', 30);
        $campaign = $request->query('campaign');

        return [
            in_array($days, OverviewReport::PERIODS, true) ? $days : 30,
            is_string($campaign) && Str::isUuid($campaign) && Campaign::query()->whereKey($campaign)->exists() ? $campaign : null,
        ];
    }

    private function format(Request $request): string
    {
        $format = (string) $request->query('format', 'pdf');
        abort_unless(in_array($format, ReportExporter::FORMATS, true), 404);

        return $format;
    }
}
