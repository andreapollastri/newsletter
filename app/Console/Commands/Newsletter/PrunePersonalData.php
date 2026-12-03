<?php

namespace App\Console\Commands\Newsletter;

use App\Enums\SubscriberStatus;
use App\Models\Subscriber;
use App\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PrunePersonalData extends Command
{
    /** The rules of Settings → Privacy, each with the number of days it keeps things (0 = for ever). */
    public const array RULES = ['tracking' => 'privacy.retention.tracking_days', 'bounces' => 'privacy.retention.bounce_days', 'pending' => 'privacy.retention.pending_days'];

    protected $signature = 'newsletter:prune-personal-data';

    protected $description = 'Apply the retention rules of Settings → Privacy (request details of opens and clicks, raw bounce messages, sign-ups never confirmed) and remove old events and webhook calls';

    public function handle(): int
    {
        $tracking = (int) Settings::get(self::RULES['tracking'], 0);
        $bounces = (int) Settings::get(self::RULES['bounces'], 0);
        $pending = (int) Settings::get(self::RULES['pending'], 0);

        if ($tracking > 0) {
            // The open and the click stay, and so do the counts: what goes is where they came from.
            $forgotten = ['ip_address' => null, 'user_agent' => null];
            $opens = DB::table('message_opens')->where('opened_at', '<', now()->subDays($tracking))->where(fn ($query) => $query->whereNotNull('ip_address')->orWhereNotNull('user_agent'))->update($forgotten);
            $clicks = DB::table('message_clicks')->where('clicked_at', '<', now()->subDays($tracking))->where(fn ($query) => $query->whereNotNull('ip_address')->orWhereNotNull('user_agent'))->update($forgotten);

            $this->components->info("Forgot the address and the program behind {$opens} opens and {$clicks} clicks.");
        }

        if ($bounces > 0) {
            $emptied = DB::table('bounces')->where('detected_at', '<', now()->subDays($bounces))->whereNotNull('raw_message')->update(['raw_message' => null]);

            $this->components->info("Emptied the raw message of {$emptied} bounces.");
        }

        if ($pending > 0) {
            $removed = 0;

            Subscriber::query()
                ->where('status', SubscriberStatus::Pending)
                ->where('created_at', '<', now()->subDays($pending))
                ->whereDoesntHave('messageSends')
                ->chunkById(200, function ($subscribers) use (&$removed): void {
                    foreach ($subscribers as $subscriber) {
                        $subscriber->consents()->delete();
                        $subscriber->forceDelete();
                        $removed++;
                    }
                });

            $this->components->info("Removed {$removed} sign-ups that were never confirmed.");
        }

        // Events received from other systems and the log of webhook calls: kept for a while, not for ever.
        if (($keep = (int) config('newsletter.automation_webhooks.keep_days', 90)) > 0) {
            $events = DB::table('subscriber_events')->where('created_at', '<', now()->subDays($keep))->delete();
            $calls = DB::table('webhook_deliveries')->where('created_at', '<', now()->subDays($keep))->delete();

            $this->components->info("Removed {$events} events and {$calls} webhook calls older than {$keep} days.");
        }

        return self::SUCCESS;
    }
}
