<?php

namespace App\Services;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\MessageSend;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A/B test of the subject line. A share of the audience is split evenly between the subject of the
 * message (variant A) and up to three others; after a set time the variant with the best open or
 * click rate goes to everybody else — on its own, or when somebody picks it.
 *
 * Opens are inflated by mail privacy proxies, which the tracking already tells apart and leaves
 * out; even so, clicks are the firmer measure when the message has links.
 */
class AbTest
{
    /** Below this many recipients per variant a difference says nothing: the test is skipped. */
    public const int MIN_PER_VARIANT = 10;

    public const array KEYS = ['A', 'B', 'C', 'D'];

    /**
     * What the composer sends, checked and put in the shape that is stored. Null switches the test off.
     *
     * @return array<string, mixed>|null
     */
    public static function normalise(mixed $input): ?array
    {
        if (! is_array($input) || ! ($input['enabled'] ?? false)) {
            return null;
        }

        $subjects = array_values(array_filter(array_map(fn (mixed $variant): string => trim((string) (is_array($variant) ? ($variant['subject'] ?? '') : $variant)), (array) ($input['variants'] ?? []))));
        $sample = (int) ($input['sample_percent'] ?? 20);
        $hours = (int) ($input['hours'] ?? 4);

        $errors = array_filter([
            'ab_test.variants' => $subjects === [] || count($subjects) > 3 ? __('Write one to three other subjects to test.') : (max(array_map(mb_strlen(...), $subjects)) > 255 ? __('A subject can be 255 characters at most.') : null),
            'ab_test.sample_percent' => $sample < 10 || $sample > 50 ? __('The test group can be between 10% and 50% of the audience.') : null,
            'ab_test.hours' => $hours < 1 || $hours > 72 ? __('The test can last between 1 and 72 hours.') : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'enabled' => true,
            'variants' => array_map(fn (string $subject, int $index): array => ['key' => self::KEYS[$index + 1], 'subject' => $subject], $subjects, array_keys($subjects)),
            'sample_percent' => $sample,
            'metric' => ($input['metric'] ?? 'opens') === 'clicks' ? 'clicks' : 'opens',
            'hours' => $hours,
            'automatic' => (bool) ($input['automatic'] ?? true),
            'winner' => null,
            'started_at' => null,
            'decided_at' => null,
        ];
    }

    /**
     * How each variant is doing: sends, people who opened, people who clicked, and the rate the test
     * is judged on.
     *
     * @return list<array{key: string, subject: string, sent: int, opened: int, clicked: int, rate: ?float, winner: bool, leading: bool}>
     */
    public function standings(Message $message): array
    {
        $test = $message->ab_test;

        if (! is_array($test)) {
            return [];
        }

        $rows = [];

        foreach ([['key' => 'A', 'subject' => $message->subject], ...$test['variants']] as $variant) {
            $sends = fn () => MessageSend::query()->where('message_id', $message->id)->where('variant', $variant['key'])->whereNotNull('sent_at')->whereDoesntHave('bounce');
            $sent = $sends()->count();
            $opened = $sends()->where('opens_count', '>', 0)->count();
            $clicked = $sends()->where('clicks_count', '>', 0)->count();

            $rows[] = $variant + ['sent' => $sent, 'opened' => $opened, 'clicked' => $clicked, 'rate' => $sent > 0 ? round(($test['metric'] === 'clicks' ? $clicked : $opened) / $sent * 100, 1) : null, 'winner' => ($test['winner'] ?? null) === $variant['key']];
        }

        // The first of the best: a tie goes to the subject the message already had.
        $best = max(array_map(fn (array $row): float => $row['rate'] ?? -1.0, $rows));
        $leader = collect($rows)->search(fn (array $row): bool => ($row['rate'] ?? -1.0) === $best);

        return array_map(fn (array $row, int $index): array => $row + ['leading' => $index === $leader], $rows, array_keys($rows));
    }

    /**
     * Closes the test: the winner — the one given, or the leader — goes to everybody who has not
     * received the message yet.
     *
     * @return int emails queued for the rest of the audience
     */
    public function decide(Message $message, ?string $winner = null, string $by = 'schedule'): int
    {
        $test = $message->ab_test;

        if (! is_array($test) || ($test['winner'] ?? null) !== null) {
            return 0;
        }

        $standings = $this->standings($message);
        $winner = in_array($winner, array_column($standings, 'key'), true) ? $winner : collect($standings)->firstWhere('leading', true)['key'];

        $message->forceFill(['ab_test' => ['winner' => $winner, 'decided_at' => now()->toIso8601String(), 'decided_by' => $by] + $test])->save();

        if (! in_array($message->status, [MessageStatus::Sending, MessageStatus::Paused], true)) {
            return 0;
        }

        $queued = $message->status === MessageStatus::Sending ? app(MessageDispatchService::class)->dispatch($message) : 0;
        app(MessageCompletionService::class)->completeIfFinished($message->refresh());

        return $queued;
    }

    /**
     * The tests whose time is up and whose test group has been served.
     *
     * @return list<Message>
     */
    public function due(): array
    {
        return Message::query()->where('status', MessageStatus::Sending)->whereNotNull('ab_test')->get()
            ->filter(fn (Message $message): bool => $message->isTestingVariants()
                && ($message->ab_test['automatic'] ?? true)
                && now()->gte(Carbon::parse($message->ab_test['started_at'])->addHours((int) $message->ab_test['hours']))
                && ! $message->sends()->whereNull('sent_at')->whereNull('failed_at')->exists())
            ->values()
            ->all();
    }
}
