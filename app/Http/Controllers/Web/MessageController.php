<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Jobs\SendNewsletterEmail;
use App\Mail\NewsletterMail;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\ReportShare;
use App\Models\SavedBlock;
use App\Models\Segment;
use App\Models\SenderIdentity;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Template;
use App\Models\User;
use App\Services\AbTest;
use App\Services\MailProviders;
use App\Services\MessageCompletionService;
use App\Services\MessageDispatchService;
use App\Services\MessageRenderer;
use App\Services\Reports\MessageReport;
use App\Support\EmailBlocks;
use App\Support\EmailTheme;
use App\Support\MessageChecklist;
use App\Support\NewsletterHtml;
use App\Support\PlainText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class MessageController extends Controller
{
    private const array RECIPIENT_FILTERS = ['all', 'opened', 'clicked', 'not_opened', 'bounced', 'failed'];

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Message::class);

        $user = $request->user();
        $search = trim((string) $request->query('search'));
        $status = MessageStatus::tryFrom((string) $request->query('status'))?->value;
        $campaign = $request->query('campaign') ?: null;

        return Inertia::render('messages/index', [
            'filters' => ['search' => $search, 'status' => $status, 'campaign' => $campaign],
            'campaigns' => Campaign::query()->orderBy('name')->get(['id', 'name']),
            'messages' => Message::query()
                ->with(['campaign:id,name', 'tags:id,name', 'excludedTags:id,name'])
                ->withCount(['sends as emails_sent_count' => fn (Builder $query) => $query->whereNotNull('sent_at')])
                ->withSum(['sends as opens_sum' => fn (Builder $query) => $query->whereNotNull('sent_at')], 'opens_count')
                // Sent messages that only went to testing tags are not part of the list (2.x).
                ->excludeSentTestingOnly()
                ->unless($user->can('messages.view-sent'), fn (Builder $query) => $query->whereNotIn('status', [MessageStatus::Sent, MessageStatus::Sending, MessageStatus::Paused]))
                ->when($search !== '', fn (Builder $query) => $query->whereLike('subject', "%{$search}%"))
                ->when($status, fn (Builder $query, string $value) => $query->where('status', $value))
                ->when($campaign, fn (Builder $query, string $value) => $query->where('campaign_id', $value))
                ->latest()
                ->paginate(20)
                ->withQueryString()
                ->through(fn (Message $message): array => self::row($message, $user)),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Message::class);

        return Inertia::render('messages/edit', $this->formOptions($request->user()) + [
            'message' => [
                'id' => null,
                'campaign_id' => $request->query('campaign') ?: null,
                'template_id' => null,
                'subject' => '',
                'html_content' => '',
                'status' => MessageStatus::Draft->value,
                'scheduled_at' => null,
                'tag_ids' => [],
                'excluded_tag_ids' => [],
                // "Write a message for this segment", from the segments page.
                'segment_id' => Segment::query()->whereKey((int) $request->query('segment'))->value('id'),
                'preheader' => '',
                'sender_identity_id' => null,
                'text_content' => '',
                'ab_test' => null,
                'blocks' => null,
            ],
            'checklist' => [],
            'can' => ['update' => true, 'delete' => false, 'send' => false],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Message::class);

        $data = $this->validated($request);

        $message = DB::transaction(function () use ($data, $request): Message {
            $message = Message::create($data['attributes']);
            $message->tags()->sync($data['tag_ids']);
            $message->excludedTags()->sync($data['excluded_tag_ids']);
            $message->recordDraftVersion($request->user(), leavingDraft: true);

            return $message;
        });

        return redirect()->route('messages.edit', $message)->with('success', __('Message created.'));
    }

    /**
     * The report of a message: the numbers, and the list of who received it.
     */
    public function show(Request $request, Message $message, MessageReport $reports, ReportController $shares, AbTest $tests): Response
    {
        $this->authorize('view', $message);

        $search = trim((string) $request->query('search'));
        $show = in_array($request->query('show'), self::RECIPIENT_FILTERS, true) ? $request->query('show') : 'all';
        $canExport = $request->user()->can('reports.export');

        return Inertia::render('messages/show', [
            'message' => self::row($message, $request->user()) + [
                'template' => $message->template?->name,
                'created_at' => $message->created_at?->toIso8601String(),
            ],
            'report' => $reports->build($message),
            'variants' => $tests->standings($message),
            'test' => $message->ab_test,
            'filters' => ['search' => $search, 'show' => $show],
            'sends' => MessageSend::query()
                ->where('message_id', $message->id)
                ->with(['subscriber' => fn ($subscriber) => $subscriber->withTrashed()->select('id', 'email', 'name', 'deleted_at'), 'bounce:id,message_send_id,type'])
                ->when($search !== '', fn (Builder $query) => $query->whereHas('subscriber', fn (Builder $inner) => $inner
                    ->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%")))
                ->when($show !== 'all', fn (Builder $query) => match ($show) {
                    'opened' => $query->where('opens_count', '>', 0),
                    'clicked' => $query->where('clicks_count', '>', 0),
                    'not_opened' => $query->whereNotNull('sent_at')->where('opens_count', 0)->whereDoesntHave('bounce'),
                    'bounced' => $query->whereHas('bounce'),
                    default => $query->whereNull('sent_at')->whereNotNull('failed_at'),
                })
                ->latest('sent_at')
                ->orderBy('id')
                ->paginate(25)
                ->withQueryString()
                ->through(fn (MessageSend $send): array => [
                    'id' => $send->id,
                    'subscriber_id' => $send->subscriber?->trashed() ? null : $send->subscriber_id,
                    'email' => $send->subscriber?->email,
                    'name' => $send->subscriber?->name,
                    'sent_at' => $send->sent_at?->toIso8601String(),
                    'delivered_at' => $send->delivered_at?->toIso8601String(),
                    'failed_at' => $send->failed_at?->toIso8601String(),
                    'error' => $send->error_message,
                    'bounce' => $send->bounce?->type,
                    'complained' => $send->complained_at !== null,
                    'opens' => $send->opens_count,
                    'clicks' => $send->clicks_count,
                ]),
            'shares' => $canExport ? $shares->shares(ReportShare::MESSAGE, $message) : [],
            'reasons' => Subscriber::unsubscribeReasons(),
            'can' => ['export' => $canExport],
            // Which mail providers carried it: for who manages them, and never in a shared report.
            'providers' => $request->user()->can('settings.manage') ? $this->providersOf($message) : [],
        ]);
    }

    /**
     * How many emails of the message left through each provider of Administration → Mail providers.
     *
     * @return list<array{name: string, sent: int}>
     */
    private function providersOf(Message $message): array
    {
        return MessageSend::query()
            ->where('message_id', $message->id)
            ->whereNotNull('sent_at')
            ->whereNotNull('mail_provider_id')
            ->join('mail_providers', 'mail_providers.id', '=', 'message_sends.mail_provider_id')
            ->selectRaw('mail_providers.name as name, count(*) as sent')
            ->groupBy('mail_providers.id', 'mail_providers.name')
            ->orderByDesc('sent')
            ->get()
            ->map(fn (MessageSend $row): array => ['name' => (string) $row->getAttribute('name'), 'sent' => (int) $row->getAttribute('sent')])
            ->all();
    }

    public function edit(Request $request, Message $message): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $user->can('update', $message)) {
            $this->authorize('view', $message);

            return redirect()->route('messages.show', $message);
        }

        $message->load(['tags:id', 'excludedTags:id']);

        return Inertia::render('messages/edit', $this->formOptions($user) + [
            'message' => [
                'id' => $message->id,
                'campaign_id' => $message->campaign_id,
                'template_id' => $message->template_id,
                'subject' => $message->subject,
                'html_content' => $message->html_content,
                'status' => $message->status->value,
                'automated' => (bool) $message->is_automated,
                'scheduled_at' => $message->scheduled_at?->toIso8601String(),
                'tag_ids' => $message->tags->modelKeys(),
                'excluded_tag_ids' => $message->excludedTags->modelKeys(),
                'segment_id' => $message->segment_id,
                'preheader' => (string) $message->preheader,
                'sender_identity_id' => $message->sender_identity_id,
                'text_content' => (string) $message->text_content,
                'ab_test' => $message->ab_test,
                'blocks' => $message->blocks,
            ],
            'checklist' => MessageChecklist::for($message),
            'can' => [
                'update' => true,
                'delete' => $user->can('delete', $message),
                'send' => $user->can('send', $message),
            ],
        ]);
    }

    public function update(Request $request, Message $message): RedirectResponse
    {
        $this->authorize('update', $message);

        $data = $this->validated($request);

        DB::transaction(function () use ($message, $data, $request): void {
            $wasDraft = $message->status === MessageStatus::Draft;

            $message->update($data['attributes']);
            $message->tags()->sync($data['tag_ids']);
            $message->excludedTags()->sync($data['excluded_tag_ids']);
            $message->recordDraftVersion($request->user(), leavingDraft: $wasDraft);
        });

        return back()->with('success', __('Message saved.'));
    }

    public function destroy(Message $message): RedirectResponse
    {
        $this->authorize('delete', $message);

        $message->delete();

        return redirect()->route('messages.index')->with('success', __('Message deleted.'));
    }

    /**
     * The email as a recipient would see it. Served sandboxed: whatever the HTML contains, it cannot
     * run scripts or act as the signed-in user.
     */
    public function preview(Request $request, Message $message, MessageRenderer $renderer): HttpResponse
    {
        $this->authorize('view', $message);

        $user = $request->user();

        return response($renderer->sample($message, $user->name, $user->email)->html)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src *")
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * The plain-text part as it would be written from the content being edited, for who wants to start
     * from it rather than from an empty box.
     */
    public function plainText(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('messages.update') || $request->user()->can('messages.create'), 403);

        $data = $request->validate([
            'template_id' => ['nullable', 'uuid', 'exists:templates,id'],
            'html_content' => ['required', 'string'],
        ]);

        $template = isset($data['template_id']) ? Template::query()->find($data['template_id']) : null;

        return response()->json(['text' => PlainText::fromHtml(NewsletterHtml::mergeIntoTemplate($template?->html_content, $data['html_content']))]);
    }

    /**
     * Blocks that are being edited, drawn inside the chosen template: what the editor shows next to
     * them. Sandboxed like every other preview.
     */
    public function blocksPreview(Request $request): HttpResponse|JsonResponse
    {
        abort_unless($request->user()->can('messages.update') || $request->user()->can('messages.create'), 403);

        $data = $request->validate([
            'template_id' => ['nullable', 'uuid', 'exists:templates,id'],
            'blocks' => ['required', 'array'],
            'body' => ['sometimes', 'boolean'],
        ]);

        // Blocks take the colours and fonts of the template they are drawn in.
        $template = isset($data['template_id']) ? Template::query()->find($data['template_id']) : null;
        $body = EmailBlocks::render(EmailBlocks::normalise($data['blocks']), EmailTheme::forTemplate($template));

        // Only the body, as HTML to keep editing as text or to write the plain-text version from.
        if ($data['body'] ?? false) {
            return response()->json(['html' => $body]);
        }

        $user = $request->user();

        return response(NewsletterHtml::fillPlaceholders(
            NewsletterHtml::withBadge(NewsletterHtml::absolutizeImageSources(NewsletterHtml::mergeIntoTemplate($template?->html_content, $body))),
            $user->name,
            $user->email,
            '#',
        ))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src *")
            ->header('X-Robots-Tag', 'noindex');
    }

    public function send(Message $message, MessageDispatchService $dispatcher): RedirectResponse
    {
        $this->authorize('send', $message);

        if ($message->status !== MessageStatus::Ready) {
            return back()->with('error', __('Set the message to "Ready" before sending it.'));
        }

        $problem = collect(MessageChecklist::for($message))->firstWhere('level', 'problem');

        if ($problem !== null && $problem['key'] !== 'audience') {
            return back()->with('error', $problem['title']);
        }

        $queued = $dispatcher->dispatch($message);

        if ($queued === 0) {
            return back()->with('warning', __('No confirmed subscribers match this message audience.'));
        }

        Audit::action('messages.sent-now', $message, ['recipients' => $queued]);

        return redirect()->route('messages.index')->with('success', __('Message ":subject" is being sent to :count recipients.', ['subject' => $message->subject, 'count' => $queued]));
    }

    public function test(Request $request, Message $message, MessageRenderer $renderer, MailProviders $providers): RedirectResponse
    {
        $this->authorize('send', $message);

        $data = $request->validate(['test_email' => ['required', 'email', 'max:255']]);

        $email = $renderer->sample($message->loadMissing('senderIdentity'), 'NAME', 'EMAIL');

        $mailer = $providers->newsletterMailer();
        if ($mailer !== MailProviders::MAILER && MailProviders::environmentMailer() === null) {
            return back()->withErrors(['test_email' => __('Test email failed. Check the sender, provider settings and available credits.')]);
        }

        try {
            $sent = Mail::mailer($mailer)->to($data['test_email'])->send(new NewsletterMail(
                '[TEST] '.$email->subject,
                $email->html,
                route('unsubscribe.test'),
                $email->text,
                $email->fromName,
                $email->fromEmail,
                $email->replyTo,
            ));
        } catch (Throwable $exception) {
            report($exception);
            $sent = null;
        }

        if ($sent === null) {
            return back()->withErrors(['test_email' => __('Test email failed. Check the sender, provider settings and available credits.')]);
        }

        Audit::action('messages.test-sent', $message, ['to' => $data['test_email']]);

        return back()->with('success', __('Email sent to :email', ['email' => $data['test_email']]));
    }

    /**
     * Stops a message that is going out: what has not left yet waits until it is resumed.
     */
    public function pause(Message $message): RedirectResponse
    {
        $this->authorize('control', $message);

        $paused = Message::query()->whereKey($message->id)->where('status', MessageStatus::Sending)
            ->update(['status' => MessageStatus::Paused, 'paused_at' => now()]);

        if ($paused === 0) {
            return back()->with('error', __('Only a message that is being sent can be paused.'));
        }

        Audit::action('messages.paused', $message, ['pending' => $this->pendingSends($message)->count()]);

        return back()->with('success', __('Sending paused. Emails already handed to the mail server are on their way.'));
    }

    public function resume(Message $message, MessageCompletionService $completion): RedirectResponse
    {
        $this->authorize('control', $message);

        $resumed = Message::query()->whereKey($message->id)->where('status', MessageStatus::Paused)
            ->update(['status' => MessageStatus::Sending, 'paused_at' => null]);

        if ($resumed === 0) {
            return back()->with('error', __('This message is not paused.'));
        }

        $pending = $this->pendingSends($message)->pluck('id');
        $pending->each(fn (string $id) => SendNewsletterEmail::dispatch($id));

        Audit::action('messages.resumed', $message, ['pending' => $pending->count()]);
        $completion->completeIfFinished($message->refresh());

        return back()->with('success', __('Sending resumed: :count emails to go.', ['count' => $pending->count()]));
    }

    /**
     * Stops a message for good: who has not received it yet never will. What was sent stays sent, and
     * the report covers those people.
     */
    public function cancel(Message $message, MessageCompletionService $completion): RedirectResponse
    {
        $this->authorize('control', $message);

        if (! in_array($message->status, [MessageStatus::Sending, MessageStatus::Paused], true)) {
            return back()->with('error', __('Only a message that is being sent can be stopped.'));
        }

        // An A/B test that is still open ends here, with whoever is ahead.
        if ($message->isTestingVariants()) {
            $leader = collect(app(AbTest::class)->standings($message))->firstWhere('leading', true)['key'] ?? 'A';
            $message->forceFill(['ab_test' => ['winner' => $leader, 'decided_at' => now()->toIso8601String(), 'decided_by' => 'stopped'] + $message->ab_test])->save();
        }

        // Paused first, so that no worker picks up a send between the count and the delete.
        $message->forceFill(['status' => MessageStatus::Paused, 'paused_at' => $message->paused_at ?? now()])->save();

        $dropped = $this->pendingSends($message)->delete();
        $sent = $message->sends()->whereNotNull('sent_at')->count();

        // Nobody received it: the attempts that failed go too, and the message starts over clean.
        if ($sent === 0) {
            $message->sends()->delete();
        }

        $message->forceFill(['cancelled_at' => now(), 'paused_at' => null, 'status' => $sent > 0 ? MessageStatus::Sending : MessageStatus::Draft])->save();

        if ($sent > 0) {
            $completion->completeIfFinished($message);
        }

        Audit::action('messages.cancelled', $message, ['sent' => $sent, 'not_sent' => $dropped]);

        return back()->with('success', $sent > 0
            ? __('Sending stopped: :sent received the message, :dropped will not.', ['sent' => $sent, 'dropped' => $dropped])
            : __('Sending stopped before anyone received the message: it is a draft again.'));
    }

    /**
     * Closes an A/B test by hand: the chosen subject goes to everybody who has not received the
     * message yet.
     */
    public function pickWinner(Request $request, Message $message, AbTest $tests): RedirectResponse
    {
        $this->authorize('control', $message);

        $data = $request->validate(['variant' => ['required', Rule::in(AbTest::KEYS)]]);

        if (! $message->isTestingVariants() || ! in_array($data['variant'], ['A', ...array_column($message->ab_test['variants'], 'key')], true)) {
            return back()->with('error', __('This message has no A/B test waiting for a winner.'));
        }

        $queued = $tests->decide($message, $data['variant'], 'person');

        Audit::action('messages.ab-test-decided', $message, ['winner' => $data['variant'], 'by' => 'person', 'queued' => $queued]);

        return back()->with('success', __('Subject :variant is going to the other :count recipients.', ['variant' => $data['variant'], 'count' => $queued]));
    }

    /**
     * @return HasMany<MessageSend, Message>
     */
    private function pendingSends(Message $message): HasMany
    {
        return $message->sends()->whereNull('sent_at')->whereNull('failed_at');
    }

    public function duplicate(Message $message): RedirectResponse
    {
        $this->authorize('view', $message);
        $this->authorize('create', Message::class);

        $copy = DB::transaction(function () use ($message): Message {
            $copy = $message->replicate(['scheduled_at', 'sent_at']);
            $copy->status = MessageStatus::Draft;
            $copy->subject = $message->subject.' ('.__('Copy').')';
            $copy->save();

            $message->loadMissing(['tags', 'excludedTags']);
            $copy->tags()->attach($message->tags->modelKeys());
            $copy->excludedTags()->attach($message->excludedTags->modelKeys());
            $copy->recordDraftVersion(request()->user());

            return $copy;
        });

        return redirect()->route('messages.edit', $copy)->with('success', __('New draft created successfully'));
    }

    /**
     * How many confirmed subscribers a tag selection reaches.
     */
    public function audience(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('messages.send'), 403);

        $data = $request->validate([
            'tag_ids' => ['array'], 'tag_ids.*' => ['uuid'],
            'excluded_tag_ids' => ['array'], 'excluded_tag_ids.*' => ['uuid'],
            'segment_id' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'count' => Message::audienceQuery($data['tag_ids'] ?? [], $data['excluded_tag_ids'] ?? [], Segment::query()->find($data['segment_id'] ?? null))->count(),
        ]);
    }

    public function uploadImage(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('messages.create') || $request->user()->can('templates.manage'), 403);

        $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120']]);

        $path = $request->file('image')->store('newsletter-images', 'public');

        return response()->json(['url' => Storage::disk('public')->url($path)]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(Message $message, User $user): array
    {
        $message->loadMissing(['campaign:id,name', 'tags:id,name', 'excludedTags:id,name']);

        return [
            'id' => $message->id,
            'subject' => $message->subject,
            'campaign' => $message->campaign === null ? null : ['id' => $message->campaign->id, 'name' => $message->campaign->name],
            'status' => $message->status->value,
            'automated' => (bool) $message->is_automated,
            'audience' => $message->tags->pluck('name')->all(),
            'excluded' => $message->excludedTags->pluck('name')->all(),
            'emails_sent' => (int) ($message->emails_sent_count ?? 0),
            'opens' => (int) ($message->opens_sum ?? 0),
            'scheduled_at' => $message->scheduled_at?->toIso8601String(),
            'sent_at' => $message->sent_at?->toIso8601String(),
            'paused_at' => $message->paused_at?->toIso8601String(),
            'cancelled_at' => $message->cancelled_at?->toIso8601String(),
            'estimated' => $message->getEstimatedSendTime(),
            'can' => [
                'view' => $user->can('view', $message),
                'update' => $user->can('update', $message),
                'delete' => $user->can('delete', $message),
                'send' => $user->can('send', $message),
                'control' => $user->can('control', $message),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(User $user): array
    {
        return [
            'campaigns' => Campaign::query()->orderBy('name')->get(['id', 'name']),
            'templates' => Template::query()->orderBy('name')->get(['id', 'name']),
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name', 'is_testing']),
            'segments' => Segment::query()->orderBy('name')->get(['id', 'name']),
            'senders' => SenderIdentity::query()->verified()->orderBy('name')->get(['id', 'name', 'email']),
            'defaultSender' => trim(config('mail.from.name').' <'.config('mail.from.address').'>'),
            'canSchedule' => $user->can('messages.send'),
            'savedBlocks' => SavedBlock::query()->orderBy('name')->get(['id', 'name', 'block']),
        ];
    }

    /**
     * @return array{attributes: array<string, mixed>, tag_ids: list<string>, excluded_tag_ids: list<string>}
     */
    private function validated(Request $request): array
    {
        $canSchedule = $request->user()->can('messages.send');

        $data = $request->validate([
            'campaign_id' => ['required', 'uuid', 'exists:campaigns,id'],
            'template_id' => ['required', 'uuid', 'exists:templates,id'],
            'subject' => ['required', 'string', 'max:255'],
            'html_content' => ['required_without:blocks', 'nullable', 'string'],
            'blocks' => ['nullable', 'array'],
            'status' => ['nullable', Rule::in([MessageStatus::Draft->value, MessageStatus::Ready->value])],
            'scheduled_at' => ['nullable', 'date'],
            'tag_ids' => ['array'],
            'tag_ids.*' => ['uuid', 'exists:tags,id'],
            'excluded_tag_ids' => ['array'],
            'excluded_tag_ids.*' => ['uuid', 'exists:tags,id'],
            'segment_id' => ['nullable', 'integer', 'exists:segments,id'],
            'preheader' => ['nullable', 'string', 'max:255'],
            'sender_identity_id' => ['nullable', 'integer', Rule::exists('sender_identities', 'id')->whereNotNull('verified_at')],
            'text_content' => ['nullable', 'string', 'max:200000'],
        ]);

        $included = array_values($data['tag_ids'] ?? []);
        $excluded = array_values($data['excluded_tag_ids'] ?? []);

        if (Message::tagsOverlap($included, $excluded)) {
            throw ValidationException::withMessages(['tag_ids' => __('A tag cannot be both included and excluded.')]);
        }

        $tags = Tag::query()->whereIn('id', $included)->get();
        if ($tags->contains(fn (Tag $tag): bool => $tag->is_testing) && $tags->contains(fn (Tag $tag): bool => ! $tag->is_testing)) {
            throw ValidationException::withMessages(['tag_ids' => __('You cannot mix testing tags with normal tags on the same message.')]);
        }

        // Written in blocks: the HTML that is stored and sent is drawn from them, here, not by the browser.
        $blocks = isset($data['blocks']) ? EmailBlocks::normalise($data['blocks']) : null;

        $scheduledAt = $canSchedule && ! empty($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'])->utc() : null;
        if ($scheduledAt !== null && $scheduledAt->isPast()) {
            throw ValidationException::withMessages(['scheduled_at' => __('Choose a time in the future.')]);
        }

        return [
            'attributes' => [
                'campaign_id' => $data['campaign_id'],
                'template_id' => $data['template_id'],
                'subject' => $data['subject'],
                'html_content' => $blocks === null ? $data['html_content'] : EmailBlocks::render($blocks, EmailTheme::forTemplate(Template::query()->find($data['template_id']))),
                'blocks' => $blocks,
                'segment_id' => $data['segment_id'] ?? null,
                'preheader' => filled($data['preheader'] ?? null) ? trim($data['preheader']) : null,
                'sender_identity_id' => $data['sender_identity_id'] ?? null,
                'text_content' => filled($data['text_content'] ?? null) ? $data['text_content'] : null,
                'ab_test' => AbTest::normalise($request->input('ab_test')),
                // 2.x: without the right to send, a message stays a draft with no schedule.
                'status' => $canSchedule ? ($data['status'] ?? MessageStatus::Draft->value) : MessageStatus::Draft->value,
                'scheduled_at' => $scheduledAt,
            ],
            'tag_ids' => $included,
            'excluded_tag_ids' => $excluded,
        ];
    }
}
