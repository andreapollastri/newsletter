<?php

namespace App\Services;

use App\Enums\SubscriberStatus;
use App\Jobs\CallWebhook;
use App\Jobs\SendNewsletterEmail;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use App\Models\Tag;
use App\Models\WebhookDelivery;
use App\Support\WebhookTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Lets people into the active automations and moves each of them through the steps.
 *
 * People are found by looking, not by listening: whoever confirmed, received the tag, or had the
 * event recorded, after the automation was switched on and is not in it yet. So it makes no
 * difference how they got there — the public form, an import, the API, a webhook. Emails are ordinary
 * sends of an ordinary message: tracking, unsubscribing, rate limits and reports apply as to any
 * other. Calls to other systems are queued jobs (CallWebhook), each with its line in the log.
 */
class AutomationRunner
{
    public const int BATCH = 500;

    public const int MAX_STEPS = 30;

    /**
     * Steps as the builder sends them, checked and put in the shape that is stored.
     *
     * @return list<array<string, mixed>>
     */
    public static function normalise(mixed $steps): array
    {
        $fail = fn (string $message): never => throw ValidationException::withMessages(['steps' => $message]);

        if (! is_array($steps) || $steps === [] || count($steps) > self::MAX_STEPS) {
            $fail(__('An automation needs between 1 and :count steps.', ['count' => self::MAX_STEPS]));
        }

        $clean = array_map(function (mixed $step) use ($fail): array {
            $step = is_array($step) ? $step : [];

            return match ($step['type'] ?? null) {
                'wait' => [
                    'type' => 'wait',
                    'amount' => ($amount = (int) ($step['amount'] ?? 0)) >= 1 && $amount <= 365 ? $amount : $fail(__('A wait lasts between 1 and 365 hours or days.')),
                    'unit' => ($step['unit'] ?? 'days') === 'hours' ? 'hours' : 'days',
                ],
                'send' => [
                    'type' => 'send',
                    'message_id' => is_string($step['message_id'] ?? null) && Message::query()->whereKey($step['message_id'])->where('status', 'draft')->exists() ? $step['message_id'] : $fail(__('Choose a draft message for every email step.')),
                ],
                'tag' => [
                    'type' => 'tag',
                    'action' => ($step['action'] ?? 'add') === 'remove' ? 'remove' : 'add',
                    'tag_id' => is_string($step['tag_id'] ?? null) && Tag::query()->whereKey($step['tag_id'])->exists() ? $step['tag_id'] : $fail(__('Choose the tag for every tag step.')),
                ],
                'webhook' => [
                    'type' => 'webhook',
                    'url' => ($problem = WebhookTarget::problem($step['url'] ?? null)) === null ? $step['url'] : $fail($problem),
                ],
                default => $fail(__('A step is not valid.')),
            };
        }, array_values($steps));

        if (array_intersect(['send', 'webhook'], array_column($clean, 'type')) === []) {
            $fail(__('An automation that sends no email and calls no webhook does nothing: add one.'));
        }

        if (end($clean)['type'] === 'wait') {
            $fail(__('The last step cannot be a wait: nothing comes after it.'));
        }

        if (count($sent = array_column(array_filter($clean, fn (array $step): bool => $step['type'] === 'send'), 'message_id')) !== count(array_unique($sent))) {
            $fail(__('The same message cannot be sent twice to the same person.'));
        }

        return $clean;
    }

    /**
     * What starts the automation, checked and in the shape that is stored. `$data` holds `trigger`
     * and what goes with it: `trigger_tag_id` for a tag, `trigger_event` (and optionally
     * `webhook_email_path`) for an event.
     *
     * @param  array<string, mixed>  $data
     * @return array{trigger: string, trigger_tag_id: ?string, trigger_event: ?string, webhook_email_path: ?string}
     */
    public static function normaliseTrigger(array $data): array
    {
        $trigger = $data['trigger'];
        $event = $trigger === 'event' ? SubscriberEvents::name($data['trigger_event'] ?? null) : null;
        $path = $trigger === 'event' ? trim((string) ($data['webhook_email_path'] ?? '')) : '';

        if ($trigger === 'event' && $event === null) {
            throw ValidationException::withMessages(['trigger_event' => __('The name of an event starts with a letter or a digit and holds only letters, digits and . _ - : (60 at most).')]);
        }

        if ($path !== '' && preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/', $path) !== 1) {
            throw ValidationException::withMessages(['webhook_email_path' => __('Write where the email is as names joined by dots, such as customer.email.')]);
        }

        return [
            'trigger' => $trigger,
            'trigger_tag_id' => $trigger === 'tag_added' ? $data['trigger_tag_id'] : null,
            'trigger_event' => $event,
            'webhook_email_path' => $path === '' || $path === 'email' ? null : $path,
        ];
    }

