<?php

namespace App\Services;

use App\Enums\MessageStatus;
use App\Enums\SubscriberStatus;
use App\Models\Bounce;
use App\Models\Message;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Support\Timezones;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of the dashboard. Same definitions as 2.x: sends that only went to testing tags are
 * left out, the open rate is unique opens over sends, the click rate is unique clicks over the sends
 * of messages that had at least one clicked link.
 */
class DashboardStatistics
{
    public const array PERIODS = ['24h', '7d', '1m', '6m', '1y'];

    /**
     * @return array<string, int|float|null>
     */
    public function summary(string $period, ?string $campaignId): array
    {
        $since = $this->since($period);
        $messageIds = $campaignId ? Message::query()->where('campaign_id', $campaignId)->pluck('id') : null;

        $sends = fn (): Builder => MessageSend::query()
            ->forStatistics()
            ->where('sent_at', '>=', $since)
            ->when($messageIds, fn (Builder $query) => $query->whereIn('message_id', $messageIds))
            ->whereNotNull('sent_at');

        $sendsCount = $sends()->count();
        $uniqueOpens = $sends()->where('opens_count', '>', 0)->count();
        $uniqueClicks = $sends()->where('clicks_count', '>', 0)->count();

        $statisticsMessageIds = Message::query()
            ->forStatistics()
            ->when($campaignId, fn (Builder $query) => $query->where('campaign_id', $campaignId))
            ->pluck('id');

        $messagesWithLinks = DB::table('message_clicks')
            ->join('message_sends', 'message_clicks.message_send_id', '=', 'message_sends.id')
            ->where('message_sends.sent_at', '>=', $since)
            ->when($messageIds, fn ($query) => $query->whereIn('message_sends.message_id', $messageIds))
            ->whereIn('message_sends.message_id', $statisticsMessageIds)
            ->whereNotNull('message_sends.sent_at')
            ->distinct()
            ->pluck('message_sends.message_id');

        $sendsWithLinks = $sends()->whereIn('message_id', $messagesWithLinks)->count();

        return [
            'new_subscribers' => Subscriber::query()->where('status', SubscriberStatus::Confirmed)->where('confirmed_at', '>=', $since)->count(),
            'total_subscribers' => Subscriber::query()->where('status', SubscriberStatus::Confirmed)->count(),
            'unsubscribes' => Subscriber::query()->where('status', SubscriberStatus::Unsubscribed)->where('unsubscribed_at', '>=', $since)->count(),
            'emails_sent' => $sendsCount,
            'messages_sent' => Message::query()
                ->forStatistics()
                ->where('status', MessageStatus::Sent)
                ->where('sent_at', '>=', $since)
                ->when($campaignId, fn (Builder $query) => $query->where('campaign_id', $campaignId))
                ->count(),
            'unique_opens' => $uniqueOpens,
            'unique_clicks' => $uniqueClicks,
            'sends_with_links' => $sendsWithLinks,
            'open_rate' => $sendsCount > 0 ? round($uniqueOpens / $sendsCount * 100, 1) : null,
            'click_rate' => $sendsWithLinks > 0 ? round($uniqueClicks / $sendsWithLinks * 100, 1) : null,
            'bounces' => Bounce::query()
                ->where('detected_at', '>=', $since)
                ->whereHas('messageSend', function (Builder $query) use ($messageIds): void {
                    $query->forStatistics();
                    if ($messageIds !== null) {
                        $query->whereIn('message_id', $messageIds);
                    }
                })
                ->count(),
        ];
    }

    /**
     * Sends and opens per hour (last 24 hours) or per day of the reader's zone.
     *
     * @return list<array{bucket: string, sends: int, opens: int}>
     */
    public function chart(string $period, ?string $campaignId, string $zone): array
    {
        $since = $this->since($period);
        $now = now();
        $messageIds = $campaignId ? Message::query()->where('campaign_id', $campaignId)->pluck('id') : null;

        $sends = MessageSend::query()
            ->forStatistics()
            ->whereNotNull('sent_at')
            ->when($messageIds, fn (Builder $query) => $query->whereIn('message_id', $messageIds));

        $opens = MessageOpen::query()
            ->whereHas('messageSend', fn (Builder $query) => $query
                ->forStatistics()
                ->when($messageIds, fn (Builder $inner) => $inner->whereIn('message_id', $messageIds)));

        if ($period === '24h') {
            $perHour = fn (Builder $query, string $column): array => $query
                ->where($column, '>=', $since)
                ->pluck($column)
                ->countBy(fn (Carbon $at): string => $at->copy()->utc()->format('Y-m-d\TH:00:00\Z'))
                ->all();
            $sendCounts = $perHour($sends, 'sent_at');
            $openCounts = $perHour($opens, 'opened_at');

            $buckets = [];
            for ($i = 23; $i >= 0; $i--) {
                $key = $now->copy()->utc()->subHours($i)->format('Y-m-d\TH:00:00\Z');
                $buckets[] = ['bucket' => $key, 'sends' => (int) ($sendCounts[$key] ?? 0), 'opens' => (int) ($openCounts[$key] ?? 0)];
            }

            return $buckets;
        }

        $days = ['7d' => 7, '1m' => 30, '6m' => 180, '1y' => 365][$period] ?? 30;
        $today = $now->copy()->setTimezone($zone)->startOfDay();
        $fromUtc = $today->copy()->subDays($days - 1)->utc();

        $sendCounts = Timezones::countByDay($sends, 'sent_at', $fromUtc, $now, $zone);
        $openCounts = Timezones::countByDay($opens, 'opened_at', $fromUtc, $now, $zone);

        $buckets = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $key = $today->copy()->subDays($i)->toDateString();
            $buckets[] = ['bucket' => $key, 'sends' => (int) ($sendCounts[$key] ?? 0), 'opens' => (int) ($openCounts[$key] ?? 0)];
        }

        return $buckets;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latestMessages(?string $campaignId): array
    {
        return Message::query()
            ->forStatistics()
            ->with('campaign:id,name')
            ->where('status', MessageStatus::Sent)
            ->when($campaignId, fn (Builder $query) => $query->where('campaign_id', $campaignId))
            ->withCount(['sends as sent_count' => fn (Builder $query) => $query->whereNotNull('sent_at')])
            ->withCount(['sends as opened_count' => fn (Builder $query) => $query->where('opens_count', '>', 0)])
            ->withCount(['sends as clicked_count' => fn (Builder $query) => $query->where('clicks_count', '>', 0)])
            ->latest('sent_at')
            ->limit(6)
            ->get()
            ->map(fn (Message $message): array => [
                'id' => $message->id,
                'subject' => $message->subject,
                'campaign' => $message->campaign?->name,
                'sent_at' => $message->sent_at?->toIso8601String(),
                'sent' => (int) $message->sent_count,
                'opened' => (int) $message->opened_count,
                'clicked' => (int) $message->clicked_count,
            ])
            ->all();
    }

    private function since(string $period): Carbon
    {
        return match ($period) {
            '24h' => now()->subHours(24),
            '7d' => now()->subDays(7),
            '6m' => now()->subMonths(6),
            '1y' => now()->subYear(),
            default => now()->subMonth(),
        };
    }
}
