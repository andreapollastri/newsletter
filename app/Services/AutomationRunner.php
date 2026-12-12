<?php

namespace App\Services;

use App\Enums\SubscriberStatus;
use App\Jobs\CallWebhook;
use App\Jobs\SendNewsletterEmail;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Message;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use App\Models\Tag;
use App\Models\WebhookDelivery;
use App\Support\Tracking;
use App\Support\WebhookTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Lets people into the active automations and moves each of them through the steps.
 *
 * People are found by looking, not by listening: whoever confirmed, received the tag, or had the
 * event recorded, after the automation was switched on and is not in it yet. So it makes no
 * difference how they got there — the public form, an import, the API, a webhook. Emails are ordinary
 * sends of an ordinary message: tracking, unsubscribing, rate limits and reports apply as to any
 * other. Calls to other systems are queued jobs (CallWebhook), each with its line in the log.
 *
 * A "wait for an open or a click" step waits until the person opens (or clicks in) an earlier email
 * of the sequence, for a while at most; what follows depends on whether they did. People who have
 * stopped opening can be let in too ("inactive"), and taken off the list by a step.
 */
class AutomationRunner
{
    public const int BATCH = 500;

    public const int MAX_STEPS = 30;

    /** How often the list is looked through for people who stopped opening, once nobody is left to let in. */
    public const int INACTIVE_SCAN_MINUTES = 15;

