<?php

namespace App\Mail;

use App\Models\MailProvider;
use App\Services\MailProviders;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * The transport of the "providers" mailer: hands each email to the first provider that can take
 * it, and to the next one when that fails (see MailProviders for the rules).
 *
 * A provider is tried only after the previous one has failed to take the email, and a refused
 * address stops everything — it is a bounce, not a failure.
 */
class ProviderPoolTransport implements TransportInterface
{
    public function __construct(private readonly MailProviders $providers) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $sending = $this->providers->sending();
        $newsletter = $this->providers->isNewsletter($message);

        // Nothing saved in the settings: everything leaves as before, through the mailer of the environment.
        if ($sending->isEmpty()) {
            return ($this->providers->environmentTransport(mustSend: false, forNewsletters: $newsletter) ?? throw new NoProviderAvailable)->send($message, $envelope);
        }

        $errors = [];

        foreach ($this->providers->candidates($sending) as $provider) {
            if (! $this->providers->reserve($provider)) {
                continue;
            }

            try {
                $sent = $this->providers->transport($provider)->send(clone $message, $envelope === null ? null : clone $envelope)
                    ?? throw new TransportException('The transport did not accept the email.');
            } catch (Throwable $exception) {
                // Whatever went wrong — the server, the key, a setting that makes no sense — the
                // provider did not take the email: its credit goes back and the next one is tried.
                $this->providers->release($provider);

                if ($exception instanceof TransportExceptionInterface && ($rejected = RecipientRejected::detect($exception, $provider->name)) !== null) {
                    throw $rejected;
                }

                $this->providers->failed($provider, $exception);
                $errors[$provider->name] = $exception->getMessage();

                Log::warning('A mail provider failed, trying the next one.', ['provider' => $provider->name, 'driver' => $provider->driver, 'error' => $exception->getMessage()]);

                continue;
            }

            $this->providers->succeeded($provider, $message);

            return $sent;
        }

        return $this->lastResort($message, $envelope, $errors, $newsletter);
    }

    public function __toString(): string
    {
        return 'providers://'.implode(',', $this->providers->sending()->map(fn (MailProvider $provider): string => $provider->driver)->all());
    }

    /**
     * Every saved provider failed or was unavailable: the mailer of the environment, when the
     * settings allow it for newsletters. The application's own emails — a sign-in code, a
     * confirmation — always take it, so that nobody is locked out because the credits ran out.
     *
     * @param  array<string, string>  $errors
     */
    private function lastResort(RawMessage $message, ?Envelope $envelope, array $errors, bool $newsletter): ?SentMessage
    {
        $allowed = ! $newsletter || MailProviders::usesEnvironmentAsLastResort();
        $transport = $allowed ? $this->providers->environmentTransport(forNewsletters: $newsletter) : null;
        $name = (string) MailProviders::environmentMailer($newsletter);

        if ($transport !== null) {
            try {
                return $transport->send($message, $envelope)
                    ?? throw new TransportException('The transport did not accept the email.');
            } catch (TransportExceptionInterface $exception) {
                if (($rejected = RecipientRejected::detect($exception, $name)) !== null) {
                    throw $rejected;
                }

                $errors[$name] = $exception->getMessage();
            }
        }

        throw $errors === [] ? new NoProviderAvailable($this->providers->availableAgainAt()) : new AllProvidersFailed($errors);
    }
}
