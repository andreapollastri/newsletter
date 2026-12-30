# Upgrading from 2.3 to 3.0

Version 3 replaces the admin panel (Filament) with a new interface and adds a great deal, but **your data stays where it is**: same database, same tables, nothing to export and import. This page says what the upgrade does, what changes for you, and what to check afterwards.

## Before

- **PHP 8.4 or newer** (8.6 recommended). Node.js 22+ is needed to build the assets, as before.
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
git fetch --tags && git checkout 3.8.0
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
- **Two-factor authentication.** Authenticator apps keep working with the same secret; the recovery codes are replaced, because 2.x stored them in a form that cannot be carried over. Whoever used codes by email keeps receiving them: a code is sent after the password, as before. (3.0.0 and 3.0.1 dropped the codes and asked those people to set up an authenticator app or a passkey at the next sign-in; 3.0.2 brings the codes back and lifts that request for whoever had not done it yet.)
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
- **Public sign-up is a switch** (since 3.0.2), off on a new installation. An installation that already has subscribers keeps it on, and the Administrators find a notice pointing to **Settings → Sign-up form**: switch it off there if you do not use the sign-up page or a form on your site.
- **The public pages wear the brand kit** (since 3.0.2): sign-up, confirmation, unsubscribe and the preference centre take their colours, font and logo from **Content → Brand kit**.
- **Every email ends with a "Powered by newsletter" mark** (since 3.1.0): a small line under your template, linked to newsletter.web.ap.it. It is added when a message is rendered and cannot be switched off.
- **Environment.** Nothing must change. New, optional: `NEWSLETTER_MAILER`, `NEWSLETTER_API_RATE_LIMIT`, the webhook secrets (`NEWSLETTER_RESEND_WEBHOOK_SECRET`, `NEWSLETTER_POSTMARK_WEBHOOK_TOKEN`, `NEWSLETTER_MAILGUN_WEBHOOK_SIGNING_KEY`, `NEWSLETTER_SES_TOPIC_ARN`) `SSO_OIDC_*` for a single sign-on provider set from the environment, and `NEWSLETTER_WEBHOOKS_*` for the webhook steps of automations.

## Afterwards, check

1. Sign in. If you used codes by email, a code is still sent to you after the password.
2. **Settings** — the organisation's name, postal address (anti-spam laws ask for it in every message) and time zone; whether **Public sign-up** is as you want it.
3. **Messages** — a scheduled message shows the time you expect.
4. Send yourself a test of a draft.
5. The queue worker and the scheduler's cron entry are running (`php artisan newsletter:rate-limits`, **Updates** page).
6. Optional: point your mail provider's webhook to the application (see *Delivery Events* in the README).

## Going back

The updater keeps the database backup taken before the upgrade in `storage/app/updates/backups`. To return to 2.3.1: restore that backup, check out `2.3.1`, `composer install`, `npm ci && npm run build`. Anything written after the upgrade is lost: decide quickly.

## From 3.7.x to 3.8.0

Nothing to do: no migrations. PHP 8.4 and 8.5 keep working; PHP 8.6 is now supported. `composer install` brings the packages. Restart the queue workers after the update, as after every update (`php artisan queue:restart`; the updater does it).

If a Cipi deploy already went live without `public/build/manifest.json` (login and other pages return 500), run `php artisan newsletter:assets` in the current release, or deploy this release again: `composer install` now builds a missing interface.

## From 3.0.0 or 3.0.1 to 3.0.2

Nothing to do: the update migrates by itself. What you will notice:

- People who used **codes by email** in version 2, and had been asked to set up an authenticator app or a passkey, are no longer held on their security page: a code is sent to them after the password, as before. Whoever set up an app or a passkey in the meantime keeps it.
- **Public sign-up** stays on if the installation has subscribers (see above); the Administrators get a notice.
- The **public pages** take the look of the brand kit.
- **Last access** on the Users page starts to fill in as people use the application.

## From 3.2.x to 3.3.0

