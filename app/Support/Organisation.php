<?php

namespace App\Support;

/**
 * Who sends the newsletter: shown on the public pages and available as merge tags.
 */
final class Organisation
{
    public static function name(): string
    {
        return (string) (Settings::get('organisation.name') ?: config('app.name'));
    }

    /** Postal address, on one line. Anti-spam laws ask for it in every marketing email. */
    public static function address(): string
    {
        return trim((string) Settings::get('organisation.address', ''));
    }

    public static function privacyUrl(): ?string
    {
        $url = trim((string) Settings::get('organisation.privacy_url', ''));

        return preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /** Whom to write to about personal data. */
    public static function privacyContact(): string
    {
        return trim((string) Settings::get('organisation.privacy_contact', ''));
    }
}