    /**
     * Steps as the builder sends them, checked and put in the shape that is stored. For people who
     * stopped opening, giving or taking a tag is enough on its own: it marks them for later.
     *
     * @return list<array<string, mixed>>
     */
    public static function normalise(mixed $steps, ?string $trigger = null): array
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
                'wait_for' => [
                    'type' => 'wait_for',
                    'event' => ($step['event'] ?? 'open') === 'click' ? 'click' : 'open',
                    'message_id' => is_string($step['message_id'] ?? null) && $step['message_id'] !== '' ? $step['message_id'] : null,
                    'amount' => ($amount = (int) ($step['amount'] ?? 0)) >= 1 && $amount <= 365 ? $amount : $fail(__('A wait lasts between 1 and 365 hours or days.')),
                    'unit' => ($step['unit'] ?? 'days') === 'hours' ? 'hours' : 'days',
                    'then' => ($step['then'] ?? 'continue') === 'stop' ? 'stop' : 'continue',
                    'otherwise' => ($step['otherwise'] ?? 'continue') === 'stop' ? 'stop' : 'continue',
                ],
                'unsubscribe' => ['type' => 'unsubscribe'],
                default => $fail(__('A step is not valid.')),
            };
        }, array_values($steps));

        if (array_intersect(['send', 'webhook', 'unsubscribe', ...($trigger === 'inactive' ? ['tag'] : [])], array_column($clean, 'type')) === []) {
            $fail(__('An automation that sends no email and calls no webhook does nothing: add one.'));
        }

        if (in_array(end($clean)['type'], ['wait', 'wait_for'], true)) {
            $fail(__('The last step cannot be a wait: nothing comes after it.'));
        }

        // A wait for an open or a click looks at an email sent before it: the one chosen, or the last one.
        $sentSoFar = [];

        foreach ($clean as $index => $step) {
            if ($step['type'] === 'send') {
                $sentSoFar[] = $step['message_id'];
            }

            if ($step['type'] === 'wait_for') {
                $step['message_id'] ??= end($sentSoFar) ?: null;

                if ($step['message_id'] === null || ! in_array($step['message_id'], $sentSoFar, true)) {
                    $fail(__('A wait for an open or a click looks at an email sent by an earlier step: put one before it.'));
                }

                $clean[$index] = $step;
            }
        }

        // Once somebody is off the list nothing can be sent to them, and there is nothing to wait for.
        $off = array_search('unsubscribe', array_column($clean, 'type'), true);

        if ($off !== false && array_intersect(['send', 'wait', 'wait_for'], array_column(array_slice($clean, $off + 1), 'type')) !== []) {
            $fail(__('After taking somebody off the list only tags and webhooks can follow.'));
        }

        if (count($sent = array_column(array_filter($clean, fn (array $step): bool => $step['type'] === 'send'), 'message_id')) !== count(array_unique($sent))) {
            $fail(__('The same message cannot be sent twice to the same person.'));
        }

        return $clean;
    }

    /**
     * What starts the automation, checked and in the shape that is stored. `$data` holds `trigger`
     * and what goes with it: `trigger_tag_id` for a tag, `trigger_event` (and optionally
     * `webhook_email_path`) for an event, `trigger_inactive_days` (and optionally
     * `trigger_inactive_emails`) for people who stopped opening.
     *
     * @param  array<string, mixed>  $data
     * @return array{trigger: string, trigger_tag_id: ?string, trigger_event: ?string, webhook_email_path: ?string, trigger_inactive_days: ?int, trigger_inactive_emails: ?int}
     */
    public static function normaliseTrigger(array $data): array
    {
        $trigger = $data['trigger'];
        $days = $trigger === 'inactive' ? (int) ($data['trigger_inactive_days'] ?? 0) : null;
        $emails = $trigger === 'inactive' ? (int) ($data['trigger_inactive_emails'] ?? 3) : null;

        if ($trigger === 'inactive' && ($days < 7 || $days > 730)) {
            throw ValidationException::withMessages(['trigger_inactive_days' => __('Count between 7 and 730 days without opens or clicks.')]);
        }

        if ($trigger === 'inactive' && ($emails < 1 || $emails > 100)) {
            throw ValidationException::withMessages(['trigger_inactive_emails' => __('Between 1 and 100 emails received in that time.')]);
        }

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
            'trigger_inactive_days' => $days,
            'trigger_inactive_emails' => $emails,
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
            $this->wakeWhoEngaged($automation);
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

        if ($automation->trigger === 'inactive' && (Cache::has($this->inactiveScanKey($automation)) || ! $this->inactivityCanBeTold($automation))) {
            return 0;
        }

        $events = SubscriberEvent::query()->where('name', $automation->trigger_event)->where('created_at', '>=', $since);

        $entrants = Subscriber::query()
            ->where('status', SubscriberStatus::Confirmed)
            ->whereNotIn('id', AutomationRun::query()->where('automation_id', $automation->id)->select('subscriber_id'))
            ->where(fn (Builder $query) => match ($automation->trigger) {
                'tag_added' => $query->whereHas('tags', fn (Builder $tag) => $tag->where('tags.id', $automation->trigger_tag_id)->where('subscriber_tag.created_at', '>=', $since)),
                'event' => $query->whereIn('id', (clone $events)->select('subscriber_id')),
                'inactive' => $this->inactive($query, (int) $automation->trigger_inactive_days, (int) ($automation->trigger_inactive_emails ?: 1)),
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

        // Nobody becomes inactive from one minute to the next: once everybody found is in, the
        // list is looked at again in a quarter of an hour.
        if ($automation->trigger === 'inactive' && $entrants->count() < self::BATCH) {
            Cache::put($this->inactiveScanKey($automation), true, now()->addMinutes(self::INACTIVE_SCAN_MINUTES));
        }

        return $entrants->count();
    }

    /**
     * Whether "no open and no click" means something right now. It does not while opens and clicks
     * are not recorded, nor when not one was recorded in the whole period — tracking was off, or
     * broken: everybody would look inactive, and an automation could take the whole list off.
     */
    private function inactivityCanBeTold(Automation $automation): bool
    {
        if (Tracking::mode() === 'off') {
            return false;
        }

        $since = now()->subDays((int) $automation->trigger_inactive_days);

        return MessageOpen::query()->where('opened_at', '>=', $since)->exists()
            || MessageClick::query()->where('clicked_at', '>=', $since)->exists();
    }

    private function inactiveScanKey(Automation $automation): string
    {
        return "automation:{$automation->id}:inactive-scan:".($automation->activated_at?->getTimestamp() ?? 0);
    }

    /**
     * People who stopped opening: on the list for at least `$days` days, sent at least `$emails`
     * emails in that time, and not one open or click in it. Unlike the other starts, this one also
     * lets in who was already inactive when the automation was switched on. People who asked not to
     * be tracked are left out: nothing could ever tell they read.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    private function inactive(Builder $query, int $days, int $emails): Builder
    {
        $since = now()->subDays($days);

        $engaged = fn (string $table, string $column) => fn (QueryBuilder $engagement) => $engagement->selectRaw('1')
            ->from($table)
            ->join('message_sends', 'message_sends.id', '=', "{$table}.message_send_id")
            ->whereColumn('message_sends.subscriber_id', 'subscribers.id')
            ->where("{$table}.{$column}", '>=', $since);

        return $query
            ->where('do_not_track', false)
            ->whereRaw('coalesce(confirmed_at, created_at) <= ?', [$since])
            ->whereRaw('(select count(*) from message_sends where message_sends.subscriber_id = subscribers.id and message_sends.sent_at >= ?) >= ?', [$since, $emails])
            ->whereNotExists($engaged('message_opens', 'opened_at'))
            ->whereNotExists($engaged('message_clicks', 'clicked_at'));
    }

    /**
     * People waiting at a "wait for an open or a click" step who have done it: they move on at
     * the next pass instead of at the end of the wait.
     */
    private function wakeWhoEngaged(Automation $automation): void
    {
        foreach ($automation->steps ?? [] as $index => $step) {
            if ($step['type'] !== 'wait_for') {
                continue;
            }

            AutomationRun::query()
                ->where('automation_id', $automation->id)
                ->where('status', AutomationRun::RUNNING)
                ->where('step', $index + 1)
                ->whereNotNull('wait_until')
                ->where('next_run_at', '>', now())
                ->whereExists(fn (QueryBuilder $send) => $send->selectRaw('1')
                    ->from('message_sends')
                    ->whereColumn('message_sends.subscriber_id', 'automation_runs.subscriber_id')
                    ->where('message_sends.message_id', $step['message_id'])
                    ->where(fn (QueryBuilder $done) => $step['event'] === 'click'
                        ? $done->where('message_sends.clicks_count', '>', 0)
                        : $done->where('message_sends.opens_count', '>', 0)->orWhere('message_sends.clicks_count', '>', 0)))
                ->update(['next_run_at' => now()]);
        }
    }

    /**
     * Whether the person did what a "wait for" step waits for. A click counts as an open: nobody
     * clicks in an email they did not open, whatever the pixel says.
     *
     * @param  array<string, mixed>  $step
     */
    private function engaged(Subscriber $subscriber, array $step): bool
    {
        return MessageSend::query()
            ->where('message_id', $step['message_id'])
            ->where('subscriber_id', $subscriber->id)
            ->where(fn (Builder $done) => $step['event'] === 'click'
                ? $done->where('clicks_count', '>', 0)
                : $done->where('opens_count', '>', 0)->orWhere('clicks_count', '>', 0))
            ->exists();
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

        // Back at a "wait for an open or a click": it happened, or the time is over, or neither yet.
        if ($run->wait_until !== null) {
            $waiting = $steps[$run->step - 1] ?? null;
            $done = $waiting !== null && $waiting['type'] === 'wait_for' && $this->engaged($subscriber, $waiting);

            if ($waiting !== null && $waiting['type'] === 'wait_for' && ! $done && $run->wait_until->isFuture()) {
                // Written straight to the row: the run in hand still carries the time it was taken at.
                AutomationRun::query()->whereKey($run->id)->update(['next_run_at' => $run->wait_until]);

                return;
            }

            $run->update(['wait_until' => null]);

            if ($waiting !== null && $waiting['type'] === 'wait_for' && ($done ? $waiting['then'] : $waiting['otherwise']) === 'stop') {
                $run->update(['status' => AutomationRun::DONE, 'next_run_at' => null]);

                return;
            }
        }

        for ($index = $run->step; $index < count($steps); $index++) {
            $step = $steps[$index];

            if ($step['type'] === 'wait') {
                $run->update(['step' => $index + 1, 'next_run_at' => $step['unit'] === 'hours' ? now()->addHours($step['amount']) : now()->addDays($step['amount'])]);

                return;
            }

            if ($step['type'] === 'wait_for') {
                // Done already — the email was opened before the person got here: no need to wait.
                if ($this->engaged($subscriber, $step)) {
                    if ($step['then'] === 'stop') {
                        $run->update(['step' => $index + 1, 'status' => AutomationRun::DONE, 'next_run_at' => null]);

                        return;
                    }

                    continue;
                }

                $until = $step['unit'] === 'hours' ? now()->addHours($step['amount']) : now()->addDays($step['amount']);
                $run->update(['step' => $index + 1, 'wait_until' => $until, 'next_run_at' => $until]);

                return;
            }

            if ($step['type'] === 'unsubscribe' && $subscriber->status === SubscriberStatus::Confirmed) {
                SubscriberPrivacy::from('automation', fn () => $subscriber->update([
                    'status' => SubscriberStatus::Unsubscribed,
                    'unsubscribed_at' => now(),
                    'unsubscribe_reason' => 'inactive',
                ]));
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
