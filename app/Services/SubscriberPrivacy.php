<?php

namespace App\Services;

use App\Audit\Audit;
use App\Enums\SubscriberStatus;
use App\Models\Activity;
use App\Models\Bounce;
use App\Models\Consent;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use App\Models\Suppression;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the law asks of a mailing list: proof of consent, the right to get one's data, the right
 * to be forgotten, and a list of addresses that must never come back.
 */
class SubscriberPrivacy
{
    /** How the consent being recorded was given, when the caller knows better than the request does. */
    private static ?string $source = null;

    /** The reasons of suppression a person lifts by subscribing again and confirming (Suppression list → Coming back). */
    public const string COMING_BACK = 'privacy.suppression_lifted_by';

    /**
     * Suppressed addresses whose owner can come back by themselves: they subscribe again, receive
     * the confirmation email, and following its link lifts the block. By default every reason —
     * it is the person's own choice. For the reasons left out, nothing is sent and only somebody of
     * the organisation can take the address off the list.
     *
     * @return list<string>
     */
    public static function reasonsLiftedByConfirming(): array
    {
        $reasons = Settings::get(self::COMING_BACK);

        return is_array($reasons) ? array_values(array_intersect(Suppression::REASONS, $reasons)) : Suppression::REASONS;
    }

    /**
     * Runs `$callback` recording every consent it causes as coming from `$source` (`import`, `form`…).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function from(string $source, callable $callback): mixed
    {
        $previous = self::$source;
        self::$source = $source;

        try {
            return $callback();
        } finally {
            self::$source = $previous;
        }
    }

    /**
     * Keeps the consent record in step with the subscriber's status. Called on every save.
     */
    public function follow(Subscriber $subscriber): void
    {
        if (! $subscriber->wasRecentlyCreated && ! $subscriber->wasChanged('status')) {
            return;
        }

        if ($subscriber->status === SubscriberStatus::Confirmed) {
            $this->grant($subscriber);
        } elseif ($subscriber->wasChanged('status')) {
            $this->revoke($subscriber, $subscriber->status === SubscriberStatus::Bounced ? 'bounce' : $this->source());
        }
    }

    /**
     * The form was sent: remember when and from where, to complete it when the link is clicked.
     */
    public function requested(Subscriber $subscriber, Request $request, string $wording): void
    {
        $subscriber->consents()->whereNull('granted_at')->delete();

        $subscriber->consents()->create([
            'source' => 'form',
            'proof_captured' => true,
            'wording' => $wording,
            'requested_at' => now(),
            'request_ip' => $request->ip(),
            'request_user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
        ]);
    }

