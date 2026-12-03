# Upgrading from 2.3 to 3.0

Version 3 replaces the admin panel (Filament) with a new interface and adds a great deal, but **your data stays where it is**: same database, same tables, nothing to export and import. This page says what the upgrade does, what changes for you, and what to check afterwards.

## Before

- **PHP 8.4 or newer** (8.5 recommended). Node.js 22+ is needed to build the assets, as before.
- Be on **2.3.1**. Older versions upgrade to 2.3.1 first.
- See what will be touched, without changing anything:

```bash
php artisan newsletter:upgrade --check
```

## How it happens

An installation with automatic updates on the *Stable* channel upgrades **by itself** the night after the release (3.0.1 is the first one that installs: 3.0.0 was tagged with a `VERSION` file the updater refuses): the updater of 2.3 backs up the database, installs the new build, runs `composer install`, builds the assets and migrates. If any step fails it restores the backup and the previous build, and tells the Administrators.

By hand, it is the usual sequence:

```bash
php artisan down
git fetch --tags && git checkout 3.0.1
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan storage:link   # once, if it is not there yet
php artisan optimize
php artisan up
```

Everything the upgrade needs is in `php artisan migrate`: there is no separate command to remember.

## What the migration does

- **Dates become UTC.** Version 2 wrote every date as Europe/Rome wall-clock time. They are converted to UTC, and the organisation's time zone is set to Europe/Rome, so every date reads exactly as before. A message scheduled for a future time leaves at the same instant.
  - *The one ambiguous hour:* on the last Sunday of October, 02:00–02:59 happens twice in Rome, and version 2 did not record which one. Those rows are read as the first occurrence (summer time): at most one hour of error, only for rows written in that hour of that night.
  - On MySQL and MariaDB the conversion measures the server's session time zone first, and does the right thing whether the server runs in UTC, in Europe/Rome or elsewhere.
- **Roles become permissions.** Editor, Manager and Administrator keep exactly what they could do; an *Analyst* role (read-only, with reports) is added. Custom roles can be made from the permission matrix.
- **Two-factor authentication.** Authenticator apps keep working with the same secret and the same recovery codes. Codes by email no longer exist: whoever used them sets up an authenticator app or a passkey at the next sign-in.
- **Sending queue.** Version 2 sent on a queue named `newsletters`; version 3 uses Laravel's default queue. An upgraded installation keeps sending on `newsletters` until a worker is seen on the default queue, then moves there and tells the Administrators. `start-worker.sh` listens on both, so most installations need to do nothing.
- **History and consent.** Templates and draft messages get version 1 of their history. People already confirmed get a consent record marked as *proof not captured* (version 2 did not keep it).
- **The old panel is removed entirely**: its import/export history tables and the files it exported, its second-factor columns, its notification format.

Administrators find a summary under **Settings → What changed in version 3**.

## What changes for you

- **The interface is new** and lives at the same address. Pages have new addresses: bookmarks to single pages of the old panel may need to be saved again.
- **Opens and clicks are counted differently.** `opens_count` and `clicks_count` on a send are now totals (every open, every click); the reports show *people who opened* and *people who clicked* next to them, and tell machine opens apart. Numbers of old messages stay as they were recorded.
- **REST API.** The addresses of version 2 (`/api/tags`, `/api/subscribers`…) answer as before, with a `Deprecation: true` header. New things are under `/api/v1` only. Errors under `/api/v1` are problem details (`application/problem+json`). When writing a message, `status` is accepted only as `draft` or `ready` — what the documentation always said; other values used to be stored as they came.
- **Exports ask for the password again**, and are written to the audit log.
- **Pictures** uploaded with version 2 are in **Content → Media**.
- **Environment.** Nothing must change. New, optional: `NEWSLETTER_MAILER`, `NEWSLETTER_API_RATE_LIMIT`, the webhook secrets (`NEWSLETTER_RESEND_WEBHOOK_SECRET`, `NEWSLETTER_POSTMARK_WEBHOOK_TOKEN`, `NEWSLETTER_MAILGUN_WEBHOOK_SIGNING_KEY`, `NEWSLETTER_SES_TOPIC_ARN`) and `SSO_OIDC_*` for a single sign-on provider set from the environment.

## Afterwards, check

1. Sign in. If you used codes by email, set up an authenticator app or a passkey.
2. **Settings** — the organisation's name, postal address (anti-spam laws ask for it in every message) and time zone.
3. **Messages** — a scheduled message shows the time you expect.
4. Send yourself a test of a draft.
5. The queue worker and the scheduler's cron entry are running (`php artisan newsletter:rate-limits`, **Updates** page).
6. Optional: point your mail provider's webhook to the application (see *Delivery Events* in the README).

## Going back

The updater keeps the database backup taken before the upgrade in `storage/app/updates/backups`. To return to 2.3.1: restore that backup, check out `2.3.1`, `composer install`, `npm ci && npm run build`. Anything written after the upgrade is lost: decide quickly.
