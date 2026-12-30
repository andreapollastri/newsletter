<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Mail\SenderVerification;
use App\Models\SenderIdentity;
use App\Services\MailProviders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The names and addresses messages can be sent from. An address can be used once somebody who reads
 * that mailbox has followed the link sent to it — it does not make the mail server accept it: the
 * domain must still be allowed by the provider (SPF, DKIM).
 */
class SenderIdentityController extends Controller
{
    public function index(Request $request, MailProviders $providers): Response
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        return Inertia::render('senders/index', [
            'senders' => SenderIdentity::query()->withCount('messages')->orderBy('name')->get()->map(fn (SenderIdentity $sender): array => [
                'id' => $sender->id,
                'name' => $sender->name,
                'email' => $sender->email,
                'reply_to' => $sender->reply_to,
                'verified_at' => $sender->verified_at?->toIso8601String(),
                'messages' => $sender->messages_count,
            ]),
            'default' => ['name' => (string) config('mail.from.name'), 'email' => (string) config('mail.from.address')],
            'mailer' => (string) ($providers->newsletterMailer() ?: config('mail.default')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        $sender = SenderIdentity::create($this->validated($request));
        $this->sendVerification($sender);

        return back()->with('success', __('We sent a link to :email: the address can be used once it is opened.', ['email' => $sender->email]));
    }

    public function update(Request $request, SenderIdentity $sender): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        $data = $this->validated($request, $sender);
        $addressChanged = strcasecmp($data['email'], $sender->email) !== 0;

        $sender->update($data + ($addressChanged ? ['verified_at' => null] : []));

        if ($addressChanged) {
            $this->sendVerification($sender);

            return back()->with('success', __('We sent a link to :email: the address can be used once it is opened.', ['email' => $sender->email]));
        }

        return back()->with('success', __('Sender saved.'));
    }

    public function resend(Request $request, SenderIdentity $sender): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        if (! $sender->isVerified()) {
            $this->sendVerification($sender);
        }

        return back()->with('success', __('We sent a link to :email: the address can be used once it is opened.', ['email' => $sender->email]));
    }

    public function destroy(Request $request, SenderIdentity $sender): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        if ($sender->messages()->whereIn('status', ['ready', 'sending', 'paused'])->exists()) {
            return back()->with('error', __('A message waiting to go out uses this sender.'));
        }

        $sender->delete();

        return back()->with('success', __('Sender deleted.'));
    }

    /**
     * The link in the email sent to the address. Public and signed: whoever opens it reads that mailbox.
     */
    public function verify(Request $request, SenderIdentity $sender, string $token): View
    {
        $valid = $request->hasValidSignature() && $sender->verification_token !== null && hash_equals($sender->verification_token, hash('sha256', $token));

        if ($valid) {
            $sender->forceFill(['verified_at' => now(), 'verification_token' => null])->save();
        }

        return view('subscribe.sender-verified', ['verified' => $valid || $sender->isVerified(), 'email' => $sender->email]);
    }

    private function sendVerification(SenderIdentity $sender): void
    {
        $token = Str::random(48);
        $sender->forceFill(['verification_token' => hash('sha256', $token)])->save();

        Mail::to($sender->email)->send(new SenderVerification($sender, $token));
    }

    /**
     * @return array{name: string, email: string, reply_to: ?string}
     */
    private function validated(Request $request, ?SenderIdentity $sender = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n<>"]/'],
            'email' => ['required', 'email', 'max:255', Rule::unique('sender_identities', 'email')->ignore($sender)],
            'reply_to' => ['nullable', 'email', 'max:255'],
        ]);

        return ['name' => trim($data['name']), 'email' => strtolower($data['email']), 'reply_to' => filled($data['reply_to'] ?? null) ? strtolower($data['reply_to']) : null];
    }
}
