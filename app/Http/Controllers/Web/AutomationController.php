<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Tag;
use App\Models\WebhookDelivery;
use App\Services\AutomationRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Campaigns → Automations: sequences people go through on their own (a welcome series, a follow-up).
 */
class AutomationController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('automations.view'), 403);

        $people = AutomationRun::query()
            ->selectRaw('automation_id, status, count(*) as people')
            ->groupBy('automation_id', 'status')
            ->get()
            ->groupBy('automation_id');

        return Inertia::render('automations/index', [
            'automations' => Automation::query()->with('triggerTag:id,name')->orderBy('name')->get()->map(fn (Automation $automation): array => [
                'id' => $automation->id,
                'name' => $automation->name,
                'status' => $automation->status,
                'trigger' => $automation->trigger,
                'tag' => $automation->triggerTag?->name,
                'event' => $automation->trigger_event,
                'inactive_days' => $automation->trigger_inactive_days,
                'steps' => count($automation->steps),
                'emails' => count($automation->messageIds()),
                'inside' => (int) ($people->get($automation->id)?->firstWhere('status', AutomationRun::RUNNING)?->people ?? 0),
                'finished' => (int) ($people->get($automation->id)?->firstWhere('status', AutomationRun::DONE)?->people ?? 0),
                'updated_at' => $automation->updated_at?->toIso8601String(),
            ]),
            'can' => $this->abilities($request),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->can('automations.manage'), 403);

        return Inertia::render('automations/edit', $this->options($request) + [
            'automation' => ['id' => null, 'name' => '', 'status' => Automation::DRAFT, 'trigger' => 'subscribed', 'trigger_tag_id' => null, 'trigger_event' => null, 'trigger_inactive_days' => null, 'trigger_inactive_emails' => null, 'webhook_email_path' => null, 'steps' => [], 'activated_at' => null],
            'statistics' => null,
            'connections' => null,
            'deliveries' => [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('automations.manage'), 403);

        $automation = Automation::query()->create($this->validated($request) + ['status' => Automation::DRAFT, 'created_by' => $request->user()->id]);
        self::markMessages();

        return redirect()->route('automations.edit', $automation)->with('success', __('Automation created. Nobody enters it until you switch it on.'));
    }

    public function edit(Request $request, Automation $automation): Response
    {
        abort_unless($request->user()->can('automations.view'), 403);

        return Inertia::render('automations/edit', $this->options($request) + [
            'automation' => [
                'id' => $automation->id,
                'name' => $automation->name,
                'status' => $automation->status,
                'trigger' => $automation->trigger,
                'trigger_tag_id' => $automation->trigger_tag_id,
                'trigger_event' => $automation->trigger_event,
                'trigger_inactive_days' => $automation->trigger_inactive_days,
                'trigger_inactive_emails' => $automation->trigger_inactive_emails,
                'webhook_email_path' => $automation->webhook_email_path,
                'steps' => $automation->steps,
                'activated_at' => $automation->activated_at?->toIso8601String(),
            ],
            'statistics' => $this->statistics($automation),
            // The incoming address and the signing secret are secrets: only for who can change the automation.
            'connections' => $request->user()->can('automations.manage') ? ['webhook_url' => $automation->webhookUrl(), 'signing_secret' => $automation->signing_secret] : null,
            'deliveries' => $automation->deliveries()->with('subscriber:id,email')->latest('id')->limit(10)->get()->map(fn (WebhookDelivery $delivery): array => [
                'id' => $delivery->id,
                'step' => $delivery->step + 1,
                'url' => $delivery->url,
                'status' => $delivery->status,
                'response_code' => $delivery->response_code,
                'error' => $delivery->error,
                'attempts' => $delivery->attempts,
                'email' => $request->user()->can('subscribers.view') ? $delivery->subscriber?->email : null,
                'at' => $delivery->updated_at?->toIso8601String(),
            ]),
        ]);
    }

    public function update(Request $request, Automation $automation): RedirectResponse
    {
        abort_unless($request->user()->can('automations.manage'), 403);

        if ($automation->status === Automation::ACTIVE) {
            return back()->with('error', __('Pause the automation before changing it: people are going through it.'));
        }

        $automation->update($this->validated($request, $automation));
        self::markMessages();

        return back()->with('success', __('Automation saved.'));
    }

    public function destroy(Request $request, Automation $automation): RedirectResponse
    {
        abort_unless($request->user()->can('automations.manage'), 403);

        if ($automation->status === Automation::ACTIVE) {
            return back()->with('error', __('Pause the automation before deleting it.'));
        }

        $automation->delete();
        self::markMessages();

        return redirect()->route('automations.index')->with('success', __('Automation deleted. The emails already sent stay in the reports of their messages.'));
    }

    /**
     * Switches the automation on: from this moment whoever confirms, or receives the tag, enters it.
     * One for inactive people lets in also who is inactive already.
     */
    public function activate(Request $request, Automation $automation): RedirectResponse
    {
        abort_unless($request->user()->can('automations.activate'), 403);

        if (($problem = $automation->problemBeforeActivation()) !== null) {
            return back()->with('error', $problem);
        }

        $automation->update(['status' => Automation::ACTIVE, 'activated_at' => now()]);

        return back()->with('success', $automation->trigger === 'inactive'
            ? __('The automation is on. People who stopped opening enter it, a few hundred a minute.')
            : __('The automation is on. People who arrive from now on enter it.'));
    }

    /**
     * Stops everything where it is: nobody enters, nobody moves on, nothing is sent.
     */
    public function pause(Request $request, Automation $automation): RedirectResponse
    {
        abort_unless($request->user()->can('automations.activate'), 403);

        $automation->update(['status' => Automation::PAUSED]);

        return back()->with('success', __('The automation is paused. People inside stay where they are until you switch it on again.'));
    }

    /**
     * A new incoming address, or a new signing secret: the one in use stops working at once. Allowed
     * while the automation is on — it is what one does when a secret has leaked.
     */
    public function rotate(Request $request, Automation $automation): RedirectResponse
    {
        abort_unless($request->user()->can('automations.manage'), 403);

        $data = $request->validate(['secret' => ['required', Rule::in(['webhook_token', 'signing_secret'])]]);

        $automation->rotate($data['secret']);
        Audit::action('automations.secret-rotated', $automation, ['secret' => $data['secret']]);

        return back()->with('success', $data['secret'] === 'webhook_token'
            ? __('New address made. The old one no longer works: give the new one to whoever calls it.')
            : __('New signing secret made. The old one no longer works: give the new one to whoever checks the signature.'));
    }

    public static function markMessages(): void
    {
        Automation::markMessages();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Automation $automation = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('automations', 'name')->ignore($automation?->id)],
            'trigger' => ['required', Rule::in(Automation::TRIGGERS)],
            'trigger_tag_id' => ['nullable', 'required_if:trigger,tag_added', 'uuid', Rule::exists('tags', 'id')],
            'trigger_event' => ['nullable', 'required_if:trigger,event', 'string', 'max:60'],
            'trigger_inactive_days' => ['nullable', 'required_if:trigger,inactive', 'integer'],
            'trigger_inactive_emails' => ['nullable', 'integer'],
            'webhook_email_path' => ['nullable', 'string', 'max:120'],
            'steps' => ['required', 'array'],
        ]);

        return ['name' => $data['name'], 'steps' => AutomationRunner::normalise($data['steps'], $data['trigger'])] + AutomationRunner::normaliseTrigger($data);
    }

    /**
     * @return array<string, mixed>
     */
    private function options(Request $request): array
    {
        return [
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name']),
            'eventsUrl' => url('/api/v1/events'),
            'messages' => Message::query()
                ->where('status', MessageStatus::Draft)
                ->with('campaign:id,name')
                ->orderBy('subject')
                ->get(['id', 'subject', 'campaign_id'])
                ->map(fn (Message $message): array => ['id' => $message->id, 'subject' => $message->subject, 'campaign' => $message->campaign?->name]),
            'can' => $this->abilities($request),
        ];
    }

    /**
     * @return array{manage: bool, activate: bool}
     */
    private function abilities(Request $request): array
    {
        return ['manage' => $request->user()->can('automations.manage'), 'activate' => $request->user()->can('automations.activate')];
    }

    /**
     * Where people are, and what each email did.
     *
     * @return array{entered: int, inside: int, finished: int, left: int, waiting: array<int, int>, emails: array<string, array{sent: int, opened: int, clicked: int}>, webhooks: array<int, array<string, int>>}
     */
    private function statistics(Automation $automation): array
    {
        $runs = AutomationRun::query()->where('automation_id', $automation->id);
        $emails = [];

        foreach ($automation->messageIds() as $messageId) {
            $sends = MessageSend::query()->where('message_id', $messageId)->whereNotNull('sent_at');
            $emails[$messageId] = [
                'sent' => (clone $sends)->count(),
                'opened' => (clone $sends)->where('opens_count', '>', 0)->count(),
                'clicked' => (clone $sends)->where('clicks_count', '>', 0)->count(),
            ];
        }

        return [
            'entered' => (clone $runs)->count(),
            'inside' => (clone $runs)->where('status', AutomationRun::RUNNING)->count(),
            'finished' => (clone $runs)->where('status', AutomationRun::DONE)->count(),
            'left' => (clone $runs)->where('status', AutomationRun::EXITED)->count(),
            // A run waiting at step N has done the wait at N - 1: the count belongs to that wait.
            'waiting' => (clone $runs)->where('status', AutomationRun::RUNNING)->selectRaw('step, count(*) as people')->groupBy('step')->pluck('people', 'step')->map(fn ($people): int => (int) $people)->all(),
            'emails' => $emails,
            // Calls of each "call a webhook" step, by the position of the step.
            'webhooks' => $automation->deliveries()->selectRaw('step, status, count(*) as calls')->groupBy('step', 'status')->get()
                ->groupBy('step')
                ->map(fn ($rows): array => $rows->mapWithKeys(fn ($row): array => [$row->status => (int) $row->calls])->all())
                ->all(),
        ];
    }
}
