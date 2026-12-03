<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Jobs\RunSubscriberImport;
use App\Models\CustomField;
use App\Models\DataTransfer;
use App\Models\Tag;
use App\Services\SubscriberImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Importing subscribers from a file, in steps: upload, say what each column is and how people come
 * in, try it without writing anything, then run it in the background — and undo it if it was wrong.
 */
class ImportController extends Controller
{
    public function __construct(private readonly SubscriberImporter $importer) {}

    public function index(Request $request): Response
    {
        $this->allowed($request);

        return Inertia::render('imports/index', [
            'imports' => DataTransfer::query()->with('creator:id,name')->latest('id')->paginate(20)->through(fn (DataTransfer $transfer): array => $this->summary($transfer)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allowed($request);

        $request->validate(['file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,xlsx']]);

        $file = $request->file('file');
        $name = $file->getClientOriginalName();

        try {
            $inspection = $this->importer->inspect($file->getRealPath(), $name);
        } catch (Throwable $e) {
            return back()->withErrors(['file' => $e instanceof \RuntimeException ? $e->getMessage() : __('The file could not be read: is it a CSV or an Excel (.xlsx) file?')]);
        }

        $transfer = DataTransfer::create([
            'original_name' => mb_substr($name, 0, 255),
            'path' => $file->store('imports', DataTransfer::DISK),
            'file_hash' => hash_file('sha256', $file->getRealPath()),
            'total_rows' => $inspection['rows'],
            'columns' => $inspection['columns'],
            'options' => ['mapping' => $inspection['mapping'], 'existing' => 'update', 'status' => 'pending', 'tag_ids' => [], 'basis' => ''],
            'report' => ['sample' => $inspection['sample']],
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('imports.show', $transfer);
    }

    public function show(Request $request, DataTransfer $import): Response
    {
        $this->allowed($request);

        return Inertia::render('imports/show', [
            'import' => $this->summary($import) + [
                'columns' => $import->columns ?? [],
                'options' => $import->options ?? [],
                'report' => $import->report ?? [],
                'error' => $import->error,
                'undoable' => $import->status === DataTransfer::DONE && $import->subscribers()->exists(),
            ],
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name', 'is_testing']),
            'fields' => CustomField::query()->orderBy('position')->orderBy('id')->get(['key', 'label']),
            'reasons' => collect(['invalid', 'duplicate', 'suppressed', 'deleted'])->mapWithKeys(fn (string $code): array => [$code => SubscriberImporter::reason($code)]),
            'earlier' => DataTransfer::query()->where('file_hash', $import->file_hash)->whereKeyNot($import->id)->where('status', DataTransfer::DONE)->latest('id')->value('finished_at')?->toIso8601String(),
        ]);
    }

    /**
     * Saves how the file is to be read and tries it: nothing is written, nobody is emailed.
     */
    public function update(Request $request, DataTransfer $import): RedirectResponse
    {
        $this->allowed($request);
        abort_unless(in_array($import->status, [DataTransfer::UPLOADED, DataTransfer::CHECKED], true), 409);

        $fields = CustomField::query()->pluck('key')->map(fn (string $key): string => 'field:'.$key)->all();

        $data = $request->validate([
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', Rule::in([...SubscriberImporter::TARGETS, ...$fields])],
            'existing' => ['required', Rule::in(['update', 'skip'])],
            'status' => ['required', Rule::in(['pending', 'confirmed'])],
            'basis' => ['required_if:status,confirmed', 'nullable', 'string', 'min:10', 'max:500'],
            'tag_ids' => ['array'],
            'tag_ids.*' => ['uuid', 'exists:tags,id'],
        ], ['basis.required_if' => __('Say how these people agreed to receive the newsletter.')]);

        $mapping = collect($data['mapping'])->filter()->mapWithKeys(fn (string $target, int|string $index): array => [(int) $index => $target]);

        if (! $mapping->contains('email')) {
            return back()->withErrors(['mapping' => __('Choose the column that holds the email address.')]);
        }

        if ($mapping->duplicates()->isNotEmpty()) {
            return back()->withErrors(['mapping' => __('Two columns cannot be read as the same thing.')]);
        }

        $import->update(['options' => [
            'mapping' => $mapping->all(),
            'existing' => $data['existing'],
            'status' => $data['status'],
            'basis' => $data['status'] === 'confirmed' ? trim((string) $data['basis']) : '',
            'tag_ids' => array_values($data['tag_ids'] ?? []),
        ]]);

        $sample = $import->report['sample'] ?? [];
        $import->update(['status' => DataTransfer::CHECKED, 'report' => $this->importer->run($import->refresh(), trial: true) + ['sample' => $sample, 'trial' => true]]);

        return back();
    }

    public function start(Request $request, DataTransfer $import): RedirectResponse
    {
        $this->allowed($request);

        $queued = DataTransfer::query()->whereKey($import->id)->where('status', DataTransfer::CHECKED)->update(['status' => DataTransfer::QUEUED]);

        if ($queued === 0) {
            return back()->with('error', __('Check the file first.'));
        }

        RunSubscriberImport::dispatch($import->id);

        return back()->with('success', __('The import has started: you can leave this page.'));
    }

    public function leftOut(Request $request, DataTransfer $import): StreamedResponse
    {
        $this->allowed($request);
        abort_unless(Storage::disk(DataTransfer::DISK)->exists($import->errorsPath()), 404);

        return Storage::disk(DataTransfer::DISK)->download($import->errorsPath(), 'left-out-'.$import->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function undo(Request $request, DataTransfer $import): RedirectResponse
    {
        $this->allowed($request);
        abort_unless($import->status === DataTransfer::DONE, 409);

        $result = $this->importer->undo($import);
        $import->update(['status' => DataTransfer::UNDONE, 'report' => ($import->report ?? []) + ['undo' => $result]]);

        Audit::action('subscribers.import-undone', null, ['import' => $import->id] + $result);

        return back()->with('success', __(':removed people removed. :kept had already received a message and stay.', $result));
    }

    public function destroy(Request $request, DataTransfer $import): RedirectResponse
    {
        $this->allowed($request);
        abort_if($import->isBusy(), 409);

        $import->delete();

        return redirect()->route('imports.index')->with('success', __('Import removed from the list. The people it added stay.'));
    }

    private function allowed(Request $request): void
    {
        abort_unless($request->user()->can('subscribers.import'), 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(DataTransfer $transfer): array
    {
        return [
            'id' => $transfer->id,
            'status' => $transfer->status,
            'file' => $transfer->original_name,
            'total' => $transfer->total_rows,
            'processed' => $transfer->processed_rows,
            'created' => $transfer->report['created'] ?? null,
            'updated' => $transfer->report['updated'] ?? null,
            'left_out' => $transfer->report['left_out_total'] ?? null,
            'trial' => (bool) ($transfer->report['trial'] ?? false),
            'created_by' => $transfer->creator?->name,
            'created_at' => $transfer->created_at?->toIso8601String(),
            'finished_at' => $transfer->finished_at?->toIso8601String(),
        ];
    }
}
