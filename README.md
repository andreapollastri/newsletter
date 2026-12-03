# Newsletter System

**Version 3 (in development on the `v3` branch)** — [Changelog](CHANGELOG.md) · [Website & docs](https://newsletter.web.ap.it/)

A complete, self-hosted newsletter system for Laravel. Manage subscribers, campaigns, HTML templates, scheduled sending and tracking from a fast, modern interface; give every person the right role; sign in with a passkey or with your organisation's identity provider. Includes a REST API, OpenAPI documentation, and an MCP server for AI integrations.

![Newsletter dashboard with delivery KPIs and a daily chart of emails sent and opens](docs/images/dashboard.webp)

> Screenshots in this README come from a real local install seeded with `php artisan newsletter:seed-data`.

---

## Table of Contents

- [Features](#features)
- [Screenshots](#screenshots)
- [People, Roles & Permissions](#people-roles--permissions)
- [Sign-in & Security](#sign-in--security)
- [Single Sign-On](#single-sign-on)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Quick Start](#quick-start)
- [Sending Newsletters](#sending-newsletters)
- [Version History](#version-history)
- [Monitoring & Analytics](#monitoring--analytics)
- [Privacy & GDPR](#privacy--gdpr)
- [Rate Limiting](#rate-limiting)
- [REST API](#rest-api)
- [MCP Server (AI Integrations)](#mcp-server-ai-integrations)
- [Testing Tags](#testing-tags)
- [Languages & Time Zones](#languages--time-zones)
- [Public Routes](#public-routes)
- [Scheduled Tasks](#scheduled-tasks)
- [Artisan Commands](#artisan-commands)
- [Updates](#updates)
- [Troubleshooting](#troubleshooting)

---

## Features

| Feature                   | Description                                                                        |
| ------------------------- | ---------------------------------------------------------------------------------- |
| **Subscriber Management** | Import/export CSV, tagging, status management, consent history                     |
| **Campaigns & Messages**  | Campaigns group messages; a composer with rich text, preview and test send         |
| **HTML Templates**        | A code editor with live preview and lint, and placeholders                         |
| **Version History**       | Every saved state of a draft or a template: compare, name, restore                 |
| **Scheduled Sending**     | Automatic delivery from Laravel's scheduler and default queue                      |
| **Full Tracking**         | Unique opens/clicks per send, bounces and unsubscribes                             |
| **Targeting**             | Include and exclude tags, with a live estimated recipients count                   |
| **Dashboard**             | Delivery KPIs and charts, by day in your time zone                                 |
| **Rate Limiting**         | Configurable per-minute, per-hour, and per-day limits                              |
| **Bounce Detection**      | Optional IMAP processing of RFC 3464 delivery reports                              |
| **One-click Unsubscribe** | `List-Unsubscribe` + `List-Unsubscribe-Post` headers (RFC 8058)                    |
| **Roles & Permissions**   | Administrator, Manager, Editor, Analyst, and custom roles from a permission matrix |
| **Sign-in Security**      | Two-factor authentication (TOTP), passkeys, invitations, account suspension        |
| **Single Sign-On**        | OpenID Connect: Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID, Checkin…   |
| **Audit Log**             | Who signed in and who did what, with filters and CSV export                        |
| **Privacy & GDPR**        | Proof of consent, suppression list, data export and erasure per subscriber         |
| **REST API**              | Full CRUD API with Sanctum authentication and OpenAPI docs                         |
| **MCP Server**            | AI integration endpoint for Cursor, Claude Code, and other clients                 |
| **Testing Tags**          | Mark tags as testing to exclude sends from production statistics                   |
| **Languages**             | Italian, English, German, French, Spanish, Portuguese                              |
| **Time Zones**            | Dates stored in UTC, shown in the organisation's or each person's zone             |
| **UTM Tracking**          | Automatic UTM parameters on signed, tracked outbound links                         |
| **Self-updating**         | Nightly updates with a database backup and automatic roll-back                     |
| **Demo Data**             | `newsletter:seed-data` builds a realistic dataset to explore the app               |

---

## Screenshots

| Messages and audiences | Composer |
| --- | --- |
| ![Messages list with audience badges, sends, opens, status and schedule](docs/images/messages.webp) | ![Message composer with rich text, audience and schedule](docs/images/message-recipients.webp) |
| **Email preview** | **Per-message statistics** |
| ![Email preview rendering a message inside its template](docs/images/email-preview.webp) | ![Sent message with sends, opens, clicks, failures, bounces and unsubscribes](docs/images/message-view.webp) |
| **Subscribers** | **API tokens & MCP** |
| ![Subscribers list with statuses, tags, import and export](docs/images/subscribers.webp) | ![API tokens with API and MCP abilities and the MCP endpoint](docs/images/api-tokens.webp) |

---

## People, Roles & Permissions

Every person has one role; a role is a set of permissions. Four roles come with the application and cannot be changed; **Roles** lets Administrators build others from the permission matrix.

| Role              | Description                                                                                        |
| ----------------- | -------------------------------------------------------------------------------------------------- |
| **Administrator** | Everything, including users, roles, single sign-on, settings, the audit log and updates.           |
| **Manager**       | Full operational access: subscribers, tags, campaigns, templates, every message, sending, reports. |
| **Editor**        | Writes **draft** messages in existing campaigns. Cannot send.                                      |
| **Analyst**       | Reads everything and exports reports. Changes nothing.                                             |

### Permission Matrix

| Area                                         | Editor | Analyst | Manager | Administrator |
| -------------------------------------------- | :----: | :-----: | :-----: | :-----------: |
| **Dashboard and reports**                    |   —    |    ✓    |    ✓    |       ✓       |
| **Campaigns** (view)                         |   ✓    |    ✓    |    ✓    |       ✓       |
| **Campaigns** (create/edit/delete)           |   —    |    —    |    ✓    |       ✓       |
| **Messages** (write and delete drafts)       |   ✓    |    —    |    ✓    |       ✓       |
| **Messages** (view sent, schedule and send)  |   —    |  view   |    ✓    |       ✓       |
| **Subscribers, tags, templates**             |   —    |  view   |    ✓    |       ✓       |
| **Suppression list**                         |   —    |    —    |    ✓    |       ✓       |
| **Erase a subscriber's personal data**       |   —    |    —    |    —    |       ✓       |
| **Users, roles, single sign-on, settings**   |   —    |    —    |    —    |       ✓       |
| **API tokens, audit log, updates**           |   —    |    —    |    —    |       ✓       |

Permissions are `area.action` (`messages.send`, `subscribers.erase`, `audit.export`…). The interface hides what a person may not do, and the server refuses it.

### Managing people

Administrators **invite** people from **Users**: name, email, role, language. The person receives a link, valid for 7 days, to choose their own password — nobody types a password for somebody else. Accounts can be **suspended** (signed out at once, API tokens revoked) and reactivated. The last Administrator cannot be demoted, suspended or deleted.

![Users list with roles and sign-in protection](docs/images/users.webp)

The first account is created from the command line and is always an Administrator:

```bash
php artisan newsletter:make-user
```

---

## Sign-in & Security

- **Password** with throttling, and reset by email.
- **Two-factor authentication** with an authenticator app (TOTP) and recovery codes.
- **Passkeys** (WebAuthn): sign in with a fingerprint, a face or a security key.
- **Require a second factor** for everyone from **Settings → Security**: people without one are held on their security page until they set it up.
- **Sessions**: see where you are signed in and sign out everywhere else.
- **Audit log**: sign-ins, failed attempts, lock-outs, changes to second factors and every action on subscribers, messages, templates, users, roles and settings, with who, when and from where. Kept for a configurable number of days (365 by default).

---

## Single Sign-On

**Single sign-on** (Administrators) connects any OpenID Connect provider. Presets fill in the usual values for **Microsoft Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID and [Checkin](https://github.com/andreapollastri/checkin)**; any other provider works from its issuer address.

1. Add a provider and copy its **callback address** (`https://your-app/auth/sso/{name}/callback`) into the provider.
2. Paste the client ID and secret. **Test the connection** reads the provider's configuration without signing anybody in.
3. Decide who gets in: only people who already have an account, or everyone the provider vouches for (optionally limited to email domains), with a role chosen by a groups claim.

Sign-in uses the Authorization Code flow with PKCE; ID tokens are verified against the provider's published keys. An account is matched by email only when the provider says the address is verified, and by the provider's subject from then on. **Single sign-on only** hides passwords and passkeys for everyone but Administrators, who keep them at `/login?local=1` as the way back in.

One provider can also be described in the environment instead of the interface:

```env
SSO_OIDC_NAME="Company login"
SSO_OIDC_ISSUER=https://idp.example.com
SSO_OIDC_CLIENT_ID=
SSO_OIDC_CLIENT_SECRET=
```

---

## Requirements

- PHP 8.4+
- Laravel 13
- Database (SQLite, MySQL 8+, MariaDB 10.11+, or PostgreSQL)
- Queue driver (database, Redis, etc.) with a worker on the **default queue**
- Node.js 22+ (to build the frontend assets, also on the server: every [update](#updates) builds them)
- Git on the server, for [updates](#updates)

---

## Installation

1. **Clone the repository and install dependencies:**

```bash
git clone https://github.com/andreapollastri/newsletter.git newsletter
cd newsletter
composer install
```

1. **Configure the environment:**

```bash
cp .env.example .env
php artisan key:generate
```

1. **Run migrations:**

```bash
php artisan migrate
```

1. **Build frontend assets:**

```bash
npm install
npm run build
```

1. **Create the first user** (if not using seed data). It is always an Administrator:

```bash
php artisan newsletter:make-user
```

1. **Generate API documentation** (optional):

```bash
php artisan l5-swagger:generate
```

1. **Add the scheduler to cron** (see [Scheduled Tasks](#scheduled-tasks)): it sends scheduled messages and, from then on, keeps Newsletter up to date (see [Updates](#updates)).

---

## Configuration

### Mail

Configure your SMTP settings in `.env`:

```env
MAIL_MAILER=smtp
MAIL_HOST=your-smtp-host.com
MAIL_PORT=587
MAIL_USERNAME=your-username
MAIL_PASSWORD=your-password
MAIL_FROM_ADDRESS="newsletter@yourdomain.com"
MAIL_FROM_NAME="${APP_NAME}"
```

### Newsletter

| Variable                           | Description                                 | Default |
| ---------------------------------- | ------------------------------------------- | ------- |
| `NEWSLETTER_TRACKING_ENABLED`      | Enable open/click tracking                  | `true`  |
| `NEWSLETTER_RATE_LIMIT_PER_MINUTE` | Max sends per rolling minute (`0` = no cap) | `0`     |
| `NEWSLETTER_RATE_LIMIT_PER_HOUR`   | Max sends per rolling hour (`0` = no cap)   | `0`     |
| `NEWSLETTER_RATE_LIMIT_PER_DAY`    | Max sends per rolling day (`0` = no cap)    | `0`     |

See [Rate limiting](#rate-limiting) for behaviour and tuning.

### IMAP (Bounce Detection)

Bounce detection is **optional and disabled by default**. It requires an extra Composer package that is not shipped with the app:

```bash
composer require webklex/laravel-imap
```

Then enable and configure IMAP:

```env
NEWSLETTER_IMAP_ENABLED=true
NEWSLETTER_IMAP_HOST=imap.yourdomain.com
NEWSLETTER_IMAP_PORT=993
NEWSLETTER_IMAP_USERNAME=your-username
NEWSLETTER_IMAP_PASSWORD=your-password
NEWSLETTER_IMAP_ENCRYPTION=ssl
NEWSLETTER_IMAP_FOLDER=INBOX
```

When disabled, missing credentials, or without `webklex/laravel-imap`, `newsletter:process-bounces` exits cleanly and does nothing.

How reports are interpreted:

- **Delivery-status notifications (RFC 3464)** — when the report carries `Final-Recipient` / `Action` / `Status` fields (Postfix, Exim, Gmail, Exchange…), only recipients with `Action: failed` bounce. `5.x.x` status codes are **hard** bounces, `4.x.x` are **soft**.
- **Delay warnings** (`Action: delayed`, "Delayed Mail (still being retried)", "Delivery Status Notification (Delay)") are ignored: the MTA is still retrying.
- **Other reports** fall back to keyword detection; your own `MAIL_FROM_ADDRESS` and IMAP username are never treated as bounced recipients.
- The bounce is linked to the original send (tracking URL in the returned message, also when quoted-printable encoded) or to the subscriber's latest send, and any opens/clicks recorded for that send are discarded (mail clients load the tracking pixel of the returned copy).

### API Documentation (Swagger)

To auto-generate the OpenAPI spec on every request in local development:

```env
L5_SWAGGER_GENERATE_ALWAYS=true
```

For production, run `php artisan l5-swagger:generate` during deploy.

---

## Quick Start

1. **Seed demo data** (optional, recommended for a first look):

```bash
php artisan newsletter:seed-data
```

This creates a realistic, reproducible dataset: 400 subscribers (`--subscribers=` to change it) with mixed statuses and tags, three templates and campaigns, six sent messages with opens, clicks, bounces and unsubscribes, plus a scheduled message, drafts and a testing-tag message. All addresses use reserved `example.*` domains. Re-running it is safe, and it refuses to run in `production` unless you pass `--force`.

1. **Start the queue worker:**

```bash
./start-worker.sh
```

Or manually:

```bash
php artisan queue:work --tries=3 --timeout=90
```

1. **Sign in:**

- **URL:** `https://newsletter.test` (Laravel Herd) or `http://localhost:8000`
- **Default credentials** (after seeding): `admin@newsletter.test` / `password`

---

## Sending Newsletters

### Immediate Sending

1. Go to **Campaigns > Messages**
2. Create a new message or select an existing one
3. Set status to **Ready**
4. Click **Send Now**
5. Emails are queued and sent automatically via the queue worker

### Scheduled Sending

1. Create or edit a message
2. Set the **Scheduled Date** field
3. The system sends automatically at the scheduled time (requires cron — see [Scheduled Tasks](#scheduled-tasks))

If a due message matches no confirmed subscriber, it is moved back to **Draft** and every user gets a notification. Sending is idempotent: a subscriber never gets two send rows for the same message, even if sending is triggered twice.

### Audience

- **Tags** — subscribers with **any** of the selected tags receive the message. No tags = all confirmed subscribers.
- **Exclude tags** — subscribers with **at least one** of these tags are removed, even if they match an include tag (e.g. *Customers*, but not *Partners*). A tag cannot be both included and excluded.
- **Estimated recipients** — live count of confirmed subscribers matching the current selection (Managers and Administrators).

### Preview and Test

- **Preview** (messages table, message view/edit pages, templates) renders the saved email inside its template in a sandboxed frame, personalised with your name.
- **Send Test** delivers the message to any address, without tracking, with a `[TEST]` subject prefix.

![Email preview modal](docs/images/email-preview.webp)

### Unsubscribe Headers

Every newsletter carries `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058), so Gmail, Yahoo and Outlook can show their native unsubscribe button. Make sure your MTA DKIM-signs these headers.

### Link Tracking

When tracking is enabled, links are rewritten to `/track/click/{send}` with UTM parameters and a **signature** that binds the destination to the send, so the endpoint cannot be used as an open redirect. Links sent by earlier versions (unsigned) keep working as long as their send row exists. `mailto:`, `tel:` and `#anchor` links are left untouched.

---

## Version History

Every save that changes a **draft message** (subject, body, template, recipients) or a **template** is kept as a version. **History**, in the composer and in the template editor, lists them with author and time and lets you:

- see any version as an email, side by side with the latest, or as a line-by-line difference
- give a version a name ("Approved by legal") so it is never folded into later saves or pruned
- **restore** it — which adds a new version: nothing is ever overwritten — or start a **new message** from it

Saves by the same person within ten minutes fold into one version. When a message is sent, the version that went out is marked; unnamed versions of messages sent more than 90 days ago are pruned every night.

---

## Monitoring & Analytics

- **Dashboard:** Main KPIs plus a daily chart of emails sent and opens, filterable by campaign and period
- **Messages:** Status, audience and send counts per message
- **Message Details:** Sends, opens, clicks, failures, bounces and unsubscribes, plus per-recipient tracking

---

## Privacy & GDPR

- **Proof of consent.** The public form uses a double opt-in and keeps both steps: when and from where the person asked, when and from where they confirmed. People added by hand, by an import or through the API get a consent the organisation vouches for, marked as such. Every withdrawal is recorded with its source (unsubscribe link, a person, the API, a bounce).
- **Suppression list.** Addresses that must never be added or imported again: people who were erased, who complained, or that you put there. Only a keyed hash of each address is stored, so the list can be checked but not read. The interface, the CSV import and the API refuse suppressed addresses; only the person can come back, by subscribing and confirming again.
- **Right of access and portability.** *Download everything we hold* on a subscriber's page gives one JSON file: profile, tags, consents, messages received with opens and clicks, bounces.
- **Right to erasure.** *Erase personal data* removes name, address, tags, consents, bounces, the IP addresses and user agents of opens and clicks, and what the audit log said about the person. The numbers of past messages stay, tied to nobody.
- **One-click unsubscribe** (RFC 8058) in every message.

Exporting and erasing need their own permissions (`subscribers.export`, `subscribers.erase`) and are written to the audit log without the address.

---

## Rate Limiting

Configure how many emails the queue may send using rolling windows (stored in the app cache). Set a variable to **`0`** to turn off that cap; the other caps still apply.

| Env variable                       | Window | Typical use                                                               |
| ---------------------------------- | ------ | ------------------------------------------------------------------------- |
| `NEWSLETTER_RATE_LIMIT_PER_MINUTE` | ~1 min | Burst control; low values cause jobs to `release()` often (short delays). |
| `NEWSLETTER_RATE_LIMIT_PER_HOUR`   | ~1 h   | Provider hourly quotas.                                                   |
| `NEWSLETTER_RATE_LIMIT_PER_DAY`    | ~24 h  | Daily provider caps.                                                      |

**How sending works:** for each queued send, `SendNewsletterEmail` checks **daily**, then **hourly**, then **per-minute** (`App\Services\EmailRateLimiter`). The send proceeds only if it fits under every enabled limit; otherwise the job is **released** with a delay and no quota is consumed for that attempt.

**Throughput:** in practice the **tightest** of your enabled limits dominates (e.g. high hourly but low per-minute still throttles bursts).

**Estimated time:** while a message is in **Sending**, the UI uses the same three env-driven values to approximate completion (`Message::getEstimatedSendTime()`).

**Example** (adjust to your SMTP limits):

```env
NEWSLETTER_RATE_LIMIT_PER_MINUTE=0
NEWSLETTER_RATE_LIMIT_PER_HOUR=1000
NEWSLETTER_RATE_LIMIT_PER_DAY=10000
```

Keeping `PER_MINUTE=0` and using only hourly/daily is a common choice for large campaigns to avoid many small queue delays.

**Queue / worker:** ensure the worker `--timeout` stays a few seconds **below** your database queue `retry_after` (see `config/queue.php`, `DB_QUEUE_RETRY_AFTER`) so jobs are not processed twice.

**Check current counters:**

```bash
php artisan newsletter:rate-limits
```

---

## REST API

The application exposes a full REST API authenticated via **Laravel Sanctum** personal access tokens.

### Authentication

1. Go to **Developers > API tokens** (or navigate to `/api-tokens`)
2. Create a token with the **API** ability enabled
3. Use the token in the `Authorization` header:

```
Authorization: Bearer <your-token>
```

### Endpoints

All endpoints are prefixed with `/api` and require a valid Bearer token with the `api` ability.

| Method   | Endpoint                                       | Description                    |
| -------- | ---------------------------------------------- | ------------------------------ |
| `GET`    | `/api/user`                                    | Authenticated user info        |
| `GET`    | `/api/reports/newsletter`                      | Newsletter report (filterable) |
| `GET`    | `/api/tags`                                    | List all tags                  |
| `POST`   | `/api/tags`                                    | Create a tag                   |
| `GET`    | `/api/tags/{tag}`                              | Show a tag                     |
| `PUT`    | `/api/tags/{tag}`                              | Update a tag                   |
| `DELETE` | `/api/tags/{tag}`                              | Delete a tag                   |
| `GET`    | `/api/subscribers`                             | List subscribers               |
| `POST`   | `/api/subscribers`                             | Create a subscriber            |
| `GET`    | `/api/subscribers/{subscriber}`                | Show a subscriber              |
| `PUT`    | `/api/subscribers/{subscriber}`                | Update a subscriber            |
| `DELETE` | `/api/subscribers/{subscriber}`                | Delete a subscriber            |
| `GET`    | `/api/templates`                               | List templates                 |
| `POST`   | `/api/templates`                               | Create a template              |
| `GET`    | `/api/templates/{template}`                    | Show a template                |
| `PUT`    | `/api/templates/{template}`                    | Update a template              |
| `DELETE` | `/api/templates/{template}`                    | Delete a template              |
| `GET`    | `/api/campaigns`                               | List campaigns                 |
| `POST`   | `/api/campaigns`                               | Create a campaign              |
| `GET`    | `/api/campaigns/{campaign}`                    | Show a campaign                |
| `PUT`    | `/api/campaigns/{campaign}`                    | Update a campaign              |
| `DELETE` | `/api/campaigns/{campaign}`                    | Delete a campaign              |
| `GET`    | `/api/campaigns/{campaign}/messages`           | List messages in a campaign    |
| `POST`   | `/api/campaigns/{campaign}/messages`           | Create a message               |
| `GET`    | `/api/campaigns/{campaign}/messages/{message}` | Show a message                 |
| `PUT`    | `/api/campaigns/{campaign}/messages/{message}` | Update a message               |
| `DELETE` | `/api/campaigns/{campaign}/messages/{message}` | Delete a message               |

### OpenAPI Documentation

Interactive Swagger UI is available at `/api/documentation`. Generate or update the spec with:

```bash
php artisan l5-swagger:generate
```

![Swagger UI for the Newsletter API](docs/images/swagger.webp)

---

## MCP Server (AI Integrations)

The application includes a **Model Context Protocol (MCP)** server that allows AI clients (Cursor, Claude Code, Windsurf, etc.) to interact with your newsletter data.

### Endpoint

```
/mcp/newsletter
```

Authenticated with a Sanctum Bearer token that has the **`mcp`** ability.

### Available Tools

| Tool                           | Description                                                                        |
| ------------------------------ | ---------------------------------------------------------------------------------- |
| `list-campaigns`               | Lists campaigns (all campaigns for managers/administrators; editors see their own) |
| `newsletter-report`            | Delivery report with summary, per-message stats, and daily timeseries              |
| `send-history-analysis`        | Highlights and trends from recent send history                                     |
| `subscriber-insights`          | Audience breakdown by tags and statuses                                            |
| `generate-email-template-html` | Generates responsive HTML email template from a description                        |
| `create-newsletter-message`    | Creates a draft or ready message inside a campaign                                 |

### Prompt

The server ships with a `newsletter-assistant` prompt — a reusable skill template that guides AI assistants through campaign planning, report interpretation, content drafting, and message creation.

### Setup in Your AI Client

1. Create a token under **Developers > API tokens** with the **MCP** ability
2. Configure your AI client to connect to the MCP endpoint with the token as Bearer auth
3. Debug locally with: `php artisan mcp:inspector mcp/newsletter`

### VS Code / Cursor `mcp.json` example (HTTP)

Point the URL at your app’s origin plus `/mcp/newsletter`, and send the Sanctum token in the `Authorization` header:

```json
{
    "mcpServers": {
        "newsletter": {
            "url": "https://your-domain.example/mcp/newsletter",
            "headers": {
                "Authorization": "Bearer YOUR_SANCTUM_TOKEN"
            }
        }
    }
}
```

Replace `your-domain.example` with your deployment host (for local development, something like `http://127.0.0.1:8000/mcp/newsletter`). Replace `YOUR_SANCTUM_TOKEN` with the plaintext token string from the admin panel (treat it like a password).

### Example requests

You can phrase tasks in natural English; the assistant maps them to MCP tools. Examples:

- **Campaigns:** “List all newsletter campaigns.” / “What campaigns do we have?”
- **Delivery stats:** “Give me a newsletter delivery report from **2026-01-01** to **2026-01-31**.” / “Show sends, opens, clicks, and bounces for the last 30 days.”
- **Scoped report:** “Report for the campaign with id **…** between **2026-01-01** and **2026-01-31**.”
- **Narrative summary:** “Summarize send history and highlights for the last quarter.”
- **Audience:** “How many subscribers do we have by status? Which tags have the most subscribers?”
- **HTML:** “Generate a responsive HTML email template for a product launch: hero, short intro, three feature bullets, primary CTA button.”
- **New message:** “Create a **draft** message in the given campaign id, using the given template id, subject **Weekly digest**, HTML body **…**, and the listed tag ids.”

For **send statistics** and **campaign listing**, use a token belonging to a **Manager** or **Administrator** if your organization splits campaign ownership across users; those roles see all campaigns in reports (same idea as the admin panel).

---

## Testing Tags

Tags can be marked as **testing** on the **Tags** page. When a message targets recipients **only** through testing tags:

- Sends are **excluded from dashboard statistics** (emails sent, opens, clicks, bounces, charts)
- After the send completes, per-recipient send rows and related bounces are **removed** from the database
- Testing tags and normal tags **cannot be mixed** on the same message

This allows safe end-to-end testing of the sending pipeline without polluting production metrics.

---

## Languages & Time Zones

The interface speaks six languages: **Italian**, **English**, **German**, **French**, **Spanish**, and **Portuguese**.

- Each person chooses their language on the **Account** page
- Before sign-in, the browser's `Accept-Language` header picks the closest supported language (English otherwise)
- Notifications and invitations are written in the language of who receives them

Dates are **stored in UTC** and shown in a time zone people recognise:

- **Settings → Organisation** sets the zone everybody shares; the nightly update, the backups and the other clock-time jobs follow it
- Each person can keep the organisation's zone, follow their browser, or pick a zone of their own
- A message is scheduled in the zone you choose, and the composer says what that is in the organisation's zone
- Days in the dashboard and in reports are days of the reader's zone

---

## Public Routes

The following routes are available for public use:

| Route                               | Method | Description                                                   |
| ----------------------------------- | ------ | ------------------------------------------------------------- |
| `/subscribe`                        | GET    | Subscription form                                             |
| `/subscribe`                        | POST   | Process subscription (10/min per IP, 5/hour per address)      |
| `/subscribe/confirm/{token}`        | GET    | Confirm subscription (double opt-in)                          |
| `/unsubscribe/{subscriber}`         | GET    | Unsubscribe form                                              |
| `/unsubscribe/{subscriber}`         | POST   | RFC 8058 one-click unsubscribe (no CSRF token, returns `204`) |
| `/unsubscribe/{subscriber}/confirm` | POST   | Confirm unsubscribe                                           |
| `/unsubscribe/test`                 | POST   | One-click target for test sends (no-op, returns `204`)        |
| `/track/open/{send}`                | GET    | Open-tracking pixel                                           |
| `/track/click/{send}`               | GET    | Signed click tracking and redirect                            |

<img src="docs/images/subscribe.webp" alt="Public subscription form" width="420">

---

## Scheduled Tasks

Add the Laravel scheduler to your crontab:

```bash
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
```

| Task                         | Schedule         | Description                                                      |
| ---------------------------- | ---------------- | ---------------------------------------------------------------- |
| `newsletter:send-scheduled`  | Every minute     | Sends messages with scheduled date in the past                   |
| `newsletter:process-pending` | Every 5 minutes  | Re-queues stuck pending sends and completes finished messages    |
| `newsletter:process-bounces` | Every 15 minutes | Processes bounced emails via IMAP (when enabled + package installed) |
| `backup:run`                 | Daily at 03:00   | Runs application backup                                          |
| `backup:clean`               | Daily at 04:00   | Cleans old backups                                               |
| `app:update pending`         | Every minute     | Starts the update an Administrator asked for (see [Updates](#updates)) |
| `app:update apply --auto`    | Daily at `APP_UPDATE_TIME` | Nightly update, while automatic updates are on         |

---

## Artisan Commands

| Command                        | Description                                                        |
| ------------------------------ | ------------------------------------------------------------------ |
| `newsletter:seed-data`         | Seed a realistic demo dataset (`--subscribers=`, `--force`)        |
| `newsletter:send-scheduled`    | Manually trigger scheduled message sending                         |
| `newsletter:process-pending`   | Process pending emails in the queue                                |
| `newsletter:process-bounces`   | Process bounced emails from IMAP                                   |
| `newsletter:rate-limits`       | Display current rate limit status                                  |
| `l5-swagger:generate`          | Generate or update the OpenAPI specification                       |
| `mcp:inspector mcp/newsletter` | Debug the MCP server locally                                       |
| `app:update`                   | Release, channel and updates (see [Updates](#updates))             |

---

## Updates

Newsletter keeps itself up to date. Administrators find **Updates** in the user menu: the installed release and build, the newest one, **Check now**, **Update to …** and **Force update**, the channel and the nightly update, and the log of the last run.

- **Channels**: *Stable* installs the release tags (`2.3.0`; `v2.3.0` and `2.3` count too) and nothing in between; *Beta* follows the head of `main`, for a server you test on.
- **Never backwards**: a build is installed only when it contains the installed one. Back on stable after beta, Newsletter keeps its main build until a release contains it. **Force update** installs the channel's newest build again (or one whose history differs), never an older one.
- **Every night** at `APP_UPDATE_TIME` (04:00 by default) while automatic updates are on; an update asked for on the page starts within a minute. Both run from the scheduler, so the [cron entry](#scheduled-tasks) is required: the page warns when the scheduler has not run in the last few minutes.
- **Safe**: each update backs up the database (`storage/app/updates/backups`, the newest 5 are kept), installs the build, runs `composer install --no-dev`, builds the assets (`npm ci` and `npm run build`), migrates, rebuilds the caches, restarts the queue workers and checks that Newsletter boots. If a step fails, the previous code and the database come back. The log of the last run is on the page and in `storage/app/updates/update.log`.

Two kinds of installation update themselves:

| Installation | How it is updated |
| --- | --- |
| A git checkout (`git clone`, as in [Installation](#installation)) | in place: maintenance mode, checkout of the new build (detached), build, migrations. Tracked files changed by hand stop the update; **Force update** discards them. |
| A release of a deploy: `releases/<x>`, `current`, `shared/` ([Cipi](https://cipi.sh), Deployer) | the new build is cloned into `releases/<build>` next to the running one, shares its `.env` and `storage`, is built and migrated, then `current` points at it; Cipi's workers restart. A later `cipi deploy` keeps working as before. |

The scheduler's user runs the update, so it needs `git`, `composer` and the database client (`mysqldump`/`mysql`, `pg_dump`/`psql`) on its `PATH`, and write access to the application. `public/build` is not committed, so every update builds the assets: `npm` (Node.js 22+) must be on that `PATH` too, or set `APP_UPDATE_NPM` (on Cipi, its own Node build script is used). From the command line:

```bash
php artisan app:update status          # what the last check and the last run said (JSON)
php artisan app:update check           # what the channel would install
php artisan app:update apply [--force] # update now
php artisan app:update channel stable  # or beta
php artisan app:update auto off        # or on
```

| Variable | Default | |
| --- | --- | --- |
| `APP_UPDATES` | on in production | `false` turns updates off |
| `APP_UPDATE_REPOSITORY` | `https://github.com/andreapollastri/newsletter.git` | where builds come from |
| `APP_UPDATE_CHANNEL` | `stable` | the channel until an Administrator picks one |
| `APP_UPDATE_AUTO` | `true` | the nightly update until an Administrator switches it |
| `APP_UPDATE_TIME` | `04:00` | when the nightly update runs |
| `APP_UPDATE_BACKUP` | `true` | the database backup before each update |
| `APP_UPDATE_ASSETS` | `true` | build the assets (`npm`); leave it on, `public/build` is not committed |
| `APP_UPDATE_PHP`, `APP_UPDATE_COMPOSER`, `APP_UPDATE_NPM`, `APP_UPDATE_GIT` | found on the `PATH` | the tools, when the scheduler's `PATH` does not have them |

The installed release is in the `VERSION` file.

### Upgrading from 2.3 to 3.0

A 2.3 installation with automatic updates upgrades **by itself**: everything the upgrade needs runs in `php artisan migrate`. Before it happens you can see what it will touch:

```bash
php artisan newsletter:upgrade --check
```

What the upgrade does, without losing a row:

- **Dates** are converted from Europe/Rome wall-clock time to UTC. The organisation's zone is set to Europe/Rome, so every date reads as before.
- **Roles** become permissions: Editor, Manager and Administrator keep exactly what they could do.
- **Two-factor authentication**: authenticator apps keep working with the same secret. Codes by email no longer exist: whoever used them sets up an authenticator app or a passkey at the next sign-in.
- **Sending** stays on the `newsletters` queue until a worker is seen on the default queue, then moves there and tells the Administrators. `start-worker.sh` listens on both.
- **Templates and drafts** get version 1 of their history; people already confirmed get a consent record marked as *proof not captured*.
- **The old admin panel is removed entirely**: its import/export history tables, the files it exported, its second-factor columns and its notification format.

Administrators find a summary under **Settings → What changed in version 3**. Requirements change too: PHP 8.4 or newer.

### Upgrading from 2.2.0 or earlier

Those versions have no updater: update to 2.3.1 by hand one last time and make sure the [cron entry](#scheduled-tasks) is there. From then on, Newsletter updates itself. On a git checkout:

```bash
git fetch --tags
git checkout 2.3.1
composer install --no-dev
npm ci && npm run build
php artisan migrate --force
php artisan optimize
php artisan queue:restart
```

On Cipi or Deployer, deploy 2.3.0 the way you deployed until now.

---

## Take it to production — cipi.sh

Once your app is ready, deploy it to any Ubuntu VPS with [cipi.sh](https://cipi.sh) — an open-source CLI built exclusively for Laravel.

- Full app isolation — own Linux user, PHP-FPM pool & database per app
- Zero-downtime deploys with instant rollback via Deployer
- Let's Encrypt SSL, Fail2ban, UFW firewall — all automated
- Multi-PHP (7.4 → 8.5), queue workers, S3 backups
- AI Agent ready — any AI with SSH access can deploy & manage your server

```bash
wget -O - https://raw.githubusercontent.com/andreapollastri/cipi/refs/heads/latest/install.sh | bash
```

→ Learn more at [cipi.sh](https://cipi.sh)

---

## Troubleshooting

### Emails not sending

1. Ensure the queue worker is running: `./start-worker.sh` or `php artisan queue:work`
2. Manually process pending: `php artisan newsletter:process-pending`
3. Check the jobs table: `php artisan tinker --execute="DB::table('jobs')->count()"`

### Test email delivery

```bash
php artisan tinker --execute="Mail::raw('Test', fn(\$m) => \$m->to('test@example.com'))"
```

### Verify rate limits

```bash
php artisan newsletter:rate-limits
```

### Frontend changes not visible

Run `npm run build` or `npm run dev` to compile assets.

### Updates not starting

1. The **Updates** page warns when the scheduler has not run in the last few minutes: check the [cron entry](#scheduled-tasks) of the user that runs Newsletter
2. Read the log of the last run on the page, or `storage/app/updates/update.log`
3. A tool not found (`composer`, `npm`, `git`): set `APP_UPDATE_COMPOSER`, `APP_UPDATE_NPM` or `APP_UPDATE_GIT` to its path

### API issues

1. Verify the token is valid: check the **API tokens** page
2. Ensure the token has the correct ability (`api` for REST endpoints, `mcp` for the MCP server)
3. Check the OpenAPI docs at `/api/documentation` for request/response format

---

## License

MIT

---

## Credits

Created by [Andrea Pollastri](https://web.ap.it)
