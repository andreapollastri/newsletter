<?php

namespace App\Services\Reports;

use App\Enums\MessageStatus;
use App\Enums\SubscriberStatus;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Support\Timezones;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How the newsletter is doing over a period, against the period before it: what went out and how
 * people answered, how the list grew, who is still reading, when they read.
 *
 * Messages sent only to testing tags are left out, as everywhere else; machine opens never count.
 */
class OverviewReport
{
    public const array PERIODS = [7, 30, 90, 365];

    /** The heat map reads every open of the period: it never looks further back than this. */
    private const int HEATMAP_DAYS = 90;

    /**
     * @return array<string, mixed>
     */
    public function build(int $days, string $zone, ?string $campaignId = null): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 30;
        $now = now();
        $from = $now->copy()->setTimezone($zone)->startOfDay()->subDays($days - 1)->utc();
        $previousFrom = $from->copy()->subDays($days);

        $current = $this->totals($from, $now, $campaignId);
        $previous = $this->totals($previousFrom, $from, $campaignId);

        return [
            'period' => ['days' => $days, 'from' => $from->toIso8601String(), 'to' => $now->toIso8601String(), 'zone' => $zone, 'campaign' => $campaignId ? Campaign::query()->whereKey($campaignId)->value('name') : null],
            'kpis' => collect($current)->map(fn (int|float|null $value, string $key): array => ['value' => $value, 'previous' => $previous[$key]])->all(),
            'series' => $this->series($from, $now, $zone, $days, $campaignId),
            'growth' => $this->growth($from, $now, $zone, $days),
            'sources' => $this->sources($from, $now),
            'cohorts' => $this->cohorts($now),
            'heatmap' => $this->heatmap(max($from, $now->copy()->subDays(self::HEATMAP_DAYS)), $now, $zone, $campaignId),
            'messages' => $this->messages($from, $now, $campaignId),
            'campaigns' => $this->campaigns($from, $now),
        ];
    }

    /**
     * @return Builder<MessageSend>
     */
    private function sends(Carbon $from, Carbon $to, ?string $campaignId): Builder
    {
        return MessageSend::query()
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', $from)
            ->where('sent_at', '<', $to)
            ->whereHas('message', fn (Builder $message) => $message->forStatistics()->when($campaignId, fn (Builder $query) => $query->where('campaign_id', $campaignId)));
    }

    /**
     * @return array<string, int|float|null>
     */
    private function totals(Carbon $from, Carbon $to, ?string $campaignId): array
    {
        $sent = $this->sends($from, $to, $campaignId)->count();
        $opened = $this->sends($from, $to, $campaignId)->where('opens_count', '>', 0)->count();
        $clicked = $this->sends($from, $to, $campaignId)->where('clicks_count', '>', 0)->count();
        $bounced = $this->sends($from, $to, $campaignId)->whereHas('bounce')->count();
        $unsubscribed = Subscriber::withTrashed()
            ->where('unsubscribed_at', '>=', $from)->where('unsubscribed_at', '<', $to)
            ->when($campaignId, fn (Builder $query) => $query->whereIn('unsubscribed_from_message_id', Message::query()->where('campaign_id', $campaignId)->select('id')))
            ->count();
        $gained = Subscriber::withTrashed()->where('confirmed_at', '>=', $from)->where('confirmed_at', '<', $to)->count();
        $base = max(0, $sent - $bounced);
        $rate = fn (int $part, int $whole): ?float => $whole > 0 ? round($part / $whole * 100, 1) : null;

        return [
            'messages_sent' => Message::query()->forStatistics()->where('status', MessageStatus::Sent)->where('sent_at', '>=', $from)->where('sent_at', '<', $to)->when($campaignId, fn (Builder $query) => $query->where('campaign_id', $campaignId))->count(),
            'emails_sent' => $sent,
            'open_rate' => $rate($opened, $base),
            'click_rate' => $rate($clicked, $base),
            'bounce_rate' => $rate($bounced, $sent),
            'unsubscribe_rate' => $rate($unsubscribed, $base),
            'new_subscribers' => $gained,
            'unsubscribes' => $unsubscribed,
        ];
    }

    /**
     * Emails sent, first opens and first clicks per day — per week when the period is long.
     *
     * @return list<array{date: string, sent: int, opens: int, clicks: int}>
     */
    private function series(Carbon $from, Carbon $to, string $zone, int $days, ?string $campaignId): array
    {
        $ofMessages = fn (Builder $send) => $send->whereHas('message', fn (Builder $message) => $message->forStatistics()->when($campaignId, fn (Builder $query) => $query->where('campaign_id', $campaignId)));

        $sent = Timezones::countByDay($this->sends($from, $to, $campaignId), 'sent_at', $from, $to, $zone);
        $opens = Timezones::countByDay(DB::table('message_opens')->where('is_machine', false)->whereIn('message_send_id', $ofMessages(MessageSend::query())->select('id')), 'opened_at', $from, $to, $zone);
        $clicks = Timezones::countByDay(DB::table('message_clicks')->where('is_machine', false)->whereIn('message_send_id', $ofMessages(MessageSend::query())->select('id')), 'clicked_at', $from, $to, $zone);

        return $this->buckets($from, $to, $zone, $days, fn (string $date): array => ['sent' => $sent[$date] ?? 0, 'opens' => $opens[$date] ?? 0, 'clicks' => $clicks[$date] ?? 0]);
    }

    /**
     * People gained and lost per day (or week), and the size of the list at the end of each.
     *
     * @return list<array{date: string, gained: int, lost: int, total: int}>
     */
    private function growth(Carbon $from, Carbon $to, string $zone, int $days): array
    {
        $gained = Timezones::countByDay(Subscriber::withTrashed()->whereNotNull('confirmed_at'), 'confirmed_at', $from, $to, $zone);
        $lost = Timezones::countByDay(Subscriber::withTrashed()->whereNotNull('unsubscribed_at'), 'unsubscribed_at', $from, $to, $zone);

        $rows = $this->buckets($from, $to, $zone, $days, fn (string $date): array => ['gained' => $gained[$date] ?? 0, 'lost' => $lost[$date] ?? 0]);

        // The size of the list is known today; each earlier point is worked back from it.
        $total = Subscriber::query()->where('status', SubscriberStatus::Confirmed)->count();

        for ($i = count($rows) - 1; $i >= 0; $i--) {
            $rows[$i]['total'] = max(0, $total);
            $total -= $rows[$i]['gained'] - $rows[$i]['lost'];
        }

        return $rows;
    }

    /**
     * @param  callable(string): array<string, int>  $valuesOf
     * @return list<array<string, int|string>>
     */
    private function buckets(Carbon $from, Carbon $to, string $zone, int $days, callable $valuesOf): array
    {
        $weekly = $days > 90;
        $rows = [];
        $day = $from->copy()->setTimezone($zone)->startOfDay();
        $last = $to->copy()->setTimezone($zone)->startOfDay();

        while ($day <= $last) {
            $values = $valuesOf($day->toDateString());
            $key = $weekly ? $day->copy()->startOfWeek()->toDateString() : $day->toDateString();

            if (isset($rows[$key])) {
                foreach ($values as $name => $value) {
                    $rows[$key][$name] += $value;
                }
            } else {
                $rows[$key] = ['date' => $key] + $values;
            }

            $day->addDay();
        }

        return array_values($rows);
    }

    /**
     * Where the people who joined in the period came from.
     *
     * @return list<array{source: string, count: int}>
     */
    private function sources(Carbon $from, Carbon $to): array
    {
        return DB::table('consents')
            ->where('granted_at', '>=', $from)->where('granted_at', '<', $to)
            ->selectRaw('source, COUNT(*) as aggregate')
            ->groupBy('source')
            ->orderByDesc('aggregate')
            ->get()
            ->map(fn (object $row): array => ['source' => (string) $row->source, 'count' => (int) $row->aggregate])
            ->all();
    }

    /**
     * Confirmed subscribers by how recently they opened or clicked: active within 90 days, at risk
     * within 180, inactive beyond; new if they joined in the last 30 days and have not engaged yet;
     * never reached if nothing was ever sent to them.
     *
     * @return array{active: int, at_risk: int, inactive: int, new: int, never_sent: int}
     */
    private function cohorts(Carbon $now): array
    {
        $confirmed = fn (): Builder => Subscriber::query()->where('status', SubscriberStatus::Confirmed);

        $engagedSince = fn (Carbon $since): \Closure => fn (Builder $send) => $send
            ->where('sent_at', '>=', $since)
            ->where(fn (Builder $query) => $query->where('opens_count', '>', 0)->orWhere('clicks_count', '>', 0));

        $total = $confirmed()->count();
        $active = $confirmed()->whereHas('messageSends', $engagedSince($now->copy()->subDays(90)))->count();
        $withinHalfYear = $confirmed()->whereHas('messageSends', $engagedSince($now->copy()->subDays(180)))->count();
        $neverSent = $confirmed()->whereDoesntHave('messageSends', fn (Builder $send) => $send->whereNotNull('sent_at'))->count();
        $new = $confirmed()->where('confirmed_at', '>=', $now->copy()->subDays(30))
            ->whereHas('messageSends', fn (Builder $send) => $send->whereNotNull('sent_at'))
            ->whereDoesntHave('messageSends', $engagedSince($now->copy()->subDays(180)))->count();

        return [
            'active' => $active,
            'at_risk' => $withinHalfYear - $active,
            'inactive' => max(0, $total - $withinHalfYear - $neverSent - $new),
            'new' => $new,
            'never_sent' => $neverSent,
        ];
    }

    /**
     * Opens by weekday (0 = Monday) and hour of the organisation's zone.
     *
     * @return list<list<int>> seven rows of twenty-four counts
     */
    private function heatmap(Carbon $from, Carbon $to, string $zone, ?string $campaignId): array
    {
        $grid = array_fill(0, 7, array_fill(0, 24, 0));

        DB::table('message_opens')
            ->where('is_machine', false)
            ->where('opened_at', '>=', $from)->where('opened_at', '<', $to)
            ->when($campaignId, fn ($query) => $query->whereIn('message_send_id', MessageSend::query()->whereIn('message_id', Message::query()->where('campaign_id', $campaignId)->select('id'))->select('id')))
            ->orderBy('id')
            ->select('id', 'opened_at')
            ->lazy(10000)
            ->each(function (object $row) use (&$grid, $zone): void {
                $at = Carbon::parse($row->opened_at, 'UTC')->setTimezone($zone);
                $grid[$at->dayOfWeekIso - 1][$at->hour]++;
            });

        return $grid;
    }

    /**
     * The messages sent in the period, best open rate first.
     *
     * @return list<array<string, mixed>>
     */
    private function messages(Carbon $from, Carbon $to, ?string $campaignId): array
    {
        return Message::query()
            ->forStatistics()
            ->where('status', MessageStatus::Sent)
            ->where('sent_at', '>=', $from)->where('sent_at', '<', $to)
            ->when($campaignId, fn (Builder $query) => $query->where('campaign_id', $campaignId))
            ->with('campaign:id,name')
            ->withCount([
                'sends as sent_count' => fn (Builder $send) => $send->whereNotNull('sent_at'),
                'sends as opened_count' => fn (Builder $send) => $send->where('opens_count', '>', 0),
                'sends as clicked_count' => fn (Builder $send) => $send->where('clicks_count', '>', 0),
                'bounces as bounced_count',
            ])
            ->latest('sent_at')
            ->limit(50)
            ->get()
            ->map(function (Message $message): array {
                $base = max(0, $message->sent_count - $message->bounced_count);

                return [
                    'id' => $message->id,
                    'subject' => $message->subject,
                    'campaign' => $message->campaign?->name,
                    'sent_at' => $message->sent_at?->toIso8601String(),
                    'sent' => (int) $message->sent_count,
                    'open_rate' => $base > 0 ? round($message->opened_count / $base * 100, 1) : null,
                    'click_rate' => $base > 0 ? round($message->clicked_count / $base * 100, 1) : null,
                    'bounces' => (int) $message->bounced_count,
                ];
            })
            ->all();
    }

    /**
     * Campaigns side by side, for the messages each sent in the period.
     *
     * @return list<array<string, mixed>>
     */
    private function campaigns(Carbon $from, Carbon $to): array
    {
        return Campaign::query()->orderBy('name')->get(['id', 'name'])
            ->map(function (Campaign $campaign) use ($from, $to): ?array {
                $totals = $this->totals($from, $to, $campaign->id);

                return $totals['emails_sent'] === 0 ? null : ['id' => $campaign->id, 'name' => $campaign->name] + array_intersect_key($totals, array_flip(['messages_sent', 'emails_sent', 'open_rate', 'click_rate', 'bounce_rate', 'unsubscribe_rate']));
            })
            ->filter()
            ->values()
            ->all();
    }
}