    private function grant(Subscriber $subscriber): void
    {
        if ($subscriber->consents()->whereNotNull('granted_at')->whereNull('revoked_at')->exists()) {
            return;
        }

        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $pending = $subscriber->consents()->whereNull('granted_at')->latest('id')->first();

        if ($pending !== null) {
            // Double opt-in: the click on the link in the email completes what the form started.
            $pending->update([
                'granted_at' => now(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : Str::limit((string) $request->userAgent(), 500, ''),
            ]);

            return;
        }

        $user = $request?->user();

        // Added by the organisation: it vouches for the consent, there is no proof from the person.
        $subscriber->consents()->create([
            'source' => $this->source(),
            'proof_captured' => false,
            'granted_at' => now(),
            'recorded_by' => $user instanceof User ? $user->id : null,
        ]);
    }

    private function revoke(Subscriber $subscriber, string $source): void
    {
        $subscriber->consents()->whereNull('granted_at')->delete();
        $subscriber->consents()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_source' => $source]);
    }

    private function source(): string
    {
        if (self::$source !== null) {
            return self::$source;
        }

        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return match (true) {
            $request === null => 'system',
            $request->is('api/*', 'mcp/*') => 'api',
            $request->routeIs('subscribe.*', 'unsubscribe*') => 'link',
            $request->user() !== null => 'admin',
            default => 'system',
        };
    }

    public function hash(string $email): string
    {
        return hash_hmac('sha256', Str::lower(trim($email)), $this->key());
    }

    /**
     * The key of the hashes. It is created by the migration; should it ever be missing, a new one is
     * made rather than hashing with no key at all.
     */
    private function key(): string
    {
        $key = Settings::get('privacy.suppression_key');

        if (! is_string($key) || $key === '') {
            $key = Str::random(64);
            Settings::set('privacy.suppression_key', $key);
        }

        return $key;
    }

    public function isSuppressed(string $email): bool
    {
        return Suppression::query()->where('email_hash', $this->hash($email))->exists();
    }

    public function suppression(string $email): ?Suppression
    {
        return Suppression::query()->where('email_hash', $this->hash($email))->first();
    }

    /**
     * Whether the person may subscribe again with this address: it is not on the list, or it is
     * there for a reason they can lift by confirming.
     */
    public function canComeBack(string $email): bool
    {
        $entry = $this->suppression($email);

        return $entry === null || in_array($entry->reason, self::reasonsLiftedByConfirming(), true);
    }

    public function suppress(string $email, string $reason, ?User $by = null, ?string $note = null): Suppression
    {
        return Suppression::query()->firstOrCreate(
            ['email_hash' => $this->hash($email)],
            ['reason' => $reason, 'note' => $note, 'added_by' => $by?->id],
        );
    }

    /**
     * The person asked again, with a confirmed double opt-in: their own choice lifts the block.
     * The entry, if there was one, is returned.
     */
    public function lift(string $email): ?Suppression
    {
        $entry = $this->suppression($email);
        $entry?->delete();

        return $entry;
    }

    /**
     * Everything held about one person, for a request of access or portability.
     *
     * @return array<string, mixed>
     */
    public function export(Subscriber $subscriber): array
    {
        $iso = fn ($date): ?string => $date?->toIso8601String();
        $sends = MessageSend::query()->where('subscriber_id', $subscriber->id)->with(['message:id,subject', 'opens', 'clicks'])->orderBy('created_at')->get();

        return [
            'exported_at' => now()->toIso8601String(),
            'subscriber' => [
                'id' => $subscriber->id,
                'email' => $subscriber->email,
                'name' => $subscriber->name,
                'status' => $subscriber->status->value,
                'subscribed_at' => $iso($subscriber->created_at),
                'confirmed_at' => $iso($subscriber->confirmed_at),
                'unsubscribed_at' => $iso($subscriber->unsubscribed_at),
            ],
            'tags' => $subscriber->tags()->orderBy('name')->pluck('name')->all(),
            'consents' => $subscriber->consents()->orderBy('id')->get()->map(fn (Consent $consent): array => [
                'source' => $consent->source,
                'proof_captured' => $consent->proof_captured,
                'wording' => $consent->wording,
                'requested_at' => $iso($consent->requested_at),
                'request_ip' => $consent->request_ip,
                'request_user_agent' => $consent->request_user_agent,
                'granted_at' => $iso($consent->granted_at),
                'ip_address' => $consent->ip_address,
                'user_agent' => $consent->user_agent,
                'revoked_at' => $iso($consent->revoked_at),
                'revoked_source' => $consent->revoked_source,
            ])->all(),
            'messages' => $sends->map(fn (MessageSend $send): array => [
                'subject' => $send->message?->subject,
                'sent_at' => $iso($send->sent_at),
                'failed_at' => $iso($send->failed_at),
                'opens' => $send->opens->map(fn ($open): array => ['at' => $iso($open->opened_at), 'ip_address' => $open->ip_address, 'user_agent' => $open->user_agent])->all(),
                'clicks' => $send->clicks->map(fn ($click): array => ['at' => $iso($click->clicked_at), 'url' => $click->url, 'ip_address' => $click->ip_address, 'user_agent' => $click->user_agent])->all(),
            ])->all(),
            'bounces' => Bounce::query()->where('email', $subscriber->email)->orderBy('detected_at')->get()
                ->map(fn (Bounce $bounce): array => ['type' => $bounce->type, 'detected_at' => $iso($bounce->detected_at)])->all(),
            'events' => SubscriberEvent::query()->where('subscriber_id', $subscriber->id)->orderBy('id')->get()
                ->map(fn (SubscriberEvent $event): array => ['event' => $event->name, 'data' => $event->payload, 'source' => $event->source, 'received_at' => $iso($event->created_at)])->all(),
        ];
    }

    /**
     * The right to be forgotten. Personal data goes; the numbers of past messages stay, tied to
     * nobody; the address goes on the suppression list so it cannot be added again by mistake.
     */
    public function erase(Subscriber $subscriber, ?User $by = null): void
    {
        DB::transaction(function () use ($subscriber, $by): void {
            $email = $subscriber->email;
            $sendIds = MessageSend::query()->where('subscriber_id', $subscriber->id)->pluck('id');

            $this->suppress($email, Suppression::ERASED, $by);

            foreach (['message_opens', 'message_clicks'] as $table) {
                foreach ($sendIds->chunk(500) as $chunk) {
                    DB::table($table)->whereIn('message_send_id', $chunk)->update(['ip_address' => null, 'user_agent' => null]);
                }
            }

            Bounce::query()->where('email', $email)->delete();
            $subscriber->consents()->delete();
            $subscriber->tags()->detach();
            // What other systems said about the person, and where the automations called for them.
            SubscriberEvent::query()->where('subscriber_id', $subscriber->id)->delete();
            WebhookDelivery::query()->where('subscriber_id', $subscriber->id)->update(['subscriber_id' => null]);

            // What the audit log says about this person no longer names them.
            Activity::query()
                ->where('subject_type', $subscriber->getMorphClass())
                ->where('subject_id', (string) $subscriber->id)
                ->update(['subject_label' => null, 'attribute_changes' => null, 'properties' => null]);

            $subscriber->forceFill([
                'email' => "erased-{$subscriber->id}@erased.invalid",
                'name' => null,
                'status' => SubscriberStatus::Unsubscribed,
                'confirmation_token' => null,
                'unsubscribed_at' => $subscriber->unsubscribed_at ?? now(),
                'erased_at' => now(),
            ])->saveQuietly();
            $subscriber->delete();

            Audit::action('subscribers.erased', null, ['subscriber' => $subscriber->id, 'messages_kept_for_statistics' => $sendIds->count()], $by);
        });
    }
}