Nothing to do: the update migrates by itself (two migrations, both additive) and `composer install` brings the mail drivers. Nothing changes in how emails leave until you add a provider in **Administration → Mail providers**: with none, everything goes through the mailer of `.env` as before. What you will notice:

- **Mail providers** is a new page of the Administrators. The mailer of `.env` can stay behind the providers as the last resort (a switch on that page), and the emails of the application — password reset, codes, notices — keep going through `.env` unless you say otherwise.
- **The bounce mailbox of `.env`** (`NEWSLETTER_IMAP_*`) keeps working with the same values and needs nothing installed any more: `webklex/laravel-imap` can be removed if you had added it. It now reads only bounces and complaints, only the messages that arrived since the previous read, and — the first time — only those of the last week. `NEWSLETTER_IMAP_ENCRYPTION=tls` still means TLS from the start (port 993); `starttls` is there for port 143. A self-signed certificate needs `NEWSLETTER_IMAP_VALIDATE_CERT=false`.
- **Webhooks of the providers** set up in `.env` (`/webhooks/mail/{provider}`) answer as before. A provider added on the page gets an address of its own, with its secret in it.
- **Queue workers**: restart them after the update, as after every update (`php artisan queue:restart`; the updater does it). From then on they pick up what is changed in **Mail providers** within half a minute, without a restart.
- **A send held back by a sending limit is no longer given up.** In 3.2 a send that went back to the queue three times was dropped and stayed pending, because the pass that should have queued it again went to a queue no worker listened to. Sends left pending that way leave by themselves with the first pass after the update — if a message stayed in *Sending* for that reason and should no longer go out, pause it before updating. Now a send goes back as many times as it takes; only real failures are counted, three at most. Each send has one job at a time, so `newsletter:process-pending` queues again what has no job once an hour — at once when emails were waiting for a provider — and `newsletter:process-pending --force` does it for everything, now.
- **Automations** already there are unchanged. *Somebody stops opening the emails* and *take off the list* are new and do nothing until you build an automation with them; read what they say about tracking before switching one on.
- **Suppression list → Coming back** starts with the behaviour of 3.2: whoever is on the list — erased, complained, added by hand — comes off it by signing up again and confirming. On that page you can now leave some reasons out; for those nothing is sent and only you can remove the address.

## From 3.1.x to 3.2.0

Nothing to do: no migrations. What you will notice:

- **The sign-in page** has a new layout, the one every product of the family shares.
- **A passkey counts as a second factor** after the password, beside the authenticator app and codes by email.
- **The provider in `.env`** can map its roles too: `SSO_OIDC_ROLE_CLAIM`, `SSO_OIDC_ROLE_MAP` and `SSO_OIDC_SYNC_ROLES`.
- **Audit log**: `AUDIT_MASK_IP` shortens the addresses it keeps; `AUDIT_RETENTION_DAYS` says how long entries stay.

## From 3.0.x to 3.1.0

Nothing to do: the update migrates by itself (two migrations, both additive). What you will notice:

- **Every email carries the "Powered by newsletter" mark** from the first message sent after the update: a small line on a white plate below your template, and one more line in the plain-text part. Your templates are not touched — the mark is added when the message is rendered — and previews show it, so send yourself a test of a draft to see how it sits under your footer.
- **Public tags** keep working as before and show the name of the tag until you write their names for the public (**Audience → Tags**, one per language). The unsubscribe page now offers people who chose categories to leave only some of them; unsubscribing from everything stays one button away, and the one-click unsubscribe of mail programs still means everything.
- **`?lang=` on the public pages** wins over the language of a signed-in account. If you were checking the sign-up page while signed in and always saw your own language, that was the bug.
- **Automations** already there are unchanged; each gets an incoming address and a signing secret, used only if you choose the event start or add a webhook step. A queue worker must be running for webhook calls, as for sending.
- Events received and the log of webhook calls are removed after 90 days by the nightly `newsletter:prune-personal-data` (`NEWSLETTER_WEBHOOKS_KEEP_DAYS`).
