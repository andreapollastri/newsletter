<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class InvitationController extends Controller
{
    public function show(Request $request, User $user, string $token): Response
    {
        $this->ensureValid($user, $token);

        return Inertia::render('auth/accept-invitation', [
            'name' => $user->name,
            'email' => $user->email,
            'action' => $request->fullUrl(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function accept(Request $request, User $user, string $token): RedirectResponse
    {
        $this->ensureValid($user, $token);

        $data = $request->validate([
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $user->forceFill([
            'password' => $data['password'],
            'invitation_token' => null,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        Audit::access('auth.invitation-accepted', $user);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }

    private function ensureValid(User $user, string $token): void
    {
        abort_unless(
            $user->invitation_token !== null
                && ! $user->isSuspended()
                && hash_equals($user->invitation_token, hash('sha256', $token)),
            403,
            __('This invitation is no longer valid. Ask an administrator for a new one.'),
        );
    }
}
