<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Models\ContentVersion;
use App\Models\Message;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Template;
use App\Support\NewsletterHtml;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The version history of a draft message or of a template: list, look at one, name it, bring it
 * back, start a new message from it.
 */
class ContentVersionController extends Controller
{
    /** @var array<int, string> names of the segments, for showing versions */
    private array $segments = [];

    public function index(Request $request, string $subject): JsonResponse
    {
        $model = $this->subject($request, $subject);

        // Content written before versions existed, or by a tool that does not record them, still gets
        // a first entry: the history is never empty.
        if ($model->versions()->doesntExist()) {
            $model->recordVersion();
        }

        $templates = Template::query()->pluck('name', 'id');
        $tags = Tag::query()->pluck('name', 'id');
        $this->segments = Segment::query()->pluck('name', 'id')->all();

        return response()->json([
            'current' => $this->describe($model->versionSnapshot(), $templates->all(), $tags->all()),
            'versions' => $model->versions()->get()->map(fn (ContentVersion $version): array => [
                'number' => $version->number,
                'name' => $version->name,
                'author' => $version->author_label,
                'saved_at' => $version->updated_at?->toIso8601String(),
                'is_sent' => $version->is_sent,
                'restored_from' => $version->restored_from,
                'content' => $this->describe($version->snapshot, $templates->all(), $tags->all()),
            ]),
            'canRestore' => $this->canRestore($model),
        ]);
    }

    /**
     * The version as an email, in the same sandbox as every other preview.
     */
    public function preview(Request $request, string $subject, int $number): Response
    {
        $model = $this->subject($request, $subject);
        $snapshot = $this->version($model, $number)->snapshot;

        if ($model instanceof Message) {
            $draft = $model->replicate()->forceFill(array_intersect_key($snapshot, array_flip(['subject', 'html_content', 'template_id'])));
            $draft->id = $model->id;
            $html = NewsletterHtml::preview($draft, $request->user()->name, $request->user()->email);
        } else {
            $html = NewsletterHtml::fillPlaceholders(
                NewsletterHtml::withBadge(NewsletterHtml::mergeIntoTemplate((string) ($snapshot['html_content'] ?? ''), NewsletterHtml::SAMPLE_BODY)),
                $request->user()->name,
                $request->user()->email,
                '#',
            );
        }

        return response($html)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src *")
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * A name keeps a version from being folded into the next save, and from being pruned.
     */
    public function update(Request $request, string $subject, int $number): RedirectResponse
    {
        $model = $this->subject($request, $subject);
        $version = $this->version($model, $number);

        $data = $request->validate(['name' => ['nullable', 'string', 'max:120']]);

        $version->timestamps = false;
        $version->forceFill(['name' => filled($data['name'] ?? null) ? trim($data['name']) : null])->save();

        return back()->with('success', __('Version saved.'));
    }

    public function restore(Request $request, string $subject, int $number): RedirectResponse
    {
        $model = $this->subject($request, $subject);
        $version = $this->version($model, $number);

        abort_unless($this->canRestore($model), 422, __('Only a draft can be brought back to an earlier version.'));
        $this->authorize('update', $model);

        $restored = $model->restoreVersion($version, $request->user());

        Audit::action($request->route('kind').'s.version-restored', $model, ['version' => $version->number, 'new_version' => $restored->number]);

        return back()->with('success', __('Version :number restored.', ['number' => $version->number]));
    }

    /**
     * A new draft message that starts from a version (messages only).
     */
    public function duplicate(Request $request, string $subject, int $number): RedirectResponse
    {
        $model = $this->subject($request, $subject);
        abort_unless($model instanceof Message, 404);
        $this->authorize('create', Message::class);

        $version = $this->version($model, $number);

        $copy = DB::transaction(function () use ($model, $version, $request): Message {
            $copy = $model->replicate(['scheduled_at', 'sent_at']);
            $copy->status = MessageStatus::Draft;
            $copy->save();
            $copy->applyVersionSnapshot($version->snapshot);
            $copy->forceFill(['subject' => $copy->subject.' ('.__('Copy').')'])->save();
            $copy->recordDraftVersion($request->user());

            return $copy;
        });

        return redirect()->route('messages.edit', $copy)->with('success', __('New draft created successfully'));
    }

    /**
     * The kind (`message` or `template`) is fixed by the route, not chosen by the caller.
     */
    private function subject(Request $request, string $id): Message|Template
    {
        $model = match ($request->route('kind')) {
            'message' => Message::query()->findOrFail($id),
            'template' => Template::query()->findOrFail($id),
            default => abort(404),
        };

        // The history can be read after the message has gone out too; changing it is for those who
        // may write the content.
        $this->authorize('view', $model);
        abort_unless($request->user()->can($model instanceof Message ? 'messages.update' : 'templates.manage'), 403);

        return $model;
    }

    private function version(Message|Template $model, int $number): ContentVersion
    {
        return $model->version($number) ?? abort(404);
    }

    private function canRestore(Message|Template $model): bool
    {
        return ! $model instanceof Message || $model->status === MessageStatus::Draft;
    }

    /**
     * A snapshot with the names people know instead of identifiers.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, string>  $templates
     * @param  array<string, string>  $tags
     * @return array<string, mixed>
     */
    private function describe(array $snapshot, array $templates, array $tags): array
    {
        $names = fn (mixed $ids): array => array_values(array_map(
            fn (string $id): string => $tags[$id] ?? __('deleted tag'),
            array_filter((array) $ids, is_string(...)),
        ));

        return array_filter([
            'name' => $snapshot['name'] ?? null,
            'subject' => $snapshot['subject'] ?? null,
            'template' => array_key_exists('template_id', $snapshot) ? ($templates[(string) $snapshot['template_id']] ?? __('deleted template')) : null,
            'segment' => isset($snapshot['segment_id']) ? ($this->segments[$snapshot['segment_id']] ?? __('deleted segment')) : (array_key_exists('subject', $snapshot) ? '' : null),
            'tags' => array_key_exists('tag_ids', $snapshot) ? $names($snapshot['tag_ids']) : null,
            'excluded_tags' => array_key_exists('excluded_tag_ids', $snapshot) ? $names($snapshot['excluded_tag_ids']) : null,
            'html_content' => (string) ($snapshot['html_content'] ?? ''),
        ], fn (mixed $value): bool => $value !== null);
    }
}