    /**
     * One pass: new people in, then everybody whose time has come one stretch further.
     *
     * @return array{entered: int, advanced: int}
     */
    public function tick(): array
    {
        $entered = 0;
        $advanced = 0;

        foreach (Automation::query()->where('status', Automation::ACTIVE)->get() as $automation) {
            $entered += $this->enrol($automation);
        }

        AutomationRun::query()
            ->where('status', AutomationRun::RUNNING)
            ->where('next_run_at', '<=', now())
            ->whereHas('automation', fn (Builder $automation) => $automation->where('status', Automation::ACTIVE))
            ->orderBy('next_run_at')
            ->limit(self::BATCH * 4)
            ->get()
            ->each(function (AutomationRun $run) use (&$advanced): void {
                // Two schedulers at once: only the one that takes the run moves it.
                if (AutomationRun::query()->whereKey($run->id)->where('next_run_at', $run->next_run_at)->update(['next_run_at' => null]) === 1) {
                    $this->advance($run);
                    $advanced++;
                }
            });

        return ['entered' => $entered, 'advanced' => $advanced];
    }

    private function enrol(Automation $automation): int
    {
        $since = $automation->activated_at ?? now();

        $events = SubscriberEvent::query()->where('name', $automation->trigger_event)->where('created_at', '>=', $since);

        $entrants = Subscriber::query()
            ->where('status', SubscriberStatus::Confirmed)
            ->whereNotIn('id', AutomationRun::query()->where('automation_id', $automation->id)->select('subscriber_id'))
            ->where(fn (Builder $query) => match ($automation->trigger) {
                'tag_added' => $query->whereHas('tags', fn (Builder $tag) => $tag->where('tags.id', $automation->trigger_tag_id)->where('subscriber_tag.created_at', '>=', $since)),
                'event' => $query->whereIn('id', (clone $events)->select('subscriber_id')),
                default => $query->where('confirmed_at', '>=', $since),
            })
            ->limit(self::BATCH)
            ->pluck('id');

        // The event that lets each person in — the latest, when there are several — travels with the run.
        $eventOf = $automation->trigger === 'event' && $entrants->isNotEmpty()
            ? (clone $events)->whereIn('subscriber_id', $entrants)->selectRaw('subscriber_id, max(id) as event_id')->groupBy('subscriber_id')->pluck('event_id', 'subscriber_id')
            : collect();

        foreach ($entrants as $subscriberId) {
            AutomationRun::query()->firstOrCreate(
                ['automation_id' => $automation->id, 'subscriber_id' => $subscriberId],
                ['step' => 0, 'next_run_at' => now(), 'subscriber_event_id' => $eventOf->get($subscriberId)],
            );
        }

        return $entrants->count();
    }

    /**
     * Does the steps of a run until a wait or the end. Someone who is no longer a confirmed
     * subscriber leaves the automation; someone taking a break is looked at again tomorrow.
     */
    private function advance(AutomationRun $run): void
    {
        $subscriber = $run->subscriber;
        $steps = $run->automation->steps ?? [];

        if ($subscriber === null || $subscriber->status !== SubscriberStatus::Confirmed) {
            $run->update(['status' => AutomationRun::EXITED, 'next_run_at' => null]);

            return;
        }

        if ($subscriber->isPaused()) {
            $run->update(['next_run_at' => $subscriber->paused_until]);

            return;
        }

        for ($index = $run->step; $index < count($steps); $index++) {
            $step = $steps[$index];

            if ($step['type'] === 'wait') {
                $run->update(['step' => $index + 1, 'next_run_at' => $step['unit'] === 'hours' ? now()->addHours($step['amount']) : now()->addDays($step['amount'])]);

                return;
            }

            if ($step['type'] === 'tag') {
                $step['action'] === 'add' ? $subscriber->tags()->syncWithoutDetaching([$step['tag_id']]) : $subscriber->tags()->detach($step['tag_id']);
            }

            if ($step['type'] === 'webhook') {
                // The call is made by a queued job, with retries: the run does not wait for the other side.
                CallWebhook::dispatch(WebhookDelivery::query()->create([
                    'automation_id' => $run->automation_id,
                    'subscriber_id' => $subscriber->id,
                    'step' => $index,
                    'url' => $step['url'],
                ])->id);
            }

            if ($step['type'] === 'send' && Message::query()->whereKey($step['message_id'])->exists()) {
                $send = MessageSend::query()->firstOrCreate(['message_id' => $step['message_id'], 'subscriber_id' => $subscriber->id]);

                if ($send->wasRecentlyCreated) {
                    SendNewsletterEmail::dispatch($send->id);
                }
            }
        }

        $run->update(['step' => count($steps), 'status' => AutomationRun::DONE, 'next_run_at' => null]);
    }
}
