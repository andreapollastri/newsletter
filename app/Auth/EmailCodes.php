<?php

namespace App\Auth;

use App\Mail\SignInCode;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Six-digit codes sent by email, as a second factor.
 *
 * A code lives in the session that asked for it — so it only works in that browser — as a keyed hash,
 * for ten minutes and five attempts. Asking for codes and typing wrong ones are both limited per person. `$purpose` keeps the code of a sign-in apart from the one that
 * confirms the mailbox when the codes are switched on.
 */
class EmailCodes
{
    public const int MINUTES = 10;

    public const int ATTEMPTS = 5;

    /** Codes one person may ask for in a quarter of an hour, and wrong codes they may type in an hour. */
    private const int SENDS = 5;

    private const int FAILURES = 10;

    /**
     * False when too many codes were asked for: nothing is sent.
     */
    public function send(User $user, Session $session, string $purpose): bool
    {
        if (! RateLimiter::attempt("email-code-sends:{$user->getKey()}", self::SENDS, fn (): bool => true, 900)) {
            return false;
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        $session->put("email_code.{$purpose}", [
            'user' => $user->getKey(),
            'hash' => $this->hash($code),
            'expires_at' => now()->addMinutes(self::MINUTES)->getTimestamp(),
            'attempts' => 0,
        ]);

        // The mail of the application, not the one newsletters go out with; in the person's language.
        Mail::to($user->email)->locale($user->preferredLocale())->send(new SignInCode($code, self::MINUTES));

        return true;
    }

    /**
     * True once, for the right code: the code is forgotten when it is used, when it expires and after
     * the last attempt.
     */
    public function check(User $user, Session $session, string $purpose, string $code): bool
    {
        $pending = $session->get("email_code.{$purpose}");
        $failures = "email-code-failures:{$user->getKey()}";

        // Guessing is counted per person, not per browser: a new session does not start the count again.
        if (RateLimiter::tooManyAttempts($failures, self::FAILURES)) {
            $session->forget("email_code.{$purpose}");

            return false;
        }

        if (! is_array($pending) || ($pending['user'] ?? null) !== $user->getKey() || ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            $session->forget("email_code.{$purpose}");

            return false;
        }

        if (hash_equals((string) $pending['hash'], $this->hash(preg_replace('/\D/', '', $code) ?? ''))) {
            $session->forget("email_code.{$purpose}");
            RateLimiter::clear($failures);

            return true;
        }

        RateLimiter::hit($failures, 3600);
        $pending['attempts']++;
        $pending['attempts'] >= self::ATTEMPTS ? $session->forget("email_code.{$purpose}") : $session->put("email_code.{$purpose}", $pending);

        return false;
    }

    public function isPending(Session $session, string $purpose): bool
    {
        return is_array($pending = $session->get("email_code.{$purpose}")) && ($pending['expires_at'] ?? 0) >= now()->getTimestamp();
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
