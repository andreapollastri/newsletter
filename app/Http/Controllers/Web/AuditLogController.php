<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\User;
use App\Support\Timezones;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('audit.view'), 403);

        $filters = $this->filters($request);

        return Inertia::render('audit/index', [
            'filters' => $filters,
            'canExport' => $request->user()->can('audit.export'),
            'people' => User::query()->orderBy('name')->get(['id', 'name', 'email']),
            'events' => Activity::query()->toBase()->distinct()->orderBy('event')->pluck('event')->filter()->values(),
            'entries' => $this->query($filters, $request->user())
                ->paginate(30)
                ->withQueryString()
                ->through(fn (Activity $activity): array => $this->row($activity)),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($request->user()->can('audit.export'), 403);

        $filters = $this->filters($request);
        $query = $this->query($filters, $request->user());
        $zone = Timezones::forUser($request->user());

        Audit::action('audit.exported', null, ['filters' => array_filter($filters), 'rows' => (clone $query)->count()]);

        return response()->streamDownload(function () use ($query, $zone): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ["time ({$zone})", 'time (UTC)', 'log', 'event', 'actor', 'subject', 'ip', 'user_agent', 'details']);

            $query->lazy(500)->each(function (Activity $activity) use ($out, $zone): void {
                fputcsv($out, [
                    $activity->created_at?->copy()->setTimezone($zone)->toIso8601String(),
                    $activity->created_at?->toIso8601String(),
                    $activity->log_name,
                    $activity->event,
                    $activity->causer_label,
                    $activity->subject_label,
                    $activity->ip_address,
                    $activity->user_agent,
                    json_encode(['changes' => $activity->attribute_changes, 'properties' => $activity->properties], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            });

            fclose($out);
        }, 'audit-log-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array{search: string, event: ?string, log: ?string, user: ?int, ip: ?string, from: ?string, to: ?string}
     */
    private function filters(Request $request): array
    {
        $date = fn (string $key): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($key)) === 1 ? (string) $request->query($key) : null;

        return [
            'search' => trim((string) $request->query('search')),
            'event' => $request->query('event') ?: null,
            'log' => $request->query('log') ?: null,
            'user' => $request->query('user') ? (int) $request->query('user') : null,
            'ip' => $request->query('ip') ?: null,
            'from' => $date('from'),
            'to' => $date('to'),
        ];
    }

    /**
     * @param  array{search: string, event: ?string, log: ?string, user: ?int, ip: ?string, from: ?string, to: ?string}  $filters
     * @return Builder<Activity>
     */
    private function query(array $filters, User $viewer): Builder
    {
        $zone = Timezones::forUser($viewer);

        return Activity::query()
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('subject_label', 'like', "%{$filters['search']}%")
                ->orWhere('causer_label', 'like', "%{$filters['search']}%")
                ->orWhere('event', 'like', "%{$filters['search']}%")))
            ->when($filters['event'], fn (Builder $query, string $event) => $query->where('event', $event))
            ->when($filters['log'], fn (Builder $query, string $log) => $query->where('log_name', $log))
            ->when($filters['user'], fn (Builder $query, int $id) => $query->where('causer_type', User::class)->where('causer_id', (string) $id))
            ->when($filters['ip'], fn (Builder $query, string $ip) => $query->where('ip_address', $ip))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->where('created_at', '>=', Timezones::dayRangeInUtc($from, $from, $zone)[0]))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->where('created_at', '<=', Timezones::dayRangeInUtc($to, $to, $zone)[1]))
            ->latest('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Activity $activity): array
    {
        return [
            'id' => $activity->id,
            'log' => $activity->log_name,
            'event' => $activity->event,
            'actor' => $activity->causer_label,
            'subject' => $activity->subject_label,
            'subject_type' => $activity->subject_type === null ? null : class_basename($activity->subject_type),
            'ip' => $activity->ip_address,
            'user_agent' => $activity->user_agent,
            'changes' => $activity->attribute_changes,
            'properties' => $activity->properties,
            'at' => $activity->created_at?->toIso8601String(),
        ];
    }
}
