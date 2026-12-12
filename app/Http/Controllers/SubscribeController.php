<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmation;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Services\SubscriberPrivacy;
use App\Support\Organisation;
use App\Support\UserLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SubscribeController extends Controller
{
    public function __construct(private readonly SubscriberPrivacy $privacy) {}

    /**
     * What the person agreed to, kept with the proof of consent.
     */
    private function wording(): string
    {
        return __('Subscription form, confirmed by the link sent by email (double opt-in).');
    }

    public function showForm(): View
    {
        abort_unless(Organisation::signUpOpen(), 404);

        return view('subscribe.form', ['topics' => Tag::publicTopics()]);
    }

    /**
     * Takes a sign-up from the public form, or from a form embedded in another site. Nothing is
     * confirmed here: the person receives a link, and only following it subscribes them.
     */
    public function subscribe(Request $request): View
    {
        abort_unless(Organisation::signUpOpen(), 404);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'locale' => ['nullable', Rule::in(UserLocale::ALLOWED)],
            'topics' => ['nullable', 'array', 'max:50'],
            'topics.*' => ['string'],
        ]);

        // A field people never see was filled in: a program, which gets the same answer as everyone.
        if (filled($request->input('website'))) {
            return view('subscribe.pending');
        }

        // On the suppression list for a reason the person cannot lift: nothing is sent, and the answer
        // is the one everybody gets, so that the form does not tell who is on the list.
        if (! $this->privacy->canComeBack($data['email'])) {
            return view('subscribe.pending');
        }

        $locale = $data['locale'] ?? app()->getLocale();
        $topics = Tag::publicTopics()->whereIn('id', $data['topics'] ?? [])->modelKeys();
        $existing = Subscriber::where('email', $data['email'])->first();

        if ($existing?->status === SubscriberStatus::Confirmed) {
            return view('subscribe.already-subscribed');
        }

        if ($existing?->status === SubscriberStatus::Pending) {
            Mail::to($existing->email)->locale($existing->locale ?? $locale)->send(new SubscriptionConfirmation($existing));

            return view('subscribe.pending');
        }

        if ($existing) {
            // Unsubscribed or bounced: the person may ask again.
            $existing->update([
                'name' => $data['name'] ?? $existing->name,
                'locale' => $locale,
                'status' => SubscriberStatus::Pending,
                'confirmation_token' => Str::random(64),
                'unsubscribed_at' => null,
                'unsubscribe_reason' => null,
                'unsubscribe_comment' => null,
                'paused_until' => null,
            ]);
        }

        $subscriber = $existing ?? Subscriber::create([
            'email' => $data['email'],
            'name' => $data['name'] ?? null,
            'locale' => $locale,
            'status' => SubscriberStatus::Pending,
            'confirmation_token' => Str::random(64),
        ]);

        $subscriber->tags()->syncWithoutDetaching($topics);
        $this->privacy->requested($subscriber, $request, $this->wording());

        Mail::to($subscriber->email)->locale($locale)->send(new SubscriptionConfirmation($subscriber));

        return view('subscribe.pending');
    }

    public function confirm(string $token): View
    {
        $subscriber = Subscriber::where('confirmation_token', $token)
            ->where('status', SubscriberStatus::Pending)
            ->first();

        // The address was put on the list for good after the link was sent: the link no longer works.
        if (! $subscriber || ! $this->privacy->canComeBack($subscriber->email)) {
            return view('subscribe.invalid-token');
        }

        $subscriber->update([
            'status' => SubscriberStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmation_token' => null,
        ]);

        // Asking again and confirming is the person's own choice: it lifts an earlier "never again".
        $lifted = $this->privacy->lift($subscriber->email);

        if ($lifted !== null) {
            Audit::action('suppression.lifted', $subscriber, ['fingerprint' => substr($lifted->email_hash, 0, 12), 'reason' => $lifted->reason, 'by' => 'double opt-in']);
        }

        return view('subscribe.confirmed', ['subscriber' => $subscriber]);
    }

    /**
     * Show unsubscribe confirmation page.
     */
    public function unsubscribe(Request $request, Subscriber $subscriber): View
    {
        // Store message_send in session to use in confirmUnsubscribe
        if ($request->has('message_send')) {
            $request->session()->put('unsubscribe_message_send', $request->query('message_send'));
        }

        // The categories this person receives: they can leave some and keep the rest. Those of the
        // message that brought them here are ticked, as the likely reason they came.
        $topics = $subscriber->status === SubscriberStatus::Confirmed
            ? Tag::publicTopics()->whereIn('id', $subscriber->tags()->pluck('tags.id'))->values()
            : collect();
        $messageId = $this->messageIdForSend($request->query('message_send'));

        return view('subscribe.unsubscribe-confirm', [
            'subscriber' => $subscriber,
            'topics' => $topics,
            'suggested' => $messageId === null ? [] : DB::table('message_tag')->where('message_id', $messageId)->whereIn('tag_id', $topics->modelKeys())->pluck('tag_id')->all(),
        ]);
    }

    /**
     * Leaves some categories and keeps the rest: the person stays subscribed.
     */
    public function leaveTopics(Request $request, Subscriber $subscriber): View|RedirectResponse
    {
        $data = $request->validate(['topics' => ['nullable', 'array', 'max:50'], 'topics.*' => ['string']]);

        $receives = Tag::publicTopics()->whereIn('id', $subscriber->tags()->pluck('tags.id'));
        $left = $receives->whereIn('id', $data['topics'] ?? [])->values();

        if ($subscriber->status !== SubscriberStatus::Confirmed || $left->isEmpty()) {
            return redirect()->route('unsubscribe', $subscriber)->withErrors(['topics' => __('Choose at least one, or unsubscribe from everything.')]);
        }

        $subscriber->tags()->detach($left->modelKeys());

        return view('subscribe.topics-left', [
            'subscriber' => $subscriber,
            'left' => $left,
            'kept' => $receives->whereNotIn('id', $left->modelKeys())->values(),
        ]);
    }

    /**
     * Handle RFC 8058 one-click unsubscribe (POST to the List-Unsubscribe URL).
     */
    public function oneClickUnsubscribe(Request $request, Subscriber $subscriber): Response
    {
        $this->markUnsubscribed($subscriber, $this->messageIdForSend($request->query('message_send')));

        return response()->noContent();
    }

    /**
     * Unsubscribe endpoint for test sends that always returns success.
     */
    public function testUnsubscribe(): Response
    {
        return response()->noContent();
    }

    /**
     * Confirm and process unsubscribe.
     */
    public function confirmUnsubscribe(Request $request, Subscriber $subscriber): View
    {
        // The message_send comes from the email link (query) or from the confirmation page (session)
        $sessionMessageSendId = $request->session()->pull('unsubscribe_message_send');
        $messageSendId = $request->query('message_send') ?? $sessionMessageSendId;

        $this->markUnsubscribed($subscriber, $this->messageIdForSend($messageSendId));

        return view('subscribe.unsubscribed', ['subscriber' => $subscriber, 'reasons' => Subscriber::unsubscribeReasons()]);
    }

    /**
     * Why the person left, if they care to say. Asked after the fact: leaving never depends on it.
     */
    public function reason(Request $request, Subscriber $subscriber): View
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(Subscriber::unsubscribeReasons()))],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        // Only for someone who has just left: the address of this page is not a secret.
        if ($subscriber->status === SubscriberStatus::Unsubscribed && $subscriber->unsubscribed_at?->gt(now()->subDay())) {
            $subscriber->update(['unsubscribe_reason' => $data['reason'], 'unsubscribe_comment' => $data['comment'] ?? null]);
        }

        return view('subscribe.unsubscribed', ['thanked' => true]);
    }

    /**
     * Message that a send belongs to, for unsubscribe attribution. Ignores malformed ids from links.
     */
    protected function messageIdForSend(mixed $messageSendId): ?string
    {
        if (! is_string($messageSendId) || ! Str::isUuid($messageSendId)) {
            return null;
        }

        return MessageSend::query()->whereKey($messageSendId)->value('message_id');
    }

    /**
     * Mark the subscriber as unsubscribed.
     */
    protected function markUnsubscribed(Subscriber $subscriber, ?string $messageId): void
    {
        if ($subscriber->status !== SubscriberStatus::Unsubscribed) {
            $subscriber->update([
                'status' => SubscriberStatus::Unsubscribed,
                'unsubscribed_at' => now(),
                'unsubscribed_from_message_id' => $messageId,
            ]);
        }
    }
}
