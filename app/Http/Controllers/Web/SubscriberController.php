<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Enums\SubscriberStatus;
use App\Http\Controllers\Controller;
use App\Models\Consent;
use App\Models\CustomField;
use App\Models\MessageSend;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Services\SubscriberPrivacy;
use App\Services\SubscriberTimeline;
use App\Support\SegmentRules;
use App\Support\UserLocale;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubscriberController extends Controller
{
    private const array SORTABLE = ['email', 'name', 'status', 'created_at', 'confirmed_at'];

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Subscriber::class);

        $filters = $this->filters($request);

        return Inertia::render('subscribers/index', [
            'filters' => $filters,
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name', 'is_testing']),
            'segments' => $request->user()->can('segments.view') ? Segment::query()->orderBy('name')->get(['id', 'name']) : [],
            'fields' => $this->fieldDefinitions(),
            'counts' => Subscriber::query()->toBase()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
            'subscribers' => $this->query($filters)
                ->with('tags:id,name', 'fieldValues.field')
                ->paginate(25)
                ->withQueryString()
                ->through(fn (Subscriber $subscriber): array => $this->row($subscriber)),
        ]);
    }

    public function show(Subscriber $subscriber, SubscriberTimeline $timeline): Response
    {
        $this->authorize('view', $subscriber);

        $subscriber->load('tags:id,name', 'unsubscribedFromMessage:id,subject', 'fieldValues.field');

        return Inertia::render('subscribers/show', [
            'subscriber' => $this->row($subscriber) + [
                'unsubscribed_at' => $subscriber->unsubscribed_at?->toIso8601String(),
                'unsubscribed_from' => $subscriber->unsubscribedFromMessage?->subject,
                'unsubscribe_reason' => $subscriber->unsubscribe_reason,
                'unsubscribe_comment' => $subscriber->unsubscribe_comment,
                'paused_until' => $subscriber->isPaused() ? $subscriber->paused_until->toIso8601String() : null,
            ],
            'timeline' => $timeline->for($subscriber),
            'reasons' => Subscriber::unsubscribeReasons(),
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name', 'is_testing']),
            'fields' => $this->fieldDefinitions(),
            'consents' => $subscriber->consents()->with('recorder:id,name')->latest('id')->get()->map(fn (Consent $consent): array => [
                'id' => $consent->id,
                'source' => $consent->source,
                'proof_captured' => $consent->proof_captured,
                'wording' => $consent->wording,
                'requested_at' => $consent->requested_at?->toIso8601String(),
                'request_ip' => $consent->request_ip,
                'granted_at' => $consent->granted_at?->toIso8601String(),
                'ip_address' => $consent->ip_address,
                'recorded_by' => $consent->recorder?->name,
                'revoked_at' => $consent->revoked_at?->toIso8601String(),
                'revoked_source' => $consent->revoked_source,
            ]),
            'can' => [
                'export' => request()->user()->can('subscribers.export'),
                'erase' => request()->user()->can('subscribers.erase'),
            ],
            'sends' => $subscriber->messageSends()
                ->with('message:id,subject')
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (MessageSend $send): array => [
                    'id' => $send->id,
                    'message_id' => $send->message_id,
                    'subject' => $send->message?->subject,
                    'sent_at' => $send->sent_at?->toIso8601String(),
                    'failed_at' => $send->failed_at?->toIso8601String(),
                    'error' => $send->error_message,
                    'opens' => $send->opens_count,
                    'clicks' => $send->clicks_count,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Subscriber::class);

        $data = $this->validated($request);

        $subscriber = new Subscriber(['email' => $data['email'], 'name' => $data['name'] ?? null]);
        $this->applyStatus($subscriber, SubscriberStatus::from($data['status']));
        $subscriber->save();
        $subscriber->tags()->sync($data['tags'] ?? []);
        $subscriber->setFields($data['fields'] ?? []);

        return back()->with('success', __('Subscriber created.'));
    }

    public function update(Request $request, Subscriber $subscriber): RedirectResponse
    {
        $this->authorize('update', $subscriber);

        $data = $this->validated($request, $subscriber);

        $subscriber->fill(['email' => $data['email'], 'name' => $data['name'] ?? null] + array_intersect_key($data, ['locale' => true, 'do_not_track' => true]));
        $this->applyStatus($subscriber, SubscriberStatus::from($data['status']));
        $subscriber->save();
        $subscriber->tags()->sync($data['tags'] ?? []);
        $subscriber->setFields($data['fields'] ?? []);

        return back()->with('success', __('Subscriber saved.'));
    }

    public function destroy(Subscriber $subscriber): RedirectResponse
    {
        $this->authorize('delete', $subscriber);

        $subscriber->delete();

        return redirect()->route('subscribers.index')->with('success', __('Subscriber deleted.'));
    }

    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['delete', 'tag', 'untag'])],
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['uuid'],
            'tag_id' => ['required_unless:action,delete', 'nullable', 'uuid', 'exists:tags,id'],
        ]);

        abort_unless($request->user()->can($data['action'] === 'delete' ? 'subscribers.delete' : 'subscribers.update'), 403);

        $subscribers = Subscriber::query()->whereKey($data['ids'])->get();

        DB::transaction(function () use ($subscribers, $data): void {
            foreach ($subscribers as $subscriber) {
                match ($data['action']) {
                    'delete' => $subscriber->delete(),
                    'tag' => $subscriber->tags()->syncWithoutDetaching([$data['tag_id']]),
                    'untag' => $subscriber->tags()->detach($data['tag_id']),
                };
            }
        });

        Audit::action('subscribers.bulk-'.$data['action'], null, ['count' => $subscribers->count(), 'tag_id' => $data['tag_id'] ?? null]);

        return back()->with('success', trans_choice(':count subscriber updated.|:count subscribers updated.', $subscribers->count(), ['count' => $subscribers->count()]));
    }

    /**
     * The current list (same filters) as CSV. Cells that a spreadsheet would run as a formula are neutralised.
     */
    public function export(Request $request): StreamedResponse
    {
        abort_unless($request->user()->can('subscribers.export'), 403);

        $filters = $this->filters($request);
        $query = $this->query($filters)->with('tags:id,name');

        Audit::action('subscribers.exported', null, ['filters' => array_filter($filters), 'rows' => (clone $query)->count()]);

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $keys = CustomField::query()->orderBy('position')->orderBy('id')->pluck('key')->all();
            fputcsv($out, ['email', 'name', 'status', 'tags', 'confirmed_at', 'unsubscribed_at', 'created_at', ...$keys]);

            $query->with('fieldValues.field')->lazy(500)->each(function (Subscriber $subscriber) use ($out, $keys): void {
                $fields = $subscriber->fields();

                fputcsv($out, array_map(self::safeCell(...), [
                    $subscriber->email,
                    (string) $subscriber->name,
                    $subscriber->status->value,
                    $subscriber->tags->pluck('name')->implode(', '),
                    (string) $subscriber->confirmed_at?->toIso8601String(),
                    (string) $subscriber->unsubscribed_at?->toIso8601String(),
                    (string) $subscriber->created_at?->toIso8601String(),
                    // Several choices are joined by "|", the way an import reads them back.
                    ...array_map(fn (string $key): string => match (true) {
                        ! array_key_exists($key, $fields) => '',
                        is_bool($fields[$key]) => $fields[$key] ? '1' : '0',
                        is_array($fields[$key]) => implode('|', $fields[$key]),
                        default => (string) $fields[$key],
                    }, $keys),
                ]));
            });

            fclose($out);
        }, 'subscribers-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Everything held about one person, as a file to hand over (right of access and portability).
     */
    public function personalData(Request $request, Subscriber $subscriber, SubscriberPrivacy $privacy): JsonResponse
    {
        $this->authorize('view', $subscriber);
        abort_unless($request->user()->can('subscribers.export'), 403);

        Audit::action('subscribers.personal-data-exported', $subscriber);

        return response()->json($privacy->export($subscriber), 200, [
            'Content-Disposition' => 'attachment; filename="personal-data-'.Str::slug($subscriber->email).'.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The right to be forgotten. The address typed must match: this cannot be undone.
     */
    public function erase(Request $request, Subscriber $subscriber, SubscriberPrivacy $privacy): RedirectResponse
    {
        $this->authorize('view', $subscriber);
        abort_unless($request->user()->can('subscribers.erase'), 403);

        $request->validate(['email' => ['required', 'string', Rule::in([$subscriber->email])]], ['email.in' => __('Type the address exactly to confirm.')]);

        $privacy->erase($subscriber, $request->user());

        return redirect()->route('subscribers.index')->with('success', __('Personal data erased. The address is now on the suppression list.'));
    }

    /**
     * @return array{search: string, status: ?string, tag: ?string, sort: string, direction: string}
     */
    private function filters(Request $request): array
    {
        $status = (string) $request->query('status');
        $sort = (string) $request->query('sort', 'created_at');

        return [
            'search' => trim((string) $request->query('search')),
            'status' => SubscriberStatus::tryFrom($status)?->value,
            'tag' => Str::isUuid((string) $request->query('tag')) ? (string) $request->query('tag') : null,
            // Who matches a segment right now: only for who may see segments.
            'segment' => $request->user()->can('segments.view') && Segment::query()->whereKey((int) $request->query('segment'))->exists() ? (int) $request->query('segment') : null,
            'sort' => in_array($sort, self::SORTABLE, true) ? $sort : 'created_at',
            'direction' => $request->query('direction') === 'asc' ? 'asc' : 'desc',
        ];
    }

    /**
     * @param  array{search: string, status: ?string, tag: ?string, segment: ?int, sort: string, direction: string}  $filters
     * @return Builder<Subscriber>
     */
    private function query(array $filters): Builder
    {
        return Subscriber::query()
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereLike('email', "%{$filters['search']}%")
                ->orWhereLike('name', "%{$filters['search']}%")))
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['tag'], fn (Builder $query, string $tag) => $query->whereHas('tags', fn (Builder $inner) => $inner->where('tags.id', $tag)))
            ->when($filters['segment'], fn (Builder $query, int $segment) => SegmentRules::apply($query, Segment::query()->findOrFail($segment)->rules))
            ->orderBy($filters['sort'], $filters['direction'])
            ->orderBy('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Subscriber $subscriber): array
    {
        return [
            'id' => $subscriber->id,
            'email' => $subscriber->email,
            'name' => $subscriber->name,
            'status' => $subscriber->status->value,
            'tags' => $subscriber->tags->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name])->all(),
            'fields' => (object) $subscriber->fields(),
            'confirmed_at' => $subscriber->confirmed_at?->toIso8601String(),
            'created_at' => $subscriber->created_at?->toIso8601String(),
            'locale' => $subscriber->locale,
            'do_not_track' => $subscriber->do_not_track,
        ];
    }

    /**
     * @return list<array{id: int, key: string, label: string, type: string, options: list<string>}>
     */
    private function fieldDefinitions(): array
    {
        return CustomField::query()->orderBy('position')->orderBy('id')->get()->map(CustomFieldController::row(...))->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Subscriber $subscriber = null): array
    {
        $notSuppressed = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && app(SubscriberPrivacy::class)->isSuppressed($value)) {
                $fail(__('This address is on the suppression list: it asked not to be contacted again.'));
            }
        };

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('subscribers', 'email')->ignore($subscriber), $notSuppressed],
            'name' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::enum(SubscriberStatus::class)],
            'tags' => ['array'],
            'tags.*' => ['uuid', 'exists:tags,id'],
            'fields' => ['nullable', 'array'],
            'locale' => ['sometimes', 'nullable', Rule::in(UserLocale::ALLOWED)],
            'do_not_track' => ['sometimes', 'boolean'],
        ]);

        // Each custom field is checked against its own type before anything is saved.
        foreach (CustomField::query()->whereIn('key', array_keys($data['fields'] ?? []))->get() as $field) {
            try {
                $field->parse($data['fields'][$field->key]);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(["fields.{$field->key}" => __('This value does not fit the field.')]);
            }
        }

        return $data;
    }

    private function applyStatus(Subscriber $subscriber, SubscriberStatus $status): void
    {
        if ($subscriber->status === $status) {
            return;
        }

        $subscriber->status = $status;

        if ($status === SubscriberStatus::Confirmed) {
            $subscriber->confirmed_at ??= now();
            $subscriber->unsubscribed_at = null;
            $subscriber->confirmation_token = null;
        } elseif ($status === SubscriberStatus::Unsubscribed) {
            $subscriber->unsubscribed_at ??= now();
        } elseif ($status === SubscriberStatus::Pending) {
            $subscriber->confirmation_token ??= Str::random(64);
        }
    }

    /**
     * A leading =, +, - or @ makes a spreadsheet evaluate the cell.
     */
    private static function safeCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
