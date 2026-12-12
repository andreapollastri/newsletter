<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * No provider can take an email right now: every one is paused after failures, out of credits or
 * switched off. Nothing was tried, so nothing failed: the email waits.
 */
class NoProviderAvailable extends TransportException
{
    public function __construct(public readonly ?CarbonImmutable $availableAgainAt = null)
    {
        parent::__construct($availableAgainAt === null
            ? 'No mail provider can send right now: every one is paused, out of credits or switched off.'
            : 'No mail provider can send before '.$availableAgainAt->toIso8601String().': every one is paused or out of credits.');
    }
}
