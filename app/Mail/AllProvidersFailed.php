<?php

namespace App\Mail;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Every provider that could take the email was tried, and each one failed.
 */
class AllProvidersFailed extends TransportException
{
    /**
     * @param  array<string, string>  $errors  what each provider answered, by its name
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' | ', array_map(
            fn (string $name, string $error): string => "{$name}: {$error}",
            array_keys($errors),
            $errors,
        )));
    }
}
