# Newsletter v3 — implementation plan

> Working document for the `v3` branch. It is removed before `v3` is merged into `main`
> (its content moves to the README, the CHANGELOG and the website).
>
> **How to use it.** Every working session starts here: read sections 2–4, pick the first milestone in
> section 11 that still has unchecked boxes, tick them as they land, and record anything that changes a
> decision in section 12. Do not start a milestone before the previous one is green.

| | |
| :--- | :--- |
| Baseline | `main` @ `154f4e4` — release 2.3.1 (Laravel 13, Filament 5, Livewire 4) |
| Target | 3.0.0 — same domain, new interface, new auth, new capabilities |
| Decided with the owner | 3 December 2026 (section 2; answers logged in section 12) |
| Delivery | commits per milestone on `v3`, one draft pull request to `main` |

---

## 1. Goal

Turn Newsletter into a complete, self-hosted email marketing platform with a minimal, professional
interface built on [shadcn/ui](https://ui.shadcn.com/), first-class REST API and MCP, full tracking,
useful downloadable reports, GDPR tooling, six languages, time zones, granular permissions, SSO,
passkeys, 2FA and an audit log — **without losing a single row of an existing 2.3 installation**.

Not in 3.0: multi-tenancy (workspaces), SMS/push channels, a hosted SaaS mode, SAML.

---

## 2. Decisions

### Confirmed by the owner

| Topic | Decision |
| :--- | :--- |
| Interface | **Inertia + React + TypeScript + shadcn/ui.** Filament is removed completely (and Livewire with it). |
| Advanced features in 3.0 | Segments and custom fields · Automations · A/B tests · Block editor · A professional editor for templates |
| Data | If the database structure changes, existing data is **migrated**, never dropped (section 6). |
| Import / export | Safe, usable import and export of the main entities (section 7.13). |
| Sending | Scheduler + jobs on **Laravel's default queue** (no dedicated queue), through Laravel's mailer (`smtp`, `resend`, `ses`, …). |
| Languages | Italian, English, French, German, Spanish, Portuguese — interface, public pages, system emails. |
| Git | Branch `v3`, incremental commits per milestone, draft pull request to `main`. |
| Time zones | Timestamps are **stored in UTC** — existing ones are converted (section 6) — and shown to each user in their own zone (7.5). |
| Template editor | The "professional editor" is the template studio of 7.8 (code, live preview, lint, versions), next to the block editor. |
| Release path | **Straight to 3.0**, no intermediate 2.4 release, on condition that existing data and existing templates are migrated and keep working. |
| Draft versions | Campaign messages are **versioned while they are drafts** (7.7). |

### Taken as defaults (change them in section 12 if they are wrong)

| Topic | Default | Why |
| :--- | :--- | :--- |
| Tenancy | Single organisation, many users | "Multi-user with roles and permissions"; same shape as Boogle, Hackly, Checkin |
| SSO protocol | Generic **OpenID Connect** with discovery | Checkin is a standard OIDC provider (code + PKCE, JWKS, UserInfo), and so are Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID: one client covers all of them |
| Local sign-in | Laravel **Fortify**: password, TOTP 2FA with recovery codes, passkeys | Same building blocks as Checkin (`Features::twoFactorAuthentication`, `Features::passkeys`) |
| Permissions | `spatie/laravel-permission`, custom roles, the three 2.x roles kept as system roles | Preferred dependency set; 2.x behaviour stays identical for existing users |
| API tokens | Sanctum stays; token abilities become granular scopes | No breaking change for existing tokens (`api`, `mcp` keep working) |
| MCP sign-in | Sanctum token (as today) **and** OAuth 2.1 through Passport, opt-in | OAuth is what remote MCP clients expect; opt-in because it needs keys |
| Tests | PHPUnit stays | Repository convention (`CLAUDE.md`) |
| PHP floor | `^8.3` stays | Existing installations; raise only if a dependency forces it — stop and ask first |

---

## 3. Constraints that shape everything

1. **The 2.3 updater installs 3.0 by itself.** On the *Stable* channel with automatic updates on (the
   default), an installation moves to the newest `X.Y.Z` tag the night it is published. The 2.3 updater
   does exactly this and nothing else: database backup → `composer install --no-dev` → `npm ci && npm run build`
   → `php artisan migrate --force` → cache rebuild → `queue:restart` → `php artisan about` (boot check);
   on failure it restores code and database. Therefore:
   - every schema change **and every data backfill** runs inside `php artisan migrate`;
   - 3.0 boots and works with a 2.3 `.env`: **no new required variable, no manual command** (no
     `passport:keys`, no `storage:link`, no seeder);
   - `npm run build` must succeed with Node 22 and the memory of a small VPS (check the build's peak memory);
   - **the upgrade fails closed.** No intermediate release asks for confirmation, so 3.0 protects itself:
     the PHP extensions it needs are declared in `composer.json` (a missing one stops the update at
     `composer install`, before anything changes), and the first v3 migration is a **preflight** that checks
     the database engine and version, free disk space for the conversion and the state left by earlier
     runs — and throws with a readable reason. Either way the 2.3 updater restores code and database and
     shows the reason on its Updates page;
   - **sending must not stop.** Workers of existing installations listen on the `newsletters` queue
     (`start-worker.sh`); whether they also listen on the default one is unknown. See 7.9: an upgraded
     installation keeps the legacy queue until a probe proves a worker consumes the default queue;
   - after the upgrade Administrators get a one-time *What changed in 3.0* notice: roles mapped, who must
     set up a second factor, the result of the time-zone conversion, the queue in use, what to review.
2. **Pre-release tags are safe, `main` is not.** The updater only recognises `^v?\d+\.\d+(\.\d+)?$`, so
   `3.0.0-beta.1` is ignored by every installation. The *Beta* channel follows the head of `main`:
   **nothing of v3 is merged into `main` until 3.0.0 is ready.**
3. **Storage time zone.** `config/app.php` hard-codes `'timezone' => 'Europe/Rome'`, so every timestamp
   in every existing database — wherever the server is — is Rome wall-clock time. 3.0 stores UTC, so the
   first v3 migration after the preflight converts them (section 6, *Time-zone conversion*). It is the
   riskiest step of the upgrade and has its own test matrix.
4. **Repository rules** (`CLAUDE.md`): PHPUnit, Pint (`vendor/bin/pint --dirty --format agent`), every
   change tested, no test removed without approval, dependencies changed only with approval. Section 10
   lists the Filament-coupled tests that must be rewritten and section 4 the dependency changes: both need
   the owner's explicit OK in the pull request.
5. **Environment.** `composer install` and `npm install` must work in the working session. If package
   installs are refused, stop: nothing in this plan can be verified without them.

---

## 4. Stack

Versions are resolved by Composer/npm at install time; the list says *what*, not *which number*. Anything
marked *verify* must be checked against Laravel 13 / React 19 before it is adopted, and replaced by the
fallback if it does not fit.

**Remove:** `filament/filament` (and Livewire), `darkaonline/l5-swagger`, `public/js/filament`,
`public/css/filament`, `public/fonts/filament`, `app/Filament`, `resources/views/filament`,
`app/Providers/Filament`, the `filament:upgrade` Composer script.

**Keep:** `laravel/framework` 13, `laravel/sanctum`, `laravel/mcp`, `spatie/laravel-backup`,
`league/flysystem-aws-s3-v3`, `andreapollastri/boogle-client`, the self-updater (`app/Updates`),
Tailwind 4, Vite.

**Add — PHP**

| Package | Purpose |
| :--- | :--- |
| `inertiajs/inertia-laravel` (v3) | Server side of the interface |
| `laravel/fortify` | Sign-in, password reset, TOTP, passkeys |
| `laravel/wayfinder` | Typed routes for the React side |
| `laravel/socialite` + `firebase/php-jwt` | OIDC client: redirect/callback plumbing and ID token validation |
| `laravel/passport` | OAuth 2.1 server for MCP only, opt-in |
| `spatie/laravel-permission` | Roles and permissions |
| `spatie/laravel-activitylog` | Store of the audit log |
| `spatie/simple-excel` (OpenSpout) | Streaming CSV/XLSX import and export |
| `dompdf/dompdf` *(verify)* | PDF reports without a headless browser on the server |
| `dedoc/scramble` *(verify; fallback: keep l5-swagger)* | OpenAPI 3.1 generated from the code |
| `matomo/device-detector` *(verify)* | Email client / device from the user agent |

**Add — JavaScript**

| Package | Purpose |
| :--- | :--- |
| `react` 19, `@inertiajs/react` 3, `typescript` | Interface |
| shadcn/ui (Radix/Base UI primitives, `lucide-react`, `sonner`, `cmdk`) | Components, copied into `resources/js/components/ui` |
| `recharts` (shadcn charts) | Charts |
| `@tanstack/react-table` | Data tables (server-side pagination, sorting, filters) |
| `@laravel/passkeys` | WebAuthn ceremonies |
| `i18next` + `react-i18next` | Translations on the React side |
| `grapesjs` + `grapesjs-mjml` + `mjml-browser` *(verify in a spike, 7.8)* | Block editor |
| `@uiw/react-codemirror` (CodeMirror 6) | Code editor of the template studio |
| `@xyflow/react` | Automation flow builder |
| `@tiptap/react` | Simple rich-text body (today's Filament `RichEditor`) |
| `vitest`, `@testing-library/react`, `playwright` | Front-end tests; screenshots and recordings for the website |

The starting point for layout, auth and settings pages is the official Laravel React starter kit
(Inertia 3, React 19, Tailwind 4, shadcn/ui, Fortify): generate it in a scratch directory and port its
files, do not hand-write what it already provides.

---

## 5. Code layout

```
app/
  Actions/            one class per use case (SendMessage, ImportSubscribers, EraseSubscriber, …)
  Http/Controllers/   Web (Inertia) · Api/V1 · Public (subscribe, tracking, preferences) · Webhooks
  Http/Requests/      one form request per write
  Http/Resources/     API resources (v1)
  Models/  Policies/  Enums/  Jobs/  Mail/  Mcp/  Services/  Support/  Updates/     (existing, extended)
  Sso/                OIDC provider, discovery, ID token validation, provisioning
  Audit/              access-event subscriber, activity describers
  Reports/            report builders + CSV/XLSX/PDF writers
  Transfers/          importers, exporters, bundle manifest
  Automations/        triggers, step handlers, runner
resources/js/
  components/ui/      shadcn components        components/   app components (data-table, charts, editors)
  layouts/            app (sidebar), auth, settings, public
  pages/              one directory per area (section 8)
  lib/  hooks/  types/  i18n/
lang/{it,en,fr,de,es,pt}.json      single source for PHP and React
docs/                 the website (Netlify publishes this directory as is)
```

New base folders under `app/` (`Actions`, `Sso`, `Audit`, `Reports`, `Transfers`, `Automations`) need the
owner's OK (repository rule).

---

## 6. Database: changes and data migration

### Rules

- **Additive only in 3.0.** New tables and nullable/defaulted columns. Nothing is renamed or dropped;
  legacy columns and tables that are fully replaced are dropped in 3.1, one release later. The single
  in-place rewrite is the time-zone conversion below.
- **Existing templates and messages render exactly as before.** `html_content` is not touched; existing
  templates open in the template studio as HTML and are never converted to blocks; existing messages stay
  in the simple editor. A golden test renders every template and message of the fixture with
  `NewsletterHtml::compose()` before and after the upgrade and compares the output byte for byte;
  `{{body}}`, `{{name}}`, `{{email}}` and `{{unsubscribe_url}}` keep their exact behaviour.
- **Backfills live in migrations**, written with the query builder (never models), chunked, idempotent
  (safe to run twice), and working on SQLite, MySQL and PostgreSQL.
- **Heavy backfills** (anything proportional to opens/clicks) do not block `migrate`: the migration
  dispatches a chunked, resumable job on the default queue and records progress in `settings`; until it
  finishes, reports compute those values live.
- **Proof.** `tests/Feature/Upgrade/UpgradeFrom23Test` loads a fixture of the 2.3.1 schema with
  representative rows (`tests/Fixtures/schema-2.3.1.sql`, generated once from `main`), runs `migrate`,
  and asserts: row counts per table unchanged, every user keeps equivalent permissions, 2FA secrets still
  verify, message statuses and schedules unchanged, and `NewsletterReportingService` returns the same
  numbers before and after. A second test upgrades a database produced by `newsletter:seed-data` on 2.3.1.
- `newsletter:upgrade --check` (new command, optional for the operator): read-only preflight that reports
  what the upgrade will touch and warns about anything that needs attention (see the 2FA row below).

### Time-zone conversion (the one in-place rewrite)

2.x wrote every date-time as Rome wall-clock time (constraint 3). The first v3 migration after the
preflight converts every date-time column of every table to UTC; every later migration and all v3 code
write UTC.

- **Columns** are discovered from the live schema, not from a hand-written list, so none is missed
  (application tables, `personal_access_tokens`, `notifications`, `failed_jobs`, `password_reset_tokens`, …).
  Unix-time columns (`jobs`, `cache`, `sessions`) are already absolute and are left alone.
- **Method:** set-based updates per column and per daylight-saving period (−1 h or −2 h), the periods
  taken from PHP's time-zone database — never one query per row.
- **Engines.** SQLite and PostgreSQL hold the text the application wrote: shift it. MySQL/MariaDB
  `TIMESTAMP` columns (all of ours are) hold an instant computed from the *server's session zone*, so the
  migration measures that zone first: server in UTC → shift; server in Europe/Rome → the stored instants
  are already right and only the connection setting changes; any other zone → row-by-row conversion in
  PHP through two connections. **Each case is a test.**
- **The repeated hour.** On the last Sunday of October, 02:00–02:59 happens twice in Rome and 2.x did not
  record which one. Those rows are read as the first occurrence (summer time): at most one hour of error,
  only for rows written in that hour of that night. Stated in the upgrade notes.
- **Safety.** The 2.3 updater migrates in maintenance mode (web requests refused, queue workers idle);
  progress is recorded per table, so an interrupted run resumes and never converts twice; a final sweep
  fixes rows written during the migration by a job that was already running (an event time in the future
  is the tell); on any error the migration throws and the updater restores the backup.
- **Proof.** With fixture rows on both sides of both DST changes, every instant is identical before and
  after, and a message scheduled for a future time is dispatched at the same instant.

### Map

| Area | 2.3.1 | 3.0 | Data migration |
| :--- | :--- | :--- | :--- |
| Every date-time column | Rome wall-clock time | UTC | Converted in place, see *Time-zone conversion* |
| Roles | `users.role` (`editor`/`manager`/`administrator`) | Spatie tables; system roles *Editor*, *Manager*, *Administrator*, new *Analyst* | Create permissions and system roles; assign each user the role named by `users.role`. `users.role` stays (unused) until 3.1 |
| 2FA (TOTP) | Filament: `app_authentication_secret`, `app_authentication_recovery_codes` | Fortify: `two_factor_secret`, `two_factor_recovery_codes`, `two_factor_confirmed_at` | Re-encrypt the secret in Fortify's format so the same authenticator app keeps working. Recovery codes: convert if readable, otherwise clear them and ask for new ones at next sign-in. A secret that cannot be decrypted leaves 2FA off and sets `two_factor_setup_required`. **Verify both formats in code before writing this migration** |
| 2FA (email codes) | `has_email_authentication` | no equivalent in Fortify | Set `two_factor_setup_required`: at next sign-in the user must add TOTP or a passkey before going on (no silent downgrade) |
| Users | — | `timezone`, `two_factor_setup_required`, `last_login_at`, `suspended_at`, `invited_at` | `timezone` empty = organisation zone, which is seeded as `Europe/Rome` on upgraded installations |
| Subscribers | `email`, `name`, `status`, tokens, dates | + `locale`, `timezone`, `source`, `do_not_track`, `unsubscribe_reason`, `unsubscribe_source`, `last_engaged_at` | `source = 'legacy'`; `last_engaged_at` by the queued backfill |
| Consent | — | `consents` (what, when, how, proof) | One row per confirmed subscriber: `granted_at = confirmed_at`, `source = 'legacy'`, proof empty and flagged as *pre-3.0, not captured* — it never invents evidence |
| Subscription history | dates on `subscribers` | `subscription_events` (subscribed, confirmed, unsubscribed, bounced, complained, erased) | Rebuilt from `created_at`, `confirmed_at`, `unsubscribed_at`, `bounces` |
| Custom fields | — | `custom_fields`, `subscriber_field_values` | none |
| Segments | tags include/exclude on messages | `segments` (rule tree) + `messages.segment_id`; tag targeting stays | none |
| Suppression | — | `suppressions` (hashed email, reason) | None: unsubscribed and bounced subscribers keep their rows and their status already blocks them. The list starts empty and fills from erasures and complaints |
| Messages | subject, body, status, schedule | + `preheader`, `from_name`, `from_email`, `reply_to`, `editor` (`simple`/`blocks`/`html`), `design` (json), `mjml`, `text_content`, `timezone`, `created_by`, `settings` (json); statuses + `paused`, `cancelled` | `editor = 'simple'`, `timezone = 'Europe/Rome'`, sender left null (= mailer default, as today) |
| A/B tests | — | `message_variants`, `message_sends.variant_id` | none |
| Templates | `name`, `html_content`, `placeholders` | + `editor`, `design`, `mjml`, `description`, `category`, `thumbnail_path` | `editor = 'html'`; `html_content` and `placeholders` untouched |
| Versions | — | `content_versions` (one mechanism for templates and draft messages: number, name, snapshot, author, time) | Version 1 = current content for every template and for every message still in draft. Sent messages get none: their row is the record |
| Sends | `sent_at`, `failed_at`, counters | + `provider_message_id`, `delivered_at`, `first_opened_at`, `first_clicked_at`, `automation_run_id` | `first_*` by the queued backfill |
| Opens / clicks | one row per send (opens) and per send+URL (clicks) | same rows + `hits`, `last_at`, `client`, `device`, `os`, `country`, `is_machine`; `message_links` | `hits = 1`; `message_links` from distinct clicked URLs per message |
| Bounces | `type`, `raw_message` | + `code`, `source` (`imap`/`webhook`), `provider`; `delivery_events` for delivered/deferred/complained | none |
| API tokens | abilities `api`, `mcp` | granular scopes | None: `api` is read as "all API scopes", `mcp` as "MCP" |
| Queue | jobs on `newsletters` | default queue | `settings.newsletter_queue = 'newsletters'` on upgraded installations (new ones: empty = default). Nothing is moved; the switch to the default queue happens when the probe of 7.9 succeeds. `start-worker.sh` listens on both |
| Filament import/export history | `imports`, `exports`, `failed_import_rows` | `data_transfers` | Not migrated (job history only); tables left in place until 3.1 |
| Notifications | Filament database notifications | Laravel database notifications in the new bell menu | Rendered from the same `title`/`body` keys |
| Runtime settings | env/config only | `settings` (key, json) | Seeded from the current config so behaviour is identical after the upgrade |
| New, empty | — | `passkeys`, `sso_providers`, `sso_identities`, `activity_log`, `automations`, `automation_steps`, `automation_runs`, `webhooks`, `webhook_deliveries`, `report_schedules`, `saved_blocks`, `media` | none |

---

## 7. Features

### 7.1 Sign-in and account security
- Fortify: password sign-in with throttling, password reset, password confirmation for sensitive actions.
- **2FA (TOTP)** with confirmation and recovery codes; **passkeys** (WebAuthn) for passwordless sign-in and
  as a second factor; several passkeys per user, named, with last-used date.
- Policy (Settings → Security): require a second factor for everyone or per role; password rules (the
  existing ones stay); session lifetime.
- Sessions: list and revoke own sessions (works with the `database` session driver, hidden otherwise).
- Users are **invited** by email (signed link, expiry) instead of receiving a password typed by an admin;
  accounts can be suspended.
- `newsletter:make-user` replaces `make:filament-user`; the first account is still an Administrator.

### 7.2 Single sign-on (OpenID Connect)
- Any number of providers, managed in Settings → Single sign-on (permission `sso.manage`), client secret
  encrypted at rest. Presets that only pre-fill issuer, scopes and claims: **Microsoft Entra ID, Google,
  Okta, Keycloak, Authentik, Pocket ID, Checkin**, plus *Custom OIDC* (issuer URL → discovery).
- Authorization Code + **PKCE (S256)**, `state` and `nonce`; ID token validated against the provider's
  JWKS (`iss`, `aud`, `exp`, `nonce`, signature; keys cached, refreshed on unknown `kid`).
- Provisioning per provider: link by verified email only (`email_verified`), create users just-in-time
  (on/off), allowed email domains, default role, optional mapping *claim value → role* (e.g. groups).
- Options: "SSO only" (password sign-in hidden, with a break-glass Administrator), whether a sign-in from
  this provider still asks for the local second factor, RP-initiated logout.
- Callback: `/auth/sso/{provider}/callback`. Env-based configuration of one provider is supported for
  installations that prefer files to the interface.
- Tested against a fake provider (discovery, JWKS, token endpoint) and manually against Checkin.

### 7.3 Roles and permissions
- Permissions are `area.action`: `dashboard.view` · `subscribers.{view,create,update,delete,import,export,erase}`
  · `tags.manage` · `fields.manage` · `segments.{view,manage}` · `campaigns.{view,create,update,delete}`
  · `messages.{view,view-sent,create,update,delete,send}` · `templates.{view,manage}`
  · `automations.{view,manage,activate}` · `reports.{view,export}` · `suppression.manage` · `gdpr.manage`
  · `users.manage` · `roles.manage` · `tokens.{own,all}` · `webhooks.manage` · `sso.manage`
  · `settings.manage` · `audit.{view,export}` · `updates.manage` · `data.backup`.
- System roles reproduce the 2.x matrix exactly (the README table becomes a test): *Editor* (draft
  messages in existing campaigns, own campaigns), *Manager*, *Administrator* (everything, cannot be
  deleted, at least one must exist); new *Analyst* (read-only + reports). Custom roles from a
  permission-matrix page.
- Policies check permissions; the interface receives the current user's abilities as Inertia shared data
  and hides what is not allowed. The API and MCP enforce the same policies **and** the token's scopes.

### 7.4 Audit log
- **Access:** sign-in, failed sign-in, lockout, sign-out, password reset, 2FA and passkey changes, SSO
  sign-in, invitation, suspension, token created/revoked.
- **Actions:** create/update/delete of every main entity with a field diff (secrets and email bodies
  excluded), send/schedule/cancel, import/export (who, filters, rows, file hash), GDPR erasure and data
  export, role and permission changes, settings and SSO changes, updates, every MCP tool call and every
  API write (actor = token owner, token name recorded).
- Each entry: actor, event, subject, IP, user agent, time. Page for `audit.view`: filters (person, event,
  entity, period, IP), detail drawer with the diff, CSV export (`audit.export`). Retention configurable
  (default 12 months), pruned by the scheduler. Entries are append-only from the interface.

### 7.5 Languages and time zones
- `lang/*.json` stays the single source; the React side loads the same files (i18next). A test fails when
  a key is missing in any of the six languages. Public pages and system emails follow the subscriber's
  `locale`, the interface follows the user's.
- **Storage is UTC.** `'timezone' => 'UTC'`, deliberately not configurable (a storage zone that can be
  changed is how data gets corrupted); MySQL/MariaDB connections set `'timezone' => '+00:00'`. Existing
  data is converted once (section 6).
- **Display is per person.** An organisation zone in Settings (seeded as `Europe/Rome` on upgraded
  installations, so everything reads as before; chosen during setup on new ones) and an optional zone per
  user: *same as the organisation*, *same as my browser*, or a named zone. The server always sends
  ISO-8601 UTC; the interface formats with `Intl` in the viewer's zone and names the zone wherever a time
  could be misread (schedules, reports, audit log), with UTC in the tooltip.
- **Scheduling** shows and accepts a zone — the viewer's by default, any zone selectable — and states the
  equivalent in the organisation's zone. `messages.timezone` remembers the choice.
- **Clock-time settings follow the organisation zone, not UTC:** nightly update (`APP_UPDATE_TIME`),
  backups, scheduled reports and retention runs use it as `schedule_timezone`, so 04:00 stays 04:00 on an
  upgraded installation.
- **Days are days in the viewer's zone** in reports; downloaded files carry ISO-8601 with offset and name
  the zone in their header.
- Optional *send at the subscriber's local time* when `subscribers.timezone` is known (others fall back to
  the message's zone).

### 7.6 Contacts
- Subscribers with **custom fields** (text, number, date, boolean, single/multi choice), tags, activity
  timeline (subscribed, sends, opens, clicks, bounces, unsubscribes, consents), notes.
- **Segments:** rule tree (AND/OR) over status, tags, fields, sign-up date and source, locale, engagement
  (opened / clicked / did not open — a message, the last N messages, the last N days), bounces. Compiled
  to an Eloquent query from a whitelist of fields and operators; live count; usable as a message audience
  next to today's include/exclude tags.
- **Suppression list** (hashed addresses that must never be mailed or re-imported).
- Public pages, localised and restyled: subscribe (double opt-in), confirmation, **preference centre**
  (topics = tags marked public, language, pause), unsubscribe with optional reason, one-click
  unsubscribe (RFC 8058, unchanged), view in browser. Embeddable sign-up form snippet.

### 7.7 Campaigns, messages, A/B tests
- Campaigns and messages keep their shape. New per message: preheader, sender name/address/reply-to
  (from verified sender identities), plain-text part (generated, editable), pre-send checklist (subject,
  unsubscribe link, physical address, broken links, images without `alt`, size above Gmail's clipping
  limit, audience size), test send, schedule with time zone, pause/resume/cancel while sending.
- **A/B test:** 2–4 variants of subject, preheader, sender name or content; sample size (%), metric (open
  or click rate), test duration, winner sent automatically or after approval. Guard on minimum sample; a
  note explains why click rate is the more reliable metric (mail privacy proxies inflate opens).
- **Draft versions.** While a message is a draft, every save that changes it creates a version: subject,
  preheader, sender, editor mode, body (`html_content`, block design and MJML, plain text), template,
  audience (tags, segment) and A/B variants. Saves by the same person within a few minutes fold into one
  version unless it was given a name. A history panel in the composer lists the versions (author, time,
  optional name), previews any of them, shows the difference from the current draft (fields, the two
  rendered emails side by side, HTML) and **restores** one — a restore creates a new version, nothing is
  ever overwritten. A version can also be duplicated into a new message. When the message leaves draft the
  history freezes and the version that goes out is marked as *sent*; back in draft, versioning resumes.
  Unnamed versions of sent messages are pruned after a configurable period; named ones and the sent one
  stay. Needs `messages.update`; restores are in the audit log; available in the API and in MCP.

### 7.8 Templates and editors
Three ways to write, all producing plain HTML stored in `html_content` so the sending pipeline does not
change and the server never needs Node at send time:

1. **Simple** — rich text inside a template's `{{body}}` (today's behaviour).
2. **Blocks** — drag-and-drop designer producing MJML → responsive HTML compiled in the browser. Blocks:
   section/columns, text, image, button, divider, spacer, social, hero, card, footer with unsubscribe and
   address. Saved blocks, **brand kit** (logo, colours, fonts) applied as a theme, merge-tag picker, media
   library (resized uploads on the public/S3 disk), desktop/mobile/dark preview, undo/redo.
   *Spike first:* GrapesJS + `grapesjs-mjml` with React 19 and Vite 8 (licence, bundle size as a lazy
   chunk, output quality in Outlook/Gmail). Fallbacks, in order: Easy Email (React + MJML), EmailBuilder.js.
   Record the outcome in section 12.
3. **Template studio** (the professional editor) — CodeMirror 6 with HTML and MJML modes, split live
   preview in a sandboxed iframe, device widths and dark-mode simulation, merge-tag autocompletion, lint
   (unclosed tags, missing `alt`, missing `{{unsubscribe_url}}`, relative URLs, size), CSS inlining on save,
   **version history** with diff and restore (the mechanism of draft messages, 7.7), duplicate, thumbnails, preview with a real subscriber's data,
   starter gallery of six well-built templates.

Merge tags stay literal replacements (no template engine evaluated): `{{body}}`, `{{name}}`, `{{email}}`,
`{{unsubscribe_url}}` (unchanged) + `{{preferences_url}}`, `{{view_in_browser_url}}`, `{{field.KEY}}`,
default values (`{{name|there}}`), `{{organisation_address}}`.

### 7.9 Sending
- `newsletter:send-scheduled` (every minute) finds due messages and dispatches `PrepareMessageSends`,
  which streams recipients in chunks, creates `message_sends` and dispatches `SendNewsletterEmail` in a
  batch — all on the **default connection and queue**: `onQueue('newsletters')` is removed and the queue
  name comes from `settings.newsletter_queue` (empty = Laravel's default queue).
- **Upgraded installations switch by themselves.** They start on the legacy `newsletters` queue, because
  that is where their workers are known to listen. The scheduler sends a tiny probe job to the default
  queue; the first time it comes back, sending moves to the default queue and Administrators are told.
  Until then Settings → Mail and queue shows the state and the worker command to use. The legacy name is
  dropped in 3.1.
- Mailer: `NEWSLETTER_MAILER` (empty = Laravel's default mailer). Any driver, including `failover` and
  `roundrobin`.
- Kept: rate limits per minute/hour/day, no duplicate sends, `newsletter:process-pending`, UTM, testing
  tags, IMAP bounces. New: pause/resume/cancel, per-domain throttling (optional), `provider_message_id`
  captured from the `MessageSent` event.
- **Provider webhooks** (signed, verified): Resend, Amazon SES (SNS), Postmark, Mailgun → delivered,
  bounced, complained, deferred. IMAP stays the provider-agnostic path for plain SMTP.

### 7.10 Tracking
- Events: sent, delivered (when the provider says so), opened (unique + total), clicked (per link, unique
  + total), bounced (hard/soft, code), complained, unsubscribed (reason, source), failed, viewed in browser.
- Opens from mail-privacy proxies and scanners are flagged `is_machine` and reported separately.
- Email client, device, OS from the user agent; country only with an optional local GeoIP database (off
  by default).
- Signed click links and the "ignore engagement of bounced sends" rule stay.
- Privacy modes (Settings → Privacy): *full*, *anonymous* (no IP, no user agent, aggregate only), *off*;
  per-subscriber `do_not_track`.

### 7.11 Automations
- Triggers: subscribed/confirmed, tag added/removed, field changed, date field (anniversary), link clicked,
  inactive for N days, manual (API, MCP, webhook).
- Steps: send email, wait (duration, or until a weekday/time in a zone), condition (opened, clicked, has
  tag, field) with yes/no branches, add/remove tag, set field, call webhook, exit. Re-entry rules.
- `newsletter:run-automations` (every minute) claims due runs atomically and dispatches
  `AdvanceAutomationRun` on the default queue. Emails go through the normal pipeline, so tracking,
  unsubscribes, rate limits and reports apply unchanged.
- Visual builder (React Flow), draft/active/paused, per-step statistics, people currently in each step.

### 7.12 Reports and downloads
- **Dashboard:** KPIs with trend against the previous period, sends/opens/clicks over time, audience
  growth, latest messages, deliverability health.
- **Message report:** funnel (sent → delivered → opened → clicked), first-48-hours timeline, links ranked,
  clients and devices, receiving domains (Gmail, Outlook, …) with bounce rates, bounce breakdown,
  unsubscribe reasons, A/B result, recipients table with filters.
- **Also:** campaign comparison, audience growth by source, engagement cohorts (active / at risk /
  inactive), best time to send (weekday × hour heat map), automation performance.
- **Download** every report as **PDF** (branded, charts as SVG), **XLSX** (one sheet per table), **CSV**,
  JSON. Scheduled delivery by email (weekly/monthly, chosen recipients). Read-only share link (signed,
  expiring, revocable).
- Numbers come from one place (`NewsletterReportingService`, extended) for the interface, the API, MCP
  and the downloads; testing-tag sends stay excluded.

### 7.13 Import and export
- **Entities:** subscribers (with tags, fields, status, consent), tags, custom fields, segments,
  suppression list, templates, campaigns and messages (content and settings; statistics and draft
  versions on request),
  automations, users and roles (never passwords or secrets), settings (never secrets).
- **Formats:** CSV and XLSX for tabular data; versioned JSON for structured entities; a **portable
  bundle** (ZIP with `manifest.json`: schema version, application version, counts, SHA-256 per file) to
  move everything between installations.
- **Import wizard:** upload → detect encoding/delimiter → map columns (remembered per source) → options
  (update or skip existing, tag everything, status policy) → **dry run** with a validation report →
  confirm → chunked jobs on the default queue with live progress → result with a downloadable error file →
  undo of the records the import created.
- **Import rules, each one tested:** an import never resubscribes an unsubscribed, bounced, complained or
  suppressed address; importing as *confirmed* requires the operator to state the lawful basis and source
  (stored as the consent record), otherwise people are imported as *pending* and receive the double
  opt-in email; incoming ids are never trusted (references resolve by natural keys: tag name, field key,
  template name); HTML is sanitised like editor output; type, size and row limits; streaming reader;
  idempotent per file hash; one transaction per chunk.
- **Export:** entity + current filters or segment + columns + format → queued → private disk → signed,
  expiring link bound to the requesting user → notification → pruned after 24 hours. Spreadsheet formula
  injection is neutralised. Exports containing personal data ask for password confirmation and can be
  delivered as an encrypted ZIP.
- Permissions `*.import` / `*.export` / `data.backup`; every transfer is in the audit log. The same
  operations exist in the API (asynchronous: `202` + status resource) and in MCP.

### 7.14 GDPR
- **Consent proof** per subscriber: text shown, form/source, time, IP and user agent (subject to the
  privacy mode), double opt-in confirmation.
- **Access and portability:** one click (or API call) produces everything held about a person as JSON + CSV.
- **Erasure:** removes personal data, anonymises statistics (counts stay, identity goes), adds the hashed
  address to the suppression list; audit entry kept.
- **Retention:** configurable pruning of tracking IPs/user agents, raw bounce messages, unconfirmed
  sign-ups, exports, audit log — run by the scheduler, each rule visible in Settings → Privacy.
- Unsubscribe always one click, never behind a sign-in; `List-Unsubscribe` headers stay.
- Organisation details (name, postal address, privacy policy URL, DPO contact) shown on public pages and
  available as merge tags. A documentation page lists what is stored, where, and for how long.

### 7.15 REST API v1
- `/api/v1/…`; today's unversioned routes remain as deprecated aliases for all of 3.x.
- Resources: subscribers (incl. bulk upsert), tags, fields, segments (incl. preview count), suppression,
  templates (versions), campaigns, messages (versions, schedule, send, pause, cancel, test, report),
  variants, automations
  (incl. trigger), reports, imports, exports, GDPR (export, erase), webhooks, audit log, users and roles.
- Conventions: Sanctum bearer tokens with scopes (`subscribers:read`, `messages:send`, …) checked together
  with the owner's permissions; cursor pagination; filtering, sorting, sparse fieldsets, includes;
  `Idempotency-Key` on writes; rate limits with standard headers; errors as RFC 9457 problem details.
- OpenAPI 3.1 generated from the code, browsable at `/docs/api`, exported to `storage/api-docs` for the
  website. Contract tests assert the published spec matches the responses.

### 7.16 MCP
- Endpoint unchanged (`/mcp/newsletter`). Auth: Sanctum token with the `mcp` scope (as today) and, when
  enabled in Settings, **OAuth 2.1** via Passport (`Mcp::oauthRoutes()`, discovery + dynamic client
  registration) — enabling it generates the keys, so the upgrade itself needs no manual step.
- **Tools** (read-only ones annotated as such; every tool checks the acting user's permissions):
  campaigns, messages and templates (list, get, create, update; versions: list, restore), message report,
  overall report, send
  history analysis, best time to send, subscribers (search, get with timeline, upsert, tag, unsubscribe),
  tags, segments (list, create, preview), automations (list, trigger), generate template HTML, send test.
  **Scheduling and sending from MCP are off by default** (Settings → AI); when on, they require
  `messages.send` and an explicit `confirm` argument. Option to mask email addresses in MCP responses.
- **Resources:** a template's HTML, a message's rendered HTML, the merge-tag reference, the brand kit, the
  overview report. **Prompts:** write a campaign, analyse the last send, plan a re-engagement, improve
  subject lines (plus the existing assistant prompt).
- Every call is audit-logged and rate-limited. Tests with the package's testing helpers; connection
  instructions for Claude, Claude Code, Cursor and VS Code on the website.

### 7.17 Outgoing webhooks
Subscriptions to events (subscriber created/confirmed/unsubscribed/bounced/complained, message
sent/completed, link clicked, import/export finished), HMAC-SHA256 signature with timestamp, retries with
backoff, delivery log with replay, automatic disable after repeated failures.

### 7.18 Settings and updates
Organisation, branding, sender identities, mail and queue status (read-only diagnostics + test email),
security, SSO, privacy, AI/MCP, API tokens, webhooks, updates. The Updates page is ported as is
(`app/Updates` untouched apart from what 3.0 needs: the asset build, the `VERSION` file).

---

## 8. Interface

**Design rules:** shadcn/ui defaults, neutral palette, one accent, generous whitespace, no decoration that
carries no information; light, dark and system themes; sidebar layout (collapsible, remembered); ⌘K
command palette; every list is a data table with server-side search, filters, sorting, column visibility,
bulk actions and export; empty states that explain the next step; skeletons while loading; toasts for
results; destructive actions confirmed; keyboard reachable, WCAG AA contrast; responsive down to a phone.

| Area | Pages |
| :--- | :--- |
| Auth | sign in (password, passkey, SSO buttons) · 2FA challenge · forgot/reset password · accept invitation · forced second-factor setup |
| Dashboard | overview |
| Audience | subscribers (list, detail with timeline, create/edit) · segments (list, builder) · tags · custom fields · suppression · imports |
| Campaigns | campaigns (list, detail) · messages (list, compose: content → audience → A/B → schedule → review, with version history; report) |
| Content | templates (gallery, studio) · saved blocks · media · brand kit |
| Automations | list · builder · run history |
| Reports | overview · campaigns · audience · engagement · best time · scheduled reports · exports |
| Developers | API tokens · webhooks · API reference · MCP |
| Administration | users · roles · audit log · single sign-on · settings · privacy · updates |
| Account | profile · language and time zone · password · two-factor · passkeys · sessions |
| Public | subscribe · confirm · preferences · unsubscribe · view in browser · shared report |

---

## 9. Website (`docs/`)

Static, no build step on Netlify (publish `docs/` as today). English. Visual direction in the family of
`cipi.sh` and `larapilot.web.ap.it`: strong hero, real product, motion that explains.

- **Landing:** hero with headline, install command and a framed, *interactive* product window (tabs
  switch between real screens; light/dark toggle swaps the screenshots); feature bento; "from draft to
  report" guided tour with chapters; block editor and template studio in motion; reports gallery;
  API and MCP side by side with copyable requests and a replayable terminal session; security and GDPR
  section (SSO, passkeys, audit log, consent); six languages; comparison with hosted services; quick
  start; FAQ; closing call to action.
- **Docs:** multi-page with sidebar (Start · Sending · Audience · Content · Automations · Reports ·
  API · MCP · Security · Privacy · Operations · Upgrading from 2.x), `⌘K` search over a generated index,
  `llms.txt`, sitemap, Open Graph images.
- **Media are real:** `npm run docs:capture` drives Playwright against an installation seeded with
  `newsletter:seed-data` and regenerates screenshots (light and dark, WebP) and short recordings
  (WebM + MP4, with a poster, lazy-loaded, pause control, disabled under `prefers-reduced-motion`).
  Nothing on the site is a mock-up of a screen that does not exist.
- README rewritten around the same screenshots; CHANGELOG entry for 3.0.0; upgrade guide (what the
  automatic upgrade does, the time-zone conversion and its one ambiguous hour, second-factor changes,
  the queue switch).

---

## 10. Tests and CI

- PHPUnit for everything on the server; Inertia pages asserted with `AssertableInertia`; Vitest for
  non-trivial React logic (segment builder, schedule/time-zone picker, import mapping); Playwright smoke
  tests for the critical journeys (sign in with 2FA, compose and schedule, import, report download).
- GitHub Actions (new): Pint, PHPUnit on SQLite + MySQL + PostgreSQL, the upgrade tests, `tsc`, ESLint,
  Vitest, `npm run build`.
- **Tests coupled to Filament — to be rewritten, not dropped (needs the owner's OK):**
  `EmailAuthenticationCodeTest` (feature removed → replaced by the forced-setup test),
  `EmailPreviewActionTest`, `FilamentUserRolesTest`, `ManageApiTokensTest`, `MessageResourceTest`,
  `SendsChartWidgetTest`, `SubscriberResourceTest`, `UpdatesPageTest`, `UserPasswordValidationTest`,
  `MessageDispatchServiceTest` (the notification and list-page assertions), `ExampleTest`. Each keeps its
  scenarios against the new controllers/pages. The other 27 test files (38 in total, 234 tests) must pass
  unchanged or with mechanical edits.

---

## 11. Milestones

Each milestone ends with: tests green, Pint clean, build passing, the six languages complete, a commit
(or a few) on `v3`, the boxes below ticked.

**M0 — Plan** ✅ this document.

**M1 — Foundation** ✅ (3 Dec 2026)
- [x] Remove Filament/Livewire; add Inertia, React, TypeScript, shadcn/ui, Wayfinder; app shell (sidebar, theme, ⌘K, notifications)
- [x] Fortify: password, reset, TOTP, passkeys; account pages; `newsletter:make-user`; invitations; suspension
- [x] Roles and permissions + role data migration; users and roles pages; policies rewritten
- [x] 2FA data migration (verify Filament/Fortify formats first); forced second-factor setup
- [x] Preflight migration; **time-zone conversion to UTC** with its test matrix (SQLite, PostgreSQL, MySQL with the server in UTC and in Europe/Rome, both DST changes, a scheduled message firing at the same instant)
- [x] Organisation and user zones, `schedule_timezone`, dates formatted in the viewer's zone
- [x] i18n on the React side + missing-key test
- [x] `settings` table; audit log (store, access subscriber, page)
- [x] Updates page ported; CI workflow
- [x] `UpgradeFrom23Test` with the 2.3.1 fixture, including the golden render of existing templates and messages
- *Accept:* a 2.3.1 database upgraded by `migrate` alone signs in with the same password and the same authenticator app, with the same permissions; every stored instant is unchanged; every existing template and message renders byte for byte as before.

**M2 — Single sign-on** ✅ (3 Dec 2026) — tested against a fake provider that enforces PKCE; *still to do by hand: a sign-in through a real Checkin*
- [x] OIDC client (discovery, PKCE, nonce, JWKS validation), providers page, presets, provisioning rules, SSO-only mode
- *Accept:* sign-in through a fake provider in tests and through Checkin by hand.

**M3 — Audience and sending**
- [x] Subscribers, tags, custom fields, segments, suppression; consent and subscription history + backfills
- [x] Campaigns and messages (compose flow, simple editor, sender identities, checklist, test send, schedule with zone, pause/cancel)
- [x] Draft versions (`content_versions`, history panel, diff, restore, duplicate) + version 1 for existing drafts
- [x] Pipeline on the default queue, legacy-queue setting and probe for upgraded installations; mailer selection; provider webhooks; tracking v2
- [x] Public pages, preference centre, localisation
- *Accept:* a seeded campaign goes from draft to sent on the `database` queue with one worker; opens, clicks, unsubscribes and bounces land in the right places; numbers equal 2.3's for the same data.

**M4 — Editors**
- [x] Block-editor spike and decision; block editor; brand kit; saved blocks; media library
- [x] Template studio; template versions (same mechanism) + version 1 for existing templates; starter templates
- *Accept:* a block-built email renders correctly in the sandbox at desktop and mobile widths and passes the pre-send checklist.

**M5 — Import, export, GDPR**
- [x] `data_transfers`, import wizard, exporters, portable bundle, rules of 7.13 as tests
- [x] Consent proof, access export, erasure, retention rules, privacy modes
- *Accept:* a bundle exported from one installation imports into an empty one with identical counts; an erased subscriber cannot be re-imported.

**M6 — Reports**
- [x] Dashboard, message report, the other reports; PDF/XLSX/CSV/JSON; scheduled reports; share links
- *Accept:* every number in a downloaded file equals the number on screen and in the API.

**M7 — A/B tests and automations**
- [x] Variants, sampling, winner selection, report
- [x] Triggers, steps, runner, builder, statistics
- *Accept:* a welcome series and an A/B test run end to end in tests with time travel.

**M8 — API and MCP**
- [ ] API v1, scopes, idempotency, problem details, OpenAPI, legacy aliases, contract tests
- [ ] Outgoing webhooks
- [ ] MCP tools, resources, prompts; OAuth opt-in; send guard; audit of calls
- *Accept:* the existing API and MCP tests pass against the legacy routes; a remote MCP client completes the OAuth flow.

**M9 — Website and release**
- [x] `docs:capture`, landing, docs pages, search, README, CHANGELOG, upgrade guide
- [ ] `3.0.0-beta.1` tag; upgrade rehearsal on a copy of a real 2.3 installation (updater end to end, then rollback)
- [ ] Remove this file; merge; tag `3.0.0`

**No intermediate 2.4 release** (owner's decision): 2.3 installations with automatic updates receive 3.0.0
the night it is tagged. That is why M9 does not tag until the rehearsal has passed on SQLite, MySQL and
PostgreSQL copies, with the 2.3 updater doing the upgrade end to end, and constraint 1 holds in full.

---

## 12. Open questions and decision log

| # | Question | Default taken | Owner's answer |
| :-- | :--- | :--- | :--- |
| 1 | Convert stored timestamps from Europe/Rome to UTC, or freeze the storage zone? | Freeze | **Store UTC, convert existing data, show each user their own zone** (3 Dec 2026) |
| 2 | Users who used Filament's email codes as second factor | Must add TOTP or a passkey at next sign-in | |
| 3 | "Professional editor for templates" = the template studio of 7.8 (code + preview + versions), next to the block editor? | Yes | **Yes** (3 Dec 2026) |
| 4 | Website language | English only | |
| 5 | Legacy unversioned API routes | Kept as deprecated aliases for 3.x | |
| 6 | PDF engine | Dompdf (no Chromium on the server) | |
| 7 | Country-level geography in reports | Off by default, optional local GeoIP database | |
| 8 | New base folders under `app/` and the dependency list of section 4 | As written | |
| 9 | Rewriting the Filament-coupled tests listed in section 10 | As written | |
| 10 | Release 2.4.0 with "major updates need confirmation" first | Recommended | **No** — straight to 3.0, provided existing data and templates are migrated (3 Dec 2026) |

*Log*
- 2026-12-03 — plan written; stack, feature scope and delivery confirmed by the owner; data migration and
  import/export added at the owner's request.
- 2026-12-03 — answers to questions 1, 3 and 10. UTC storage with a conversion migration replaces the
  frozen zone; the 2.4.0 bridge release is dropped in favour of a fail-closed upgrade; draft versioning of
  campaign messages added (7.7); upgraded installations keep the legacy queue until a probe proves the
  default one is consumed (found while reading `start-worker.sh`).
- 2026-12-03 — **M1 delivered.** What differs from the plan above, to confirm or reverse:
  - *PHP floor:* `composer.json` asks for `^8.4`. The lock of 2.3.1 already needed PHP ≥ 8.4.1, so no
    installation loses support; CI runs 8.4 and 8.5.
  - *Not adopted:* Wayfinder (plain URLs and named routes are enough for this size), i18next (a 30-line
    `t()` over the same `lang/*.json` files, checked by `TranslationsTest`), `@tanstack/react-table`
    (tables are paginated and filtered by the server; a small `data-table` component covers it),
    Socialite (the OIDC client of M2 needs only `firebase/php-jwt`). `darkaonline/l5-swagger` stays until
    the API work of M8 replaces it.
  - *Done earlier than planned:* sending on the default queue with the legacy-queue probe (M3 in the plan)
    and the basic subscriber, tag, campaign, message and template pages with CSV import/export, so the
    application is usable at every commit. The M3 boxes stay open for what they add (custom fields,
    segments, consent, draft versions, provider webhooks, preference centre).
  - *Second-factor policy:* "required for everyone" is in; "per role" and the session lifetime setting are
    not yet.
  - *API route names* are prefixed `api.` (they collided with the web resources of the same name). URLs
    are unchanged.
  - *Activity log keys* are stored as text: subscribers, tags, campaigns and messages have UUID keys.
  - *MySQL and JSON:* MySQL reorders the keys of JSON objects. Ordered data (the role rules of an SSO
    provider) is stored as a list for this reason.
  - *Tested on:* SQLite, PostgreSQL 16, MySQL 8.0 and 8.4, MariaDB 10.11 and 11.4 — the upgrade from the
    2.3.1 fixture included, with the MySQL server in UTC, Europe/Rome, Europe/Berlin, America/New_York and
    +05:30.
  - *`composer.lock` was assembled without access to Packagist* (blocked in the build environment) from
    the GitHub sources of each package. CI installs from it on every engine; `composer validate` passes.
    A `composer update --lock` on a machine with Packagist is still worth doing before the release.
- 2026-12-03 — **Filament removed for good** (owner's request: "clean it properly"). This replaces the
  plan's "left in place until 3.1": a migration drops `imports`, `exports`, `failed_import_rows` and the
  panel's second-factor columns on `users`, deletes its export files and Livewire's temporary uploads,
  and rewrites its notifications as ordinary ones. `newsletter:upgrade --check` lists all of it before
  the upgrade. `CLAUDE.md` is now generated by Boost like `AGENTS.md`; the README is rewritten for 3.0;
  118 translation texts that only the panel used are gone. What still names Filament is history
  (CHANGELOG), this plan, and the code that upgrades a 2.3 database.
- 2026-12-03 — **3.1.0, from the owner's requests: events and webhooks for automations, records in the
  search field, public categories, the "Powered by newsletter" mark.** Decisions taken:
  - *Events are about people already on the list.* `POST /api/v1/events` and the incoming webhook of an
    automation never create a subscriber (joining goes through consent). The API says 422 for an unknown
    address; the webhook says 202 either way, so a leaked address cannot be used to learn who is subscribed.
  - *One incoming address per automation*, not one per installation: the address is the secret, it can be
    replaced, and it says which event it records — the caller only has to send an email.
  - *Once per person*, as for the other starts: a second event of the same name does not start the same
    automation again. Re-entry is a different feature and is not built.
  - *The outgoing webhook is a step*, not a global subscription to events (7.17 stays open for that). Signed
    with a secret per automation (`t=…,v1=…`, HMAC-SHA256 of `time.body`), retried after 1, 5 and 30
    minutes on timeouts, 5xx, 408, 425, 429; the sequence does not wait for the answer.
  - *Server-side request forgery:* the address is typed by a Manager and called by the server, so only
    public addresses are allowed; the host is resolved at call time, every address it resolves to must be
    public, the call goes to that address (`CURLOPT_RESOLVE`) and redirects are not followed.
    `NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE` opens it for receivers on the same network.
  - *Search:* records are searched on the server, per kind, only for who may see the list of that kind; a
    result leads to a page the person can open (a form for who may edit, the filtered list for who may
    only read). Five per kind, from two characters.
  - *Categories are public tags*, not a new entity: a flag that was already there, plus a name per
    language. Leaving a category detaches the tag; a message with no tags still reaches everybody.
    Unsubscribing from everything stays the prominent button and the meaning of one-click (RFC 8058).
  - *The mark* is appended when a message is rendered, so it is in the send, the test, the web copy and
    every preview and cannot be deleted from a template or the editor; its link is not click-tracked. The
    code is open: whoever maintains a fork can take it out, and nothing pretends otherwise.
  - *Language of public pages:* the reader's choice (`?lang=`, remembered for the visit), then the account,
    then the browser; inside the application the account stays first.
  Not done: an MCP tool to record events, segment rules on events, re-entry into an automation, global
  webhook subscriptions (7.17).
- 2026-12-03 — **3.0.2, from the owner's list after running 3.0.1 in production.** Decisions taken:
  - **Codes by email are back** as a second factor (row 2 of the table above is reversed: the owner asked
    for it). They live in `users.email_two_factor_at`; a code is a keyed hash in the session that asked
    for it, ten minutes and five attempts, with per-person limits on codes asked for (5 in 15 minutes)
    and wrong ones (10 in an hour). With TOTP as well, TOTP is asked first and the email is the fallback.
    People flagged `two_factor_setup_required` by the upgrade, and still without an app or a passkey,
    get the codes back and the flag is lifted — which is also what made "require a second factor" look
    always on.
  - **Last access** is the last use of the application (written at most every 15 minutes by
    `EnsureAccountIsUsable`), not the last sign-in: sessions outlive sign-ins.
  - **Public sign-up is a switch, off by default** (`subscribe.public`). An installation that already
    has subscribers keeps it on and its Administrators are told: an update must not take a working form
    down. To reverse: drop the `subscribers` condition in `2026_12_03_010100_…`.
  - **Brand kit**: a secondary colour; it dresses the public pages and their two emails. The pages
    follow the reader's dark mode only while the kit is untouched (default colours, no logo).
  - **Gallery**: twelve templates on five colours, changeable per template before adding; the colours
    are documented in a comment at the top of the generated HTML and in `StarterTemplates.php`. A logo
    over a band that is not one of the kit's own colours sits on a plate of the surface colour.
  - **Segments** stay next to tags (a segment narrows, tags include and exclude within it): the page
    now says so, and segments lead to their subscribers (filter + export) and to a new message.
  - Added on my own initiative: "Remove the second factor" for administrators, the preview of the
    public pages on the brand kit page, hardening of `BrandKit::get()`.
- 2026-12-03 — **3.0.0 was merged and tagged by the owner; 3.0.1 makes it installable; the website is redone.**
  The tag `3.0.0` sits on a commit whose `VERSION` says `3.0.0-dev`, which the updater refuses: `VERSION` is now
  `3.0.1` and a test keeps it equal to the newest changelog entry. The website of the entry below was replaced, at the
  owner's request, by one on the family's generator (`tools/docs-site`, taken from Boogle and adapted: blue marker,
  Newsletter's pages, clips, installation steps, screenshots at 2×). The docs pages are still written from
  `README.md`, `UPGRADING.md` and `CHANGELOG.md` (`readme-pages.php`). `scripts/docs-build.mjs`,
  `scripts/docs-capture.mjs`, `docs/images/` and the hand-written landing are gone.
- 2026-12-03 — **M8, more of it: messages and automations in API v1.** Messages take and return
  `blocks` (drawn into `html_content` by the server), `preheader`, `text_content`, `segment_id`,
  `sender_identity_id`, `ab_test`, and say whether an automation sends them. Automations: list, create,
  show (with how many people are in), change, delete, switch on, pause — same rules as the pages
  (`Automation::problemBeforeActivation()`, `Automation::markMessages()`). **Tightened:** a message's
  `status` is accepted only as `draft` or `ready`, on the old addresses too; before, any status was
  stored as it came (`sent` without sending anything). **Still not done in M8:** token scopes finer
  than api/mcp, cursor pagination, `Idempotency-Key`, OpenAPI 3.1, sending now and choosing an A/B
  winner through the API, **outgoing webhooks**, MCP resources and OAuth, automations and blocks in MCP.
- 2026-12-03 — **M9, first box: website, README, CHANGELOG, upgrade guide.**
  - `docs/index.html` is new: a product window with tabs over real screens and a light/dark switch, a
    five-stop tour of one message (with a 15-second recording of the block editor), what is inside,
    API and MCP examples, what self-hosting means, installation, questions. `docs/404.html` renewed.
  - `docs/docs/*.html`: 29 documentation pages with a menu, search (`Ctrl K`, an index written at build
    time), `sitemap.xml` and `llms.txt`. **They are written from `README.md`, `UPGRADING.md` and
    `CHANGELOG.md`** by `npm run docs:build` (no dependencies), so there is one text to keep right;
    the generated pages are committed, and Netlify still publishes `docs/` with no build step.
  - `npm run docs:capture` (Playwright) retakes the 31 screenshots (WebP, light and dark for the main
    screens) and the recording (frames from the browser, joined by ffmpeg into WebM and MP4). The old
    panel's screenshots are gone. The pictures in the repository come from a seeded installation plus a
    few records made by hand (a message in blocks, a brand kit, pictures, an import, a segment, custom
    fields): on a freshly seeded installation the script skips what is not there and says so.
  - README rewritten around version 3 (new: Audience, Writing Messages, Automations, Reports, Delivery
    Events; API v1, MCP tools, routes, scheduled tasks and commands brought up to date). `UPGRADING.md`
    is new. `CHANGELOG.md` has the 3.0.0 entry, *Unreleased*, with a "Not in this release" list.
  **Different from section 9:** one recording, not several; no comparison table with hosted services
  (a "you get / you take on" section instead: I have no verified figures about other products); fonts
  still come from Google Fonts. The site was checked in Chromium at desktop and phone width, with the
  web fonts unreachable from this environment (fallback fonts): **look at it once with the real fonts.**
- 2026-12-03 — **M4 delivered: block editor, brand kit, saved blocks, media library, starter templates.**
  **Decision on the editor (the spike of 7.8), taken without building the GrapesJS prototype:** the
  block editor is our own, and the HTML is written by the server (`App\Support\EmailBlocks`), not
  compiled from MJML in the browser. Reasons: what is previewed is byte for byte what is stored and
  sent; blocks created outside the browser (tests today, API and MCP tomorrow) render the same way; no
  MJML compiler (more than a megabyte) in the bundle; the output can be tested in PHP. The price: fewer
  blocks than GrapesJS offers, a structured list with a live preview instead of dragging on a canvas,
  and our own responsibility for the HTML — tables and inline styles only, bulletproof buttons, two
  columns that stack without a media query (`calc()` width, with a table for Outlook in conditional
  comments). **Not checked in real mail programs** (Outlook desktop, Gmail app): only in Chromium at
  desktop and phone width.
  - Composer: *Simple | Blocks*. Blocks: heading, text, picture, button, two columns, line, space;
    reorder by dragging or with the arrows, duplicate, remove. Stored in `messages.blocks` next to the
    HTML drawn from them; versions keep and restore them. Going back to *Simple* turns the blocks into
    one HTML text (one way). Links must be http(s), mailto, tel or a link merge tag.
  - Brand kit (*Content → Brand kit*, `settings.manage`): accent, text, background and surface
    colours, one of six fonts every mail program has, corner radius, logo; live sample. Applied when a
    message in blocks is saved (not retroactively) and when a starter template is added.
  - Saved blocks: any block, with a name, for everybody who writes messages.
  - Media (*Content → Media*): the pictures of the public disk's `newsletter-images` folder — the one
    version 2 uploaded to, so earlier uploads are already there. Upload (JPEG, PNG, GIF, WebP, 5 MB),
    pick from the block editor and the brand kit, copy the address, delete (`templates.manage`).
    Uploads now keep a readable name with a random tail. No table: the folder is the library.
  - Starter templates (*Templates → Start from a template*): six, drawn with the brand kit, with the
    footer every newsletter needs (address, unsubscribe, preferences, web copy). Adding one makes an
    ordinary template.
  - The template studio was already there (code editor, live preview at desktop and phone width,
    checks, version history, duplicate).
  **Not done from 7.8:** MJML, hero/card/social/footer blocks, merge-tag picker and autocompletion,
  undo/redo across blocks, dark-mode preview, resizing of uploads, S3 for media, CSS inlining on save,
  thumbnails in the template list, preview with a real subscriber's data, blocks in the API/MCP.
  Also fixed here: a copy of a message no longer inherits "sent by an automation", pause/stop marks or
  the outcome of an A/B test.
- 2026-12-03 — **Automations delivered** (second box of M7; M7 is closed). *Campaigns → Automations*:
  a sequence of steps — send an email, wait hours or days, give or take away a tag — that each person
  goes through on their own clock. It starts when somebody confirms their subscription or receives a
  tag. `newsletter:run-automations` runs every minute: it lets new people in and moves on whoever's
  wait is over. Decisions:
  - People are found by looking, not by listening to events: whoever confirmed (or received the tag)
    after the automation was switched on and is not in it yet. So the public form, an import, the API
    and MCP all count, with no hook to forget. Each person goes through an automation once.
  - An email step sends an ordinary draft message (`messages.is_automated`): tracking, unsubscribe,
    rate limit, provider webhooks and the message report apply unchanged. Such a message stays a draft:
    it cannot be made *Ready*, sent to an audience or deleted while a step uses it (model guard, so web,
    API and MCP agree), and it is never marked *Sent*. Editing it changes what later arrivals receive.
  - Steps can be changed only while the automation is off; switching it on checks that every email
    exists, is a draft and has a subject and content. Switching on again after a pause lets in only who
    arrives from then on; who was inside continues from where they were.
  - Who is no longer a confirmed subscriber leaves the automation; who is taking a break resumes when
    the break ends. Removing somebody from an automation by hand is not there.
  - The demo data (`newsletter:seed-data`) now includes a welcome series with people at every step.
  **Not done from 7.11:** conditions and branches, triggers on dates/fields/clicks, "send at this time
  of day", goals, automations in the API, in MCP and in the set-up bundle.
- 2026-12-03 — **A/B test of the subject delivered** (first box of M7). In the composer: up to three
  other subjects next to the message's own (A), the share of the audience that tests (10–50%, split
  evenly at random), the measure (people who opened or who clicked), how long the test lasts (1–72
  hours) and whether the winner goes out on its own or waits to be picked. Each send remembers its
  variant; `newsletter:decide-ab-tests` (every five minutes) closes the tests whose time is up and
  sends the winning subject to everybody who has not received the message; a tie goes to subject A.
  The page of the message shows the variants side by side with a button to pick one. Guards: fewer than
  10 recipients per subject in the test group skips the test; the message is not "sent" while a test is
  open; stopping the message closes the test with whoever is ahead. Not done: variants of preheader,
  sender name or content; the test in the version history; the test in the API and in MCP.
- 2026-12-03 — **M8, in part: API v1 and MCP for what version 3 added.**
  - *API.* Everything is under `/api/v1`; the paths of version 2 without `/v1` answer as before with a
    `Deprecation` header and a link to their successor. New: custom fields (key and type never change),
    segments (rules, preview count, catalogue of fields and operators; refused deletion while a message
    waiting to go out uses one), suppression (ask about an address, add one — never list them),
    subscribers with fields, language and "do not track", a person's data and erasure, per message the
    report, the pre-send checklist, version history with restore, pause and resume, and the overview
    report. Errors are problem details (RFC 9457) that keep `message` and `errors` for clients written
    for 2.x; requests are limited per token (`NEWSLETTER_API_RATE_LIMIT`, 120 a minute) with the usual
    headers. The OpenAPI document describes the new endpoints.
  - *MCP.* Three tools next to the existing ones: the overview report, the report of a message (or its
    checklist while it is a draft), and segments (list, catalogue, preview, create). They answer with
    totals only, never addresses, within the permissions of whoever owns the token; the two report
    tools are marked read-only.
  - *Not done from the plan:* token scopes finer than `api` and `mcp`, cursor pagination, sparse
    fieldsets and includes, `Idempotency-Key`, OpenAPI 3.1 generated by Scramble with contract tests
    (l5-swagger with attributes stays), outgoing webhooks, OAuth 2.1 for MCP through Passport, the
    "sending from MCP" switch (MCP still only creates drafts), masking of addresses as an option, new
    MCP resources and prompts, the audit of every MCP call, imports and exports through the API.
- 2026-12-03 — **M5 delivered: import and export.**
  - *Subscribers from a file* (CSV in any common delimiter and in UTF-8 or Windows-1252, or XLSX), in
    steps: upload → say what each column is (guessed from the header; custom fields by key) → how
    people come in → **trial run** that writes nothing and emails nobody → run in the background on the
    default queue, in chunks of 500 each in its own transaction, with live progress → result, a file
    of the rows left out with the reason for each, and **undo** for the people it added and nobody has
    written to since. The rules, each with its test: nobody who unsubscribed, bounced, was deleted or is
    suppressed comes back; people arrive *pending* and get the double opt-in email, or *confirmed* only
    when whoever imports states how they agreed — kept as each person's consent record; ids in the file
    mean nothing; the same address twice counts once; the same file twice adds nobody twice and the
    page says so; 10 MB and 200,000 rows at most. **This replaces the one-step import of 2.x, which
    added everybody as confirmed.**
  - *Subscribers to a file:* the CSV export (filters, custom fields, formulas neutralised) now asks to
    confirm the password first.
  - *The set-up as one file* (Settings → Move the set-up, `data.backup`): a ZIP with a manifest (schema,
    version, count and SHA-256 per part) holding tags, custom fields, segments, templates, campaigns
    with their messages. On the way in: hashes are checked, parts are read by name without unpacking
    anything to disk, things are matched by name or key, what exists is kept or overwritten as asked,
    choices of a field are only ever added, messages arrive as drafts so nothing can be sent, a segment
    that cannot be resolved here is left out, and the whole import is one transaction.
  - *Not done from the plan:* exports are still streamed downloads, not queued files with an expiring
    link and an optional encrypted ZIP; XLSX export of subscribers; column mappings remembered per
    source; subscribers, automations, users, roles and settings inside the bundle; import and export
    through the API and MCP. HTML in a bundle is taken as written: bringing one in needs `data.backup`,
    held by Administrators, who can write templates anyway.
- 2026-12-03 — **M6 delivered: reports and downloads.** A *Reports* page (7, 30, 90, 365 days against
  the period before, per campaign): headline numbers with their change, activity over time, growth of
  the list, where new people came from, who is still reading (active / at risk / inactive / new / never
  sent), best time to send as a weekday × hour heat map, the messages of the period, campaigns side by
  side. The page of a message is its report: funnel from sent to clicked, first 48 hours, links, mail
  programs, devices, receiving domains with their bounces, unsubscribe reasons, and the recipients with
  filters (opened, clicked, did not open, bounced, not sent). Every report **downloads** as PDF (Dompdf,
  charts drawn as SVG), XLSX (OpenSpout, a sheet per table), CSV and JSON, can be **shared** through a
  read-only link that expires and can be revoked (only a hash of its token is stored; it shows totals,
  never people), and the overview can be **sent by email** every week or month as a PDF.
  Decisions: the numbers come from two builders (`MessageReport`, `OverviewReport`) used by the screen,
  the files, the shared page and the email; rates are over what was delivered (sent minus bounced);
  when the provider reports deliveries they replace that estimate; machine opens and clicks never enter
  a figure and are shown apart; reports use the organisation's zone, so everybody reads the same days;
  chart colours were checked for colour-blind separation in both themes (the dark theme's were adjusted).
  `dompdf/dompdf` and `openspout/openspout` were added (both in the list of section 4; OpenSpout directly,
  without the Spatie wrapper). Not done: the dashboard is unchanged, automation performance (there are no
  automations yet), the API and MCP still answer from `NewsletterReportingService` (M8).
- 2026-12-03 — **M3 delivered** (and the privacy box of M5 with it).
  - *The person's side.* Public pages rewritten on one self-contained layout (no CDN: the old pages
    loaded Tailwind from a third party on every visit), in six languages chosen from the browser, from
    `?lang=` or from the subscriber. Sign-up with public topics (tags marked as such), a honeypot and a
    token-free endpoint for forms pasted into other sites. **Preference centre** behind a signed link
    (`{{preferences_url}}`): name, language, topics, a pause of 30/60/90 days; an expired link offers to
    send a new one and answers the same whether or not the address is on the list. Optional reason after
    unsubscribing. **View in browser** (`{{view_in_browser_url}}`), sandboxed and not counted as an open.
  - *Messages.* Preheader, sender identities (usable once the mailbox has confirmed a link), plain-text
    part (written from the HTML, or by hand), `{{organisation_name}}` and `{{organisation_address}}`, a
    **checklist** in the composer (subject, preheader, sender, audience, unsubscribe link, postal address,
    links, images without alt, unknown merge tags, Gmail's 102 KB) where only real problems stop a send,
    **pause, resume and stop** while sending. One renderer writes the email for the queue, the test, the
    preview and the web copy. A send is never repeated: sent rows are skipped and a lock keeps two workers
    off the same row. `NEWSLETTER_MAILER` picks the mailer.
  - *After sending.* The provider's message id is kept with each send; **webhooks** for Resend (Svix
    signature), Postmark (token), Mailgun (signature, single-use token) and Amazon SES (SNS, certificate
    checked, Amazon hosts only) report delivered, bounced and complained. A permanent bounce takes the
    person off the list, a temporary one is only recorded; a complaint unsubscribes and suppresses.
  - *Tracking.* Opens and clicks keep a total next to the first time; requests from mail privacy proxies
    and link scanners are flagged and not counted until a person follows; program, device and system are
    read from the user agent. Privacy modes: *full*, *without request details*, *off*; per-subscriber
    "do not track". Retention rules (request details, raw bounces, sign-ups never confirmed), off until
    set, run nightly by `newsletter:prune-personal-data`.
  - *Decisions to confirm.* (1) `opens_count`/`clicks_count` of a send are now totals — in 2.x a send
    counted one open and one click per link at most; unique figures are unchanged. (2) "Anonymous"
    drops IP, user agent and device but still knows which recipient opened: unique counts and engagement
    segments need it; it is named "without request details" for that reason. (3) Stopping a message
    deletes the sends that had not gone out and closes the message as *sent* with a "stopped early"
    mark; stopped before anyone received it, it becomes a draft again. (4) Links are checked by form
    only: the server never fetches a link found in a message. (5) Webhook bounces follow the provider's
    permanent/temporary verdict; the IMAP path still takes any bounce as final, as in 2.x.
  - *Not done from the plan:* locale as a segment rule, per-domain throttling, country from a GeoIP
    database, the "viewed in browser" event, notes on subscribers. None of the four webhooks has been
    tried against the real provider: they are tested with messages signed the way each provider documents.
- 2026-12-03 — **Custom fields and segments delivered** (first box of M3, still open for the timeline
  and the unsubscribe reason). Fields are text, number, date, yes/no, one choice or several, each with a
  key used as merge tag (`{{field.city}}`, with a default: `{{field.city|there}}`); key and type cannot
  change once created, and a choice that somebody has cannot be removed. Values live in
  `subscriber_field_values` with typed columns, so segments compare numbers and dates as such on every
  engine. Segments are a tree of rules (all/any, groups up to three levels, 50 conditions) over status,
  tags, dates, consent source, bounces, activity in the last N days, a given message (received, opened,
  clicked) and every custom field; the tree is checked against a whitelist and compiled to a query with
  bindings, never to SQL text. A message can be sent to a segment, alone or narrowed by the tags to
  include and exclude; whatever the rules say, only confirmed subscribers receive it. Fields are in the
  subscriber dialog, in the CSV export and in the CSV import (columns named like the keys; values that
  do not fit are counted and skipped, the row is still imported). Not yet: locale as a rule (subscribers
  have no language until the preference centre), fields and segments in the API and in MCP (M8).
- 2026-12-03 — **Consent, suppression list, access and erasure delivered** (parts of the first box of M3
  and of the second box of M5; both boxes stay open for what is left). `consents` records every grant and
  withdrawal whoever causes it — the public form (both steps of the double opt-in, with time, IP and
  user agent), a person of the organisation, an import, the API, a bounce — and the migration gives
  everyone who was confirmed before 3.0 a row flagged *proof not captured*. `suppressions` keeps a keyed
  hash of each address (the key is in `settings`, so it survives a change of `APP_KEY`): suppressed
  addresses cannot be added, imported or created through the API; only the person can come back, with a
  confirmed sign-up. Subscriber page: consent history, *download everything we hold* (JSON) and *erase
  personal data*. Decisions: erasure anonymises in place and soft-deletes, so the counts of past messages
  stay; IP and user agent of that person's opens and clicks, their bounces, consents, tags and what the
  audit log said about them are removed. **Still open:** custom fields, segments, subscription-event
  timeline, unsubscribe reason, preference centre, retention rules, privacy modes for tracking.
- 2026-12-03 — **Version history delivered** (the "Draft versions" box of M3, and the template half of
  M4's "template versions" with it, since the mechanism is one): `content_versions`, a history panel in
  the composer, in the template studio and on sent messages (preview, side by side, line difference,
  name, restore, new message from a version), version 1 for every existing template and draft, nightly
  pruning of unnamed versions of messages sent more than 90 days ago (`versions.prune_days`). Decisions:
  saves by one person within 10 minutes fold into one version unless it was named; a restore brings back
  content and audience but not a template's name (it must stay unique); edits made while a message is
  *Ready* are not versions, and what actually goes out is recorded and marked as *sent* when sending
  starts; the history can be read after sending, by whoever may write messages. Not yet: versions in the
  API and in MCP (M8).
- 2026-12-03 — **M2 delivered.** OpenID Connect providers in Settings → Single sign-on (and one from the
  environment, `SSO_OIDC_*`), with presets for Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID and
  Checkin. Decisions taken:
  - An account is found by email only when the provider says the address is verified (or the provider is
    explicitly trusted for it); after that the provider's `sub` is the key.
  - The provider answers for the second factor unless the provider is set to "still ask for ours".
  - "Single sign-on only" leaves passwords and passkeys to Administrators (`/login?local=1`) and switches
    itself off when no provider is usable, so it cannot lock everybody out.
  - Coming back from the provider counts as password confirmation, for people who have no password.
  - ID tokens: RS256/RS384/RS512/PS256/ES256/ES384/EdDSA only; issuer, audience (`azp` with several
    audiences), expiry, nonce and subject are checked; keys are re-fetched at most once a minute when an
    unknown key id shows up. Providers must be on HTTPS (HTTP only on localhost or with
    `SSO_ALLOW_INSECURE_HTTP`).
