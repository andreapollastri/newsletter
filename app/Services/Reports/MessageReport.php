<?php

namespace App\Services\Reports;

use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Everything the report of one message shows — on screen, in the downloads, in the shared link and in
 * the API — computed in one place so the numbers cannot differ between them.
 *
 * Opens and clicks made by machines (mail privacy proxies, link scanners) are counted apart and never
 * enter the rates. Rates are over what was delivered: sent minus bounced.
 */
class MessageReport
{
    public const int TIMELINE_HOURS = 48;

    /**
     * @return array<string, mixed>
     */
    public function build(Message $message): array
    {
        $message->loadMissing(['campaign:id,name', 'senderIdentity', 'tags:id,name', 'excludedTags:id,name', 'segment:id,name']);

        $summary = $this->summary($message);

        return [
            'message' => [
                'id' => $message->id,
                'subject' => $message->subject,
                'preheader' => $message->preheader,
                'campaign' => $message->campaign?->name,
                'status' => $message->status->value,
                'sender' => $message->senderIdentity?->isVerified() ? $message->senderIdentity->name.' <'.$message->senderIdentity->email.'>' : trim(config('mail.from.name').' <'.config('mail.from.address').'>'),
                'audience' => $message->audienceLabels(),
                'started_at' => $summary['started_at'],
                'sent_at' => $message->sent_at?->toIso8601String(),
                'cancelled_at' => $message->cancelled_at?->toIso8601String(),
            ],
            'summary' => array_diff_key($summary, ['started_at' => true]),
            'funnel' => [
                ['key' => 'sent', 'value' => $summary['sent']],
                ['key' => 'delivered', 'value' => $summary['delivered']],
                ['key' => 'opened', 'value' => $summary['unique_opens']],
                ['key' => 'clicked', 'value' => $summary['unique_clicks']],
            ],
            'timeline' => $this->timeline($message, $summary['started_at']),
            'links' => $this->links($message),
            'clients' => $this->breakdown($message, 'client'),
            'devices' => $this->breakdown($message, 'device'),
            'domains' => $this->domains($message),
            'unsubscribe_reasons' => $this->unsubscribeReasons($message),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Message $message): array
    {
        $sends = fn () => MessageSend::query()->where('message_id', $message->id);
        $opens = fn () => DB::table('message_opens')->join('message_sends', 'message_opens.message_send_id', '=', 'message_sends.id')->where('message_sends.message_id', $message->id);

        $sent = $sends()->whereNotNull('sent_at')->count();
        $bounces = DB::table('bounces')->join('message_sends', 'bounces.message_send_id', '=', 'message_sends.id')->where('message_sends.message_id', $message->id);
        $hard = (clone $bounces)->where('bounces.type', 'hard')->count();
        $bounced = (clone $bounces)->count();
        $reported = $sends()->whereNotNull('delivered_at')->count();
        $delivered = $reported > 0 ? $reported : max(0, $sent - $bounced);
        $uniqueOpens = $sends()->where('opens_count', '>', 0)->count();
        $uniqueClicks = $sends()->where('clicks_count', '>', 0)->count();
        $unsubscribes = Subscriber::withTrashed()->where('unsubscribed_from_message_id', $message->id)->count();
        $base = max(0, $sent - $bounced);
        $rate = fn (int $part, int $whole): ?float => $whole > 0 ? round($part / $whole * 100, 1) : null;

        return [
            'started_at' => ($first = $sends()->min('sent_at')) ? Carbon::parse($first, 'UTC')->toIso8601String() : null,
            'recipients' => $sends()->count(),
            'sent' => $sent,
            'failed' => $sends()->whereNull('sent_at')->whereNotNull('failed_at')->count(),
            'pending' => $sends()->whereNull('sent_at')->whereNull('failed_at')->count(),
            'delivered' => $delivered,
            'delivery_reported' => $reported > 0,
            'unique_opens' => $uniqueOpens,
            'total_opens' => (int) $sends()->sum('opens_count'),
            'machine_opens' => $opens()->where('message_opens.is_machine', true)->count(),
            'unique_clicks' => $uniqueClicks,
            'total_clicks' => (int) $sends()->sum('clicks_count'),
            'bounces' => $bounced,
            'hard_bounces' => $hard,
            'soft_bounces' => $bounced - $hard,
            'complaints' => $sends()->whereNotNull('complained_at')->count(),
            'unsubscribes' => $unsubscribes,
            'open_rate' => $rate($uniqueOpens, $base),
            'click_rate' => $rate($uniqueClicks, $base),
            'click_to_open_rate' => $rate($uniqueClicks, $uniqueOpens),
            'bounce_rate' => $rate($bounced, $sent),
            'unsubscribe_rate' => $rate($unsubscribes, $base),
        ];
    }

    /**
     * First opens and first clicks per hour, for the two days after the first email left.
     *
     * @return list<array{hour: int, opens: int, clicks: int}>
     */
    private function timeline(Message $message, ?string $startedAt): array
    {
        if ($startedAt === null) {
            return [];
        }

        $start = Carbon::parse($startedAt);
        $end = $start->copy()->addHours(self::TIMELINE_HOURS);

        $perHour = function (string $table, string $column) use ($message, $start, $end): array {
            $counts = array_fill(0, self::TIMELINE_HOURS, 0);

            DB::table($table)
                ->join('message_sends', "{$table}.message_send_id", '=', 'message_sends.id')
                ->where('message_sends.message_id', $message->id)
                ->where("{$table}.is_machine", false)
                ->whereBetween("{$table}.{$column}", [$start, $end])
                ->orderBy("{$table}.id")
                ->select("{$table}.id", "{$table}.{$column} as at")
                ->lazy(5000)
                ->each(function (object $row) use (&$counts, $start): void {
                    $hour = (int) floor($start->diffInSeconds(Carbon::parse($row->at, 'UTC')) / 3600);

                    if ($hour >= 0 && $hour < self::TIMELINE_HOURS) {
                        $counts[$hour]++;
                    }
                });

            return $counts;
        };

        $opens = $perHour('message_opens', 'opened_at');
        $clicks = $perHour('message_clicks', 'clicked_at');

        return array_map(fn (int $hour): array => ['hour' => $hour, 'opens' => $opens[$hour], 'clicks' => $clicks[$hour]], range(0, self::TIMELINE_HOURS - 1));
    }

    /**
     * @return list<array{url: string, unique: int, total: int}>
     */
    private function links(Message $message): array
    {
        return DB::table('message_clicks')
            ->join('message_sends', 'message_clicks.message_send_id', '=', 'message_sends.id')
            ->where('message_sends.message_id', $message->id)
            ->where('message_clicks.is_machine', false)
            ->selectRaw('message_clicks.url as url, COUNT(*) as people, SUM(message_clicks.clicks_total) as total')
            ->groupBy('message_clicks.url')
            ->orderByDesc('people')
            ->orderBy('url')
            ->limit(50)
            ->get()
            ->map(fn (object $row): array => ['url' => (string) $row->url, 'unique' => (int) $row->people, 'total' => (int) $row->total])
            ->all();
    }

    /**
     * Opens by the program or the kind of device they came from. What is not known is one group.
     *
     * @return list<array{name: ?string, count: int}>
     */
    private function breakdown(Message $message, string $column): array
    {
        return DB::table('message_opens')
            ->join('message_sends', 'message_opens.message_send_id', '=', 'message_sends.id')
            ->where('message_sends.message_id', $message->id)
            ->where('message_opens.is_machine', false)
            ->selectRaw("message_opens.{$column} as name, COUNT(*) as aggregate")
            ->groupBy("message_opens.{$column}")
            ->orderByDesc('aggregate')
            ->orderBy("message_opens.{$column}")
            ->get()
            ->map(fn (object $row): array => ['name' => $row->name, 'count' => (int) $row->aggregate])
            ->all();
    }

    /**
     * The mail providers people read at: the ten with most recipients, and the rest together.
     *
     * @return list<array{domain: string, sent: int, opened: int, clicked: int, bounced: int}>
     */
    private function domains(Message $message): array
    {
        $domains = [];

        DB::table('message_sends')
            ->join('subscribers', 'message_sends.subscriber_id', '=', 'subscribers.id')
            ->leftJoin('bounces', 'bounces.message_send_id', '=', 'message_sends.id')
            ->where('message_sends.message_id', $message->id)
            ->whereNotNull('message_sends.sent_at')
            ->orderBy('message_sends.id')
            ->select('message_sends.id', 'subscribers.email', 'message_sends.opens_count', 'message_sends.clicks_count', 'bounces.id as bounce_id')
            ->lazy(5000)
            ->each(function (object $row) use (&$domains): void {
                $domain = strtolower((string) substr((string) strrchr((string) $row->email, '@'), 1));
                $domains[$domain] ??= ['domain' => $domain, 'sent' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0];
                $domains[$domain]['sent']++;
                $domains[$domain]['opened'] += $row->opens_count > 0 ? 1 : 0;
                $domains[$domain]['clicked'] += $row->clicks_count > 0 ? 1 : 0;
                $domains[$domain]['bounced'] += $row->bounce_id !== null ? 1 : 0;
            });

        usort($domains, fn (array $a, array $b): int => [$b['sent'], $a['domain']] <=> [$a['sent'], $b['domain']]);

        $top = array_slice($domains, 0, 10);
        $rest = array_slice($domains, 10);

        if ($rest !== []) {
            $top[] = [
                'domain' => '',
                'sent' => array_sum(array_column($rest, 'sent')),
                'opened' => array_sum(array_column($rest, 'opened')),
                'clicked' => array_sum(array_column($rest, 'clicked')),
                'bounced' => array_sum(array_column($rest, 'bounced')),
            ];
        }

        return $top;
    }

    /**
     * @return list<array{reason: ?string, count: int}>
     */
    private function unsubscribeReasons(Message $message): array
    {
        return Subscriber::withTrashed()
            ->where('unsubscribed_from_message_id', $message->id)
            ->toBase()
            ->selectRaw('unsubscribe_reason as reason, COUNT(*) as aggregate')
            ->groupBy('unsubscribe_reason')
            ->orderByDesc('aggregate')
            ->get()
            ->map(fn (object $row): array => ['reason' => $row->reason, 'count' => (int) $row->aggregate])
            ->all();
    }
}
