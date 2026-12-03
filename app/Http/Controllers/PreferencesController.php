<?php

namespace App\Http\Controllers;

use App\Enums\SubscriberStatus;
use App\Mail\PreferencesLink;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Services\MessageRenderer;
use App\Support\UserLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * What a subscriber can do for themselves, from the links of the emails they receive: choose the
 * topics and the language, take a break, read a message on the web. No account, no password: the
 * links are signed.
 */
class PreferencesController extends Controller
{
    public function show(Request $request, Subscriber $subscriber): View
    {
        if (! $this->signed($request)) {
            return view('subscribe.preferences-link', ['sent' => false]);
        }

        return view('subscribe.preferences', [
            'subscriber' => $subscriber,
            'topics' => Tag::publicTopics(),
            'chosen' => $subscriber->tags()->pluck('tags.id')->all(),
            'action' => url(URL::signedRoute('preferences.update', ['subscriber' => $subscriber->id], absolute: false)),
        ]);
    }

    public function update(Request $request, Subscriber $subscriber): RedirectResponse
    {
        abort_unless($this->signed($request), 403);
        abort_unless($subscriber->status === SubscriberStatus::Confirmed, 403);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'locale' => ['required', Rule::in(UserLocale::ALLOWED)],
            'topics' => ['nullable', 'array', 'max:50'],
            'topics.*' => ['string'],
            'pause' => ['nullable', Rule::in(['keep', '30', '60', '90'])],
        ]);

        $subscriber->update([
            'name' => $data['name'] ?? null,
            'locale' => $data['locale'],
            'paused_until' => match ($data['pause'] ?? null) {
                'keep' => $subscriber->paused_until,
                null => null,
                default => now()->addDays((int) $data['pause']),
            },
        ]);

        // Only the topics people can see are theirs to change; the other tags stay as they are.
        $public = Tag::publicTopics()->modelKeys();
        $subscriber->tags()->detach(array_diff($public, $data['topics'] ?? []));
        $subscriber->tags()->syncWithoutDetaching(array_intersect($public, $data['topics'] ?? []));

        return redirect($subscriber->preferencesUrl().'&lang='.$data['locale'])->with('saved', true);
    }

    /**
     * Sends a new link to the preferences. The answer is the same whether or not the address is on
     * the list, so the page cannot be used to find out who is.
     */
    public function sendLink(Request $request): View
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        $subscriber = Subscriber::query()->where('email', $data['email'])->where('status', SubscriberStatus::Confirmed)->first();

        if ($subscriber !== null) {
            Mail::to($subscriber->email)->locale($subscriber->locale ?? app()->getLocale())->send(new PreferencesLink($subscriber));
        }

        return view('subscribe.preferences-link', ['sent' => true]);
    }

    /**
     * A message as its recipient received it, for who cannot read it in their mail program. Served
     * sandboxed, without the pixel: reading it here is not counted as an open.
     */
    public function message(Request $request, MessageSend $messageSend, MessageRenderer $renderer): Response
    {
        abort_unless($this->signed($request), 403);
        abort_if($messageSend->subscriber === null || $messageSend->message === null || $messageSend->sent_at === null, 404);

        return response($renderer->forBrowser($messageSend->load(['message.template', 'subscriber'])))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox allow-popups allow-popups-to-escape-sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src *")
            ->header('X-Robots-Tag', 'noindex')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** The language switch adds `lang` to a signed address: it is not part of what was signed. */
    private function signed(Request $request): bool
    {
        return $request->hasValidRelativeSignatureWhileIgnoring(['lang']);
    }
}
