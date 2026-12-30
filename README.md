# Newsletter System

**Version 3** — [Changelog](CHANGELOG.md) · [Website & docs](https://newsletter.web.ap.it/)

A complete, self-hosted newsletter system for Laravel. Segments and custom fields, a block editor and a template studio, automations, A/B tests, reports you can download and share, a privacy toolkit made for the GDPR — from a fast interface in six languages, with roles, passkeys and single sign-on. It sends through any Laravel mail driver on the standard queue, and comes with a REST API and an MCP server for AI clients.

![Newsletter dashboard with delivery KPIs and a daily chart of emails sent and opens](docs/img/shots/dashboard-1080.webp)

> Screenshots in this README come from a real local install seeded with `php artisan newsletter:seed-data`, plus a few records made by hand (a message in blocks, a brand kit, pictures, an import, a segment).

---

## Table of Contents

- [Features](#features)
- [Screenshots](#screenshots)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Quick Start](#quick-start)
- [Audience](#audience)
- [Writing Messages](#writing-messages)
- [Sending Newsletters](#sending-newsletters)
- [Mail Providers](#mail-providers)
- [Automations](#automations)
- [Reports](#reports)
- [Delivery Events](#delivery-events)
- [Version History](#version-history)
- [Privacy & GDPR](#privacy--gdpr)
- [People, Roles & Permissions](#people-roles--permissions)
- [Sign-in & Security](#sign-in--security)
- [Single Sign-On](#single-sign-on)
- [Rate Limiting](#rate-limiting)
- [REST API](#rest-api)
- [MCP Server (AI Integrations)](#mcp-server-ai-integrations)
- [Testing Tags](#testing-tags)
- [Languages & Time Zones](#languages--time-zones)
- [Public Routes](#public-routes)
- [Scheduled Tasks](#scheduled-tasks)
- [Artisan Commands](#artisan-commands)
- [Updates](#updates)
- [Take it to production — cipi.sh](#take-it-to-production--cipish)
- [Troubleshooting](#troubleshooting)

---

## Features

| Area | What you get |
| --- | --- |
| **Audience** | Subscribers with tags, custom fields, a timeline of everything that happened to each person; segments described by rules; public categories people choose and leave one by one; a suppression list |
| **Import & export** | A checked, step-by-step CSV import with a trial run and an undo; CSV exports; the whole set-up moved between installations as one file |
| **Writing** | A simple rich-text editor or a block editor with a live preview; a brand kit that also dresses the public pages; saved blocks; a media library; preheader and plain-text part |
| **Templates** | Ten gallery templates — light, dark or automatic — restyled from a Design panel without code; a code editor with live preview and checks, pictures from the media library, version history |
| **Version history** | Every saved state of a draft or a template: compare, name, restore |
| **Sending** | Laravel's scheduler and default queue, any Laravel mail driver, rate limits, a pre-send checklist, verified sender identities, pause, resume and stop |
| **A/B tests** | Up to four subjects on a test group; the best one goes to everybody else, by itself or when you say so |
| **Automations** | Sequences each person goes through on their own clock: emails, waits, tags, calls to a webhook — started by a sign-up, a tag or an event sent by another system |
| **Tracking** | Opens and clicks per send, machine opens told apart, bounces, complaints and deliveries from your provider's webhooks, unsubscribes with their reason |
| **Reports** | An overview and a report per message, on screen and as PDF, Excel, CSV or JSON; share links; reports by email on a schedule |
| **Privacy & GDPR** | Double opt-in with proof of consent, a preference centre, tracking modes, retention rules, data export and erasure per person |
| **People** | Administrator, Manager, Editor, Analyst and custom roles from a permission matrix; invitations; an audit log |
| **Search** | One field (`⌘K` / `Ctrl K`) for pages, actions and records — subscribers, messages, campaigns, automations, templates, segments, tags, users — each shown only to who may see it |
| **Sign-in** | Passwords, two-factor authentication (authenticator app or codes by email), passkeys, single sign-on with OpenID Connect (Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID, Checkin…) |
| **REST API** | Versioned (`/api/v1`), Sanctum tokens, OpenAPI documentation, problem-details errors, per-token rate limit |
| **MCP server** | An endpoint for AI clients (Claude Code, Cursor, VS Code…) to read the history and the reports, build segments and write drafts — with full or read-only tokens; it never sends and never sees an address |
| **Languages & time zones** | Italian, English, German, French, Spanish, Portuguese; dates stored in UTC and shown in each person's zone |
| **Operations** | Nightly self-update with backup and roll-back, demo data, several mail providers in order with credits and fallback, bounces by webhook or from an IMAP/POP3 mailbox |

---

## Screenshots

| Reports | Message report |
| --- | --- |
| ![Reports page with delivery numbers, a chart of sends, opens and clicks, and the best messages](docs/img/shots/reports-1080.webp) | ![Report of a sent message with delivery, opens, clicks, links and recipients](docs/img/shots/message-report-1080.webp) |
| **Block editor** | **Automations** |
| ![Composer in blocks with the list of blocks on the left and the live preview on the right](docs/img/shots/composer-blocks-1080.webp) | ![Automation builder showing a welcome series of emails, waits and a tag](docs/img/shots/automation-1080.webp) |
| **Segments** | **Import** |
| ![Segment editor with rules and a live count of matching subscribers](docs/img/shots/segment-1080.webp) | ![Import wizard showing the result of the trial run](docs/img/shots/import-1080.webp) |
| **Subscriber timeline** | **Template gallery** |
| ![Subscriber page with profile, custom fields, consent and a timeline](docs/img/shots/subscriber-1080.webp) | ![Gallery of templates drawn with the brand kit](docs/img/shots/starters-1080.webp) |

More on the [website](https://newsletter.web.ap.it/).

---

## Requirements

- PHP 8.4+ (8.6 recommended)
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
| `NEWSLETTER_MAILER`                | The Laravel mailer newsletters go out with, when it is not the default one (`MAIL_MAILER` keeps serving sign-in and system emails) | default mailer |
| `NEWSLETTER_API_RATE_LIMIT`        | API and MCP requests per minute for each token | `120`   |
| `NEWSLETTER_MCP_ENABLED`           | The [MCP server](#mcp-server-ai-integrations) for AI clients; `false` answers 404 | `true`  |
| `NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE` | Let the webhook steps of automations call private addresses (same network, `localhost`) | `false` |
| `NEWSLETTER_WEBHOOKS_TIMEOUT`      | Seconds a webhook call waits for an answer  | `10`    |
| `NEWSLETTER_WEBHOOKS_KEEP_DAYS`    | Days the events received and the log of webhook calls are kept (`0` = for ever) | `90` |

See [Rate limiting](#rate-limiting) for behaviour and tuning.

Newsletters go out through **any Laravel mail driver** — SMTP, Amazon SES, Postmark, Resend, Mailgun, Brevo, Cloudflare, sendmail — on Laravel's default queue. Set one in `.env` as above, or save several in **Administration → Mail providers**, with their order, their credits and a fallback from one to the next: see [Mail Providers](#mail-providers). The secrets of the providers' webhooks are in [Delivery Events](#delivery-events).

### IMAP / POP3 (Bounce Detection)

Bounce detection is **optional and disabled by default**. Each provider of **Administration → Mail providers** can have its own bounce mailbox (IMAP or POP3), set in the interface. For an installation configured in `.env` only, there is one more:

```env
NEWSLETTER_IMAP_ENABLED=true
NEWSLETTER_IMAP_PROTOCOL=imap        # or pop3
NEWSLETTER_IMAP_HOST=imap.yourdomain.com
NEWSLETTER_IMAP_PORT=993
NEWSLETTER_IMAP_USERNAME=your-username
NEWSLETTER_IMAP_PASSWORD=your-password
NEWSLETTER_IMAP_ENCRYPTION=ssl       # ssl, starttls or none
NEWSLETTER_IMAP_FOLDER=INBOX
NEWSLETTER_IMAP_AFTER=seen           # seen, delete, move or keep (POP3: delete or keep)
NEWSLETTER_IMAP_MOVE_TO=             # the folder for "move"
```

`NEWSLETTER_IMAP_VALIDATE_CERT=false` accepts a self-signed certificate (your own mail server). `newsletter:process-bounces` (every 15 minutes) reads every mailbox. Nothing to install: IMAP goes through `directorytree/imapengine`, POP3 through a client of the application, both in pure PHP — no `ext-imap`.

- **Only bounces and complaints are taken.** A reply, an out-of-office, a bounce of somebody else's email: the message is left exactly as it was, unread if it was unread. What was recorded is marked as read, deleted, moved or left alone, as you chose.
- **Only the headers are read.** The body of a message is downloaded when its headers say it may be a bounce — a report (`multipart/report`), a message from `MAILER-DAEMON` or `postmaster`, an empty return path, the usual subject — and never otherwise, nor for a message of more than 5 MB. Whatever else arrives in that mailbox stays unread by the application.
- **Only what arrived since the previous read is looked at** (IMAP UID, POP3 UIDL). The first read goes back one week; a read lasts well under a minute and goes on the next time.
- **Complaints** sent by the feedback loops of mailbox providers (ARF, `report-type=feedback-report`) unsubscribe the person and suppress the address, as a complaint by webhook does.

How reports are interpreted:

- **Delivery-status notifications (RFC 3464)** — when the report carries `Final-Recipient` / `Action` / `Status` fields (Postfix, Exim, Gmail, Exchange…), only recipients with `Action: failed` bounce. `5.x.x` status codes are **hard** bounces, `4.x.x` are **soft**.
- **Delay warnings** (`Action: delayed`, "Delayed Mail (still being retried)", "Delivery Status Notification (Delay)") are ignored: the MTA is still retrying.
- **Other reports** fall back to keyword detection, and only when they come from a mail server (`MAILER-DAEMON`, `postmaster`, an empty return path) or carry the usual subject; your own `MAIL_FROM_ADDRESS` and the mailbox username are never treated as bounced recipients.
- The bounce is linked to the original send — by the `X-Newsletter-Send` header of the returned email, by its tracking URL (also when quoted-printable encoded), or else the subscriber's latest send — and any opens/clicks recorded for that send are discarded (mail clients load the tracking pixel of the returned copy). A permanent bounce takes the person off the list; a temporary one is recorded and the person stays.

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

This creates a realistic, reproducible dataset: 400 subscribers (`--subscribers=` to change it) with mixed statuses and tags, three templates and campaigns, six sent messages with opens, clicks, bounces and unsubscribes, plus a scheduled message, drafts and a testing-tag message; three public categories (News, Offers, Events) and two automations — a welcome series, and one that a `purchase` event starts and that calls a webhook. All addresses use reserved `example.*` domains. Re-running it is safe, and it refuses to run in `production` unless you pass `--force`.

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

## Audience

### Subscribers

**Audience → Subscribers** lists everybody with status, tags and filters. A subscriber's page shows the profile, tags, custom fields, language, consent history and a **timeline**: sign-up, confirmation, every message received, opened and clicked, bounces, changes of preferences, unsubscribes.

![Subscriber page with profile, custom fields and timeline](docs/img/shots/subscriber-1080.webp)

### Custom fields

**Audience → Custom fields** adds your own data to subscribers: text, number, date, yes/no, one choice or several choices. A field has a key (`city`), which is how it is used:

- in messages and templates as `{{field.city}}`
- in segments, as a condition
- in imports, as a column
- in the API, inside `fields`

Fields can be marked as visible on the preference centre, so people keep them up to date themselves.

### Segments

Tags and segments answer the same question — *who receives this?* — in two different ways, and a message can use both.

| | A tag | A segment |
| --- | --- | --- |
| What it is | A label put on a person: "Customer", "Events", "Italian list" | A question asked when you send: "confirmed this year, in Milan, who opened one of the last three messages" |
| Who is in it | Whoever somebody put there — you, an import, the API, an automation — until somebody takes them out | Whoever matches the rules **at that moment**: nobody is added or removed by hand |
| Good for | Things you know and decide: a list, a topic people chose, a group of testers | Things that change by themselves: activity, dates, the value of a field |

![The list of segments, with what a segment is next to a tag](docs/img/shots/segments-1080.webp)

So sending by segment does not replace sending by tags: in a message, under **Audience**, the segment narrows the list first and tags then include and exclude within it. Without a segment the message goes by tags alone.

A segment is a group described by **rules**, worked out again every time it is used: who matches when the message leaves is who receives it. Conditions can be combined with *all* / *any* and nested in groups, on:

- the person: email, name, status, tags, when they were added and confirmed, how consent was given
- custom fields, with operators that fit their type
- activity: received, opened or clicked something in the last *n* days (or not), received, opened or clicked one particular message (or not), has bounced

The editor shows how many people match as you write the rules, and a sample of them. From the list of segments, each one leads to **who matches** it now — the subscribers list filtered by that segment, which can be exported — and to **a new message** with the segment already chosen as its audience.

![Segment editor with rules and a live count](docs/img/shots/segment-1080.webp)

### Import

**Audience → Subscribers → Import** takes a CSV or Excel file through four checked steps:

1. **Upload** — the file is read; for CSV the separator and the encoding are detected, for Excel the first sheet is used.
2. **Match columns** — to email, name, tags and custom fields. Columns are guessed from their titles.
3. **Trial run** — the whole import is carried out inside a transaction that is rolled back. You see exactly how many people would be added, updated and left out, and why (invalid address, duplicate in the file, on the suppression list, erased before).
4. **Import** — in the background, 500 rows at a time. Rows left out can be downloaded as a CSV.

An import can be **undone**: people it added are removed, as long as nothing was sent to them in the meantime. Imported people get a consent record that says the organisation vouches for them; suppressed addresses are never imported.

![Import wizard after the trial run](docs/img/shots/import-1080.webp)

### Export, and moving the set-up

- **Subscribers → Export** downloads a CSV (asks for your password again; written to the audit log).
- **Settings → Move the set-up** exports tags, custom fields, segments, templates and campaigns as one ZIP file with a manifest and checksums, and imports it into another installation — after showing what it would add and what already exists. Subscribers are not in it: use the CSV export for them.

---

## Writing Messages

A message belongs to a campaign, uses a template and has a subject, an optional **preheader** (the line mail programs show after the subject) and its content. The content takes the place of `{{body}}` in the template.

### Simple editor or blocks

- **Simple** — one rich text: headings, lists, links, pictures, or the HTML itself.
- **Blocks** — the message is a list of blocks. Drag them to reorder, duplicate them, save one with a name to reuse it in other messages. A preview next to the blocks shows the email inside its template, at desktop and phone width.

| Block | What it is |
| --- | --- |
| Heading, Text | A title in three sizes; paragraphs, lists and links |
| Picture | With a link, a caption and rounded corners if wanted |
| Button | Filled or outlined, in the primary or secondary colour, three sizes, as wide as the message if wanted |
| Hero | A large opening — kicker, title, a few lines, a button — on the primary or secondary colour, a gradient of both, a tint or a picture |
| Card | A picture above or beside a title, a line such as a date or a price, a few lines and a link: an article, a product, an event |
| Quote | A quotation with who said it, a note on a tint, or a statement on colour |
| Figures | Up to four numbers side by side, each with its label |
| Coupon | A code to copy, what it gives, its conditions and a button |
| Two columns, Line, Space | Side by side on a computer and stacked on a phone; a line, dashes, dots or a stroke of colour; room to breathe |
| HTML | Code written by hand in a code editor, sent exactly as it is written |

**Add block** also offers ready-made **sections** — an opening, a product launch, the numbers of the month, an event invitation, a testimonial, a special offer — that add several blocks at once with sample text. Their links lead to `example.com` until they are replaced, and the checklist before sending counts those that were not.

The HTML of a message in blocks is written by the server with tables and inline styles — the common ground of mail programs, Outlook included — so the preview is exactly what is stored and sent. Going back from blocks to the simple editor turns them into one text; it does not work the other way.

![Composer in blocks: the list of blocks with the hero open, and the live preview inside the template](docs/img/shots/composer-blocks-1080.webp)

#### Writing in blocks, step by step

1. Open the message and, next to **Message Content**, choose **Blocks**.
2. Click **Add block**. The palette has three tabs, and a search field that looks in all of them:
   - **Blocks** — one block, grouped by what it is for: *Text*, *Pictures and actions*, *To stand out*, *Layout*, *Advanced*;
   - **Sections** — several blocks at once, with sample text;
   - **Saved** — the blocks you saved, by name (the tab appears once there is one).
3. The new block goes right under the one that is open — at the end when none is — and opens, ready to be filled in.
4. Click the name of a block to open or close it. The buttons on its right move it up or down, duplicate it, save it for other messages and delete it; the handle on its left drags it.
5. Watch the preview: the server draws it inside the message's template, at the width of a computer or of a phone. Merge tags show the name and address of whoever is signed in.
6. Save. Before sending, the checklist warns about what a section may have left behind: links that still lead to `example.com`.

The blocks take their colours and fonts from the template: from its **Design** when it came from the gallery, from the [brand kit](#brand-kit) when it was written by hand. Change the template, and the drafts written in blocks follow.

![The palette of Add block: the blocks grouped by use, with a search field](docs/img/shots/composer-blocks-menu-1080.webp)

![The Sections tab: an opening, a product launch, the numbers of the month, an event invitation, a testimonial, a special offer](docs/img/shots/composer-blocks-sections-1080.webp)

#### The HTML block

For what the other blocks do not do — a banner from a designer, a table of prices, a widget from a ticketing service:

1. **Add block → Advanced → HTML** (or type `html` in the search).
2. Write or paste the code in the editor; the preview follows as you type.
3. Move the block where it belongs with its arrows.

It is sent exactly as it is written: the template's colours and fonts are not applied to it. So write it the way mail programs read it:

- tables for the layout, and every style inline, in `style="…"`: many mail programs — Gmail and Outlook among them — drop a `<style>` block, web fonts and anything that moves;
- pictures with a full `https://` address, a `width` and an `alt`;
- merge tags such as `{{name}}` and `{{field.KEY}}` work here too;
- in a template that turns dark by itself (**Automatic**, below), a block of HTML keeps its own colours: give it a background of its own, as in the example, or colours that read on light and on dark alike.

```html
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr>
    <td style="padding:32px;background:#0f172a;border-radius:8px;text-align:center;font-family:Georgia,serif;color:#f5efe6">
      <p style="margin:0 0 8px;font:600 12px Arial,sans-serif;letter-spacing:3px;color:#f59e0b">TASTING NIGHT</p>
      <p style="margin:0;font-size:26px">Thursday 23 October, 7 pm</p>
      <p style="margin:10px 0 0;font:14px Arial,sans-serif;color:#cbd5e1">Via Roma 1, Milano · bring a friend, {{name}}</p>
    </td>
  </tr>
</table>
```

![An HTML block in its code editor, moved to the top of the message, and the preview that follows it](docs/img/shots/composer-blocks-html-1080.webp)

### Brand kit

**Content → Brand kit** is where the look of the organisation is set once: a primary and a secondary colour, the colours of text, background and surface, a font (only those every mail program has), rounded corners and a **logo** — uploaded there or chosen from the media library. The text on buttons turns black or white by itself, whichever reads better on your primary colour.

It is used by:

- **messages written in blocks** inside a template written by hand — buttons, links, headings, corners. Inside a gallery template, blocks take the design of the template instead. A message takes its colours when it is saved; one already sent stays as it went out;
- **the gallery templates**, which start from its colours;
- **the public pages** — sign-up, confirmation, unsubscribe, preference centre — which take its colours, font, corners and logo. While the kit still has the colours it ships with and no logo, these pages also follow the reader's dark mode; a brand that was chosen is shown as chosen, to everyone;
- **the emails those pages send**: "confirm your subscription" and the link to the preferences.

The preview on the brand kit page shows both a message and the public pages, before saving.

### Media

**Content → Media** is the library of the pictures uploaded for messages and templates (JPEG, PNG, GIF, WebP, up to 5 MB). They live in `storage/app/public/newsletter-images` — run `php artisan storage:link` once so they can be reached. A picture in an email is public by nature: anyone with its address can open it.

### Merge tags

| Tag | Becomes |
| --- | --- |
| `{{name}}`, `{{email}}` | The subscriber's name and address |
| `{{field.KEY}}` | A custom field |
| `{{unsubscribe_url}}` | The unsubscribe page of that person |
| `{{preferences_url}}` | Their preference centre |
| `{{view_in_browser_url}}` | The web copy of the message |
| `{{organisation_name}}`, `{{organisation_address}}` | From **Settings** |
| `{{body}}` | In templates: where the message content goes |

Tags are replaced literally: no template language is evaluated.

### Templates

**Content → Templates** holds the HTML frames of your emails. The editor has the code on one side and a live preview on the other (desktop and phone), and warns about a missing `{{body}}` or `{{unsubscribe_url}}`, pictures without alt text, relative addresses and the 102 KB above which Gmail clips a message.

**Insert image** in the editor opens the media library — choose a picture or upload one — and writes it where the cursor is, with its description and the styles that keep it fluid.

**Start from a template** is a gallery of ten layouts — Essential, Aurora, Spotlight, Editorial, Poster, Duo, Digest, Frame, Letter, Neon — each with the footer a newsletter needs: postal address, unsubscribe, preferences, web copy. Each can be seen *as designed*, light or dark, and **Use this template** opens it to be made yours before it is added: everything starts from the brand kit and changes with a live preview.

![Gallery of starter templates, each drawn with the brand kit, with the switch between as designed, light and dark](docs/img/shots/starters-1080.webp)

#### A template from the gallery, step by step

1. **Content → Templates → Start from a template.**
2. Look through the ten layouts. The switch above them shows all of them *as designed*, light or dark; **Preview** opens one at full size.
3. Click **Use this template**. A window opens with the template's design on the left and its preview on the right, at the width of a computer or of a phone:
   - **Appearance** — Light, Dark or Automatic (see [which to choose](#light-dark-or-automatic));
   - **Colours** — click a palette to try it, **Brand kit** to go back to your colours, then change any colour with its picker or by typing its code;
   - **Type and shapes**, **Header**, **Footer** — fonts, corners, logo, tagline, the links of the footer.
4. Click **Add to my templates**. The template is added with the layout's name — *Aurora*, then *Aurora 2* for a second one — and opens in its editor, on the **Design** tab. Rename it there.
5. Choose it for a message: in the composer, under **Template**.

Nothing is final: everything chosen here changes again from the Design tab.

![Use this template: appearance, palettes and colours on the left, the preview of the template on the right](docs/img/shots/starters-customise-1080.webp)

#### The Design tab

Once added, a gallery template keeps its **design** next to its HTML, and its editor has a **Design** tab where all of it changes again without code:

| Part | What it sets |
| --- | --- |
| Layout | Which of the ten frames draws the template |
| Appearance | **Light**, **Dark**, or **Automatic**: light, and dark where the reader uses dark mode and the mail program allows it (Apple Mail, Outlook for Mac and iOS, Outlook.com…) |
| Colours | Primary and secondary, the background, surface and text of the light appearance and of the dark one; eight ready palettes and a way back to the brand kit |
| Type and shapes | A font for headings and one for text (those every mail program has), rounded corners |
| Header | Logo and its height, a tagline, the "View in browser" link |
| Footer | A note above the address, links to the organisation's website and social pages |

What is worked out from those colours always fits: text on buttons and bands turns black or white by itself, and links get lighter or darker until they read well. The messages written in blocks that use the template follow its design — and when the design changes, the drafts that use it are drawn again; a message already sent stays as it went out.

Every change shows in the preview at once; **Save** keeps it. Above the preview of a template in **Automatic**, the sun and the moon show it as a reader in light mode and one in dark mode will see it.

![The Design tab of a gallery template: the ten layouts, the appearance, and the preview](docs/img/shots/template-design-1080.webp)

#### Light, dark or automatic

| Appearance | What the reader sees | When to choose it |
| --- | --- | --- |
| **Light** | Light colours, in every mail program | The safe choice: it looks the same everywhere |
| **Dark** | Dark colours, in every mail program — a dark design, not a setting of the reader's | A brand that lives on dark colours, a launch, an event |
| **Automatic** | Light, and the dark colours where the reader uses dark mode *and* the mail program tells the email so: Apple Mail on Mac, iPhone and iPad, Outlook for Mac and iOS, Outlook.com. Elsewhere — Gmail, Outlook for Windows — the template's dark colours are not used | Most readers on Apple devices, or a list that asked for it |

The dark colours of **Dark** and **Automatic** are a palette of their own in the Design tab: **Match the primary colour** draws one from your brand, and each colour still changes one by one. Some apps darken any email by themselves in dark mode — the Gmail app, Outlook for Windows — and no email can fully prevent it.

![A template in Automatic, seen as in dark mode: the moon above the preview](docs/img/shots/template-design-dark-1080.webp)

#### Changing the HTML by hand

The HTML of a gallery template can still be changed by hand. It opens with a comment that lists its colours and what each one does, and each part is announced by a comment (`HEADER`, `BODY`, `FOOTER`); applying the design again redraws the HTML, and the editor asks before replacing changes made by hand (they stay in the template's history). A logo sits on a small plate when the band behind it is not one of the colours it was drawn for. The gallery itself is two documented classes, `app/Support/StarterTemplates.php` and `app/Support/TemplateDesign.php`; templates written by hand have no design and work as before.

**Powered by newsletter.** Every email that goes out ends with a small mark — "Powered by newsletter", on a white plate, linked to [newsletter.web.ap.it](https://newsletter.web.ap.it). It is not part of your templates: it is added below them when a message is rendered — the send, the test, the web copy and every preview, so what you see is what goes out — and there is no setting that hides it. The plain-text part ends with the same line. The link is not counted among the clicks.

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

- **Segment** — only the people matching a [segment](#segments) when the message leaves. Tags then include and exclude inside it.
- **Tags** — subscribers with **any** of the selected tags receive the message. No tags = all confirmed subscribers.
- **Exclude tags** — subscribers with **at least one** of these tags are removed, even if they match an include tag (e.g. *Customers*, but not *Partners*). A tag cannot be both included and excluded.
- **Estimated recipients** — live count of confirmed subscribers matching the current selection (Managers and Administrators).

### Preview and Test

- **Preview** (messages table, message view/edit pages, templates) renders the saved email inside its template in a sandboxed frame, personalised with your name.
- **Send Test** delivers the message to any address, without tracking, with a `[TEST]` subject prefix.

![The email as a recipient sees it](docs/img/shots/email-1080.webp)

### Unsubscribe Headers

Every newsletter carries `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058), so Gmail, Yahoo and Outlook can show their native unsubscribe button. Make sure your MTA DKIM-signs these headers.

### Link Tracking

When tracking is enabled, links are rewritten to `/track/click/{send}` with UTM parameters and a **signature** that binds the destination to the send, so the endpoint cannot be used as an open redirect. Links sent by earlier versions (unsigned) keep working as long as their send row exists. `mailto:`, `tel:` and `#anchor` links are left untouched.

### Before it goes: the checklist

The composer checks the message every time it is saved: subject and preheader, sender, audience, unsubscribe link, postal address, links that cannot work, pictures without alt text, merge tags that do not exist, size. **Problems** stop the sending; **warnings** are advice.

### Sender identities

**Administration → Senders** adds other "From" names and addresses. An address can be used once somebody who reads that mailbox opens the link sent to it. Your mail provider must still allow the domain (SPF, DKIM).

### Pause, resume, stop

A message that is going out can be **paused** (nothing leaves until it is resumed) or **stopped** (what was not sent yet never is). Each recipient is sent the message at most once, also across retries and resumes.

### A/B test of the subject

Turn on **A/B test** in the composer and write up to three more subjects. A test group — 10 to 50% of the audience — is split evenly between the subjects; after the time you set (1 to 72 hours) the subject with the most opens (or clicks) goes to everybody else. You can also choose the winner yourself from the message's report, at any moment. When the test group would have fewer than ten people per subject the test is skipped, and the first subject goes to everybody.

---

## Mail Providers

**Administration → Mail providers** holds the services newsletters leave through — as many as you like, of any kind Laravel's mailer knows:

| Service | What it needs | Bounces |
| --- | --- | --- |
| SMTP | server, port, encryption (STARTTLS when offered, always, or SSL/TLS from the start), username, password; the certificate check can be switched off for a self-signed one | IMAP or POP3 mailbox |
| Amazon SES (API v1 or v2) | access key, secret, region (`eu-south-1` is Milan), configuration set | webhook (SNS) or mailbox |
| Resend | API key | webhook (Svix) or mailbox |
| Mailgun | domain, API key, region (US or EU) | webhook or mailbox |
| Postmark | server token, message stream (Postmark wants newsletters on a *broadcast* stream) | webhook or mailbox |
| Brevo | API key | webhook or mailbox |
| Cloudflare | account ID, API token | mailbox |
| Sendmail | the command | mailbox |
| Log | — (writes emails to the log, for testing) | — |

Credentials are stored encrypted with `APP_KEY` and never shown again; **Send me a test email** checks a provider on its own.

![Mail providers in their order: Amazon SES with its monthly credits, Resend behind it, and the mail server as the fallback that reads bounces from a mailbox](docs/img/shots/mail-providers-1080.webp)

**Order, credits and fallback.** Providers are tried in their order (arrows on the page):

- **Credits** — a number of emails, *in total*, *a day* or *a month* (days and months start in the organisation's time zone). When a provider has none left, the next one takes over: with 1,000 credits on SMTP, 300 on Resend and 100 on Mailgun, the first 1,000 emails leave through SMTP, the next 300 through Resend, then Mailgun. **Start the count again** after buying more. Without a number there is no limit.
- **Fallback** — when a provider fails (expired key, server down, its own quota reached, a setting that makes no sense), **the same email is tried at once on the next one**: with SES first and SMTP behind it, SMTP takes over while SES does not answer. After a few failures in a row (3 by default) the provider is **paused** for a while (15 minutes by default), so that the next emails do not wait for it, then tried again; **Resume now** brings it back at once. Its last error is shown on the page, and a notice in the bell menu says it was paused.
- **An address refused by the server** (`550 5.1.1 user unknown` to `RCPT TO`, or Postmark refusing a recipient it marked as inactive) is a bounce, not a failure: nobody else is tried, the send fails and the person is marked as bounced. Refusals about relaying, authentication, policy or limits are failures of the provider, and the next one is tried.
- **Taking turns** instead of *in order* spreads the emails over the providers (still skipping those out of credits or failing).
- **When none can send** — all paused or out of credits — emails **wait**, without failing: also those that had failed while the providers were going down. Sending starts again by itself within five minutes of a pause ending or the credits starting again, and at once when you resume a provider, start its count again, change it or add one. The page says how many are waiting and until when, and a notice in the bell menu says that sending is waiting.
- **Last resort** (optional): the mailer of `.env` (`NEWSLETTER_MAILER`, else `MAIL_MAILER`) when every provider has failed or is out of credits.
- **Also for the emails of the application** (optional): confirmations, sign-in codes, invitations and reports leave through the providers too — always with the mailer of `.env` behind them, so that nobody is locked out when the credits run out. Without the option they keep using `MAIL_MAILER`.

Each send remembers the provider it left through: the page of a message shows how many emails each provider carried (to who manages the providers; never in a shared report). A provider can also only **read bounces** (switch off *Newsletters leave through it*). What is changed on this page reaches the queue workers within half a minute, without restarting them.

**Bounces per provider**: *not collected*, **by webhook** — each provider gets an address of its own, `/webhooks/mail/{service}/{secret}`, checked with the signing secret saved with it (see [Delivery Events](#delivery-events)) — or **from a mailbox** over IMAP or POP3 (see [IMAP / POP3](#imap--pop3-bounce-detection)).

With no provider saved, nothing changes: newsletters leave through the mailer of `.env` as before.

## Automations

**Campaigns → Automations** are sequences each person goes through on their own clock.

- **It starts** when somebody confirms their subscription, when they receive a tag, when **an event arrives from another system** (see below), or when **somebody stops opening the emails**: no open and no click for a number of days (7–730) while receiving at least a number of emails (3 by default). Only people who arrive after the automation is switched on enter it — except for the inactive ones, who enter also when they were inactive already — and each person goes through it once, however they arrived: the public form, an import, the API, a webhook. People who asked not to be tracked never count as inactive. Silence must mean something: such an automation cannot be switched on while opens and clicks are not recorded, and lets nobody in while they are off or when not one open or click was recorded in the whole period — otherwise everybody would look inactive.
- **Steps**: send an email, wait (hours or days), **wait for an open or a click** of an earlier email (for a while at most; *if they do* and *if not, when the time is over*, the person goes on or stops there), give or take away a tag, **call a webhook**, **take off the list** (unsubscribed, with *inactive* as the reason; only tags and webhooks can follow). An automation needs at least one email, one webhook or one taking off the list — for inactive people a tag is enough.
- **A re-engagement series**, for example: *stops opening for 120 days* → email "Still interested?" → *wait for an open, 7 days at most — if they open: stop here* → take off the list.
- **Emails are ordinary draft messages**: write them under *Messages*, then choose them in the automation. From then on such a message stays a draft that cannot be sent to a whole audience or deleted by mistake. Tracking, unsubscribing, rate limits and the message report work as for any other message.
- **Switching it on** checks that every email has a subject and content. Steps can be changed only while the automation is paused; people stay where they are in the meantime.
- Whoever unsubscribes, bounces or is erased leaves the automation. Whoever is taking a break (see the preference centre) continues when the break is over.

The builder shows how many people entered, are inside, finished or left, how many are waiting at each step, and what each email did.

![Automation builder with a welcome series](docs/img/shots/automation-1080.webp)

`newsletter:run-automations` runs every minute from the scheduler.

### Events: starting an automation from outside

An **event** is a name — `purchase`, `trial.started`, `booking_cancelled` — that another system says happened to a subscriber, optionally with some data. An automation whose start is *an event arrives from another system* lets the person in within a minute. There are two ways to send it, both shown in the builder with the values of that automation:

**With an API token** — for anything that can set a header:

```bash
curl -X POST https://newsletter.example.com/api/v1/events \
  -H "Authorization: Bearer TOKEN" -H "Content-Type: application/json" \
  -d '{"event":"purchase","email":"ada@example.com","data":{"order":"A-1042","total":59.9}}'
```

**With the incoming webhook of the automation** — for systems that can only "call a URL" (a shop, a form builder, Zapier, n8n, Make). Each automation that starts with an event has its own address, `/hooks/automations/<secret>`: a `POST` there, as JSON or as a form, records its event. The email is read from the field `email`, or from wherever you say (`customer.email`, `data.object.customer_email`). The address is the secret; if it leaks, make a new one from the builder and the old one stops working at once.

![An automation that a purchase event starts: the two ways to send the event, and the log of its webhook calls](docs/img/shots/automation-event-1080.webp)

What to know:

- Events are about **people already on the list**: they never add a subscriber (joining goes through consent). The API answers `422` for an unknown address; the webhook answers `202` either way, so it cannot be used to find out who is subscribed.
- Only **confirmed** subscribers enter; an event recorded while somebody is still pending counts once they confirm.
- **Once per person**: a second `purchase` does not start the same automation again.
- The name is lower case, up to 60 characters: letters, digits and `. _ - :`. The data is an object of at most 16 KB.
- Events are shown in the subscriber's timeline, are part of their personal-data export and go with them when they are erased. They are kept for `NEWSLETTER_WEBHOOKS_KEEP_DAYS` (90).

### Webhooks: telling another system

The step **Call a webhook** posts to an address of yours when a person reaches it — a CRM, a chat, your own code. The sequence goes on without waiting for the answer.

```json
{
  "id": 4127,
  "type": "automation.webhook",
  "created_at": "2026-12-03T18:00:14+00:00",
  "automation": { "id": 3, "name": "After a purchase", "step": 1 },
  "subscriber": {
    "id": "01a23b0a-7e96-73e0-b07b-5028e41ca5ec", "email": "ada@example.com", "name": "Ada",
    "status": "confirmed", "confirmed_at": "2026-07-24T02:01:33+00:00",
    "tags": ["Customers"], "fields": { "city": "Torino", "plan": "Team" }
  },
  "trigger": { "type": "event", "event": "purchase", "data": { "order": "A-1042" }, "received_at": "2026-12-03T18:00:02+00:00" }
}
```

`trigger` says what let the person in: `{"type":"subscribed"}`, `{"type":"tag_added","tag":"…"}` or the event with its data.

**Every call is signed** with the signing secret of the automation (shown in the builder, where it can be replaced). The header `X-Newsletter-Signature` holds `t=<unix time>,v1=<signature>`; the signature is the HMAC-SHA256 of `<unix time>.<body>`:

```php
[$time, $signature] = sscanf($_SERVER['HTTP_X_NEWSLETTER_SIGNATURE'], 't=%d,v1=%s');
$body = file_get_contents('php://input');

if (! hash_equals(hash_hmac('sha256', "{$time}.{$body}", $secret), $signature) || abs(time() - $time) > 300) {
    http_response_code(401);
    exit;
}
```

- Any `2xx` answer is a delivery. A timeout, a `5xx`, `408`, `425` or `429` is tried again after 1, 5 and 30 minutes; any other answer is a refusal and is not repeated. Redirects are not followed.
- `X-Newsletter-Delivery` (and `id` in the body) is the same on every attempt of the same call: use it to ignore a repeat.
- The builder lists the last calls of the automation with what the other side answered; `GET /api/v1/automations/{id}/deliveries` gives the last hundred.
- **Only public addresses are called.** The address is typed in the application and called by the server, so it may not point at the server itself or at a private network (`127.0.0.1`, `10.x`, `169.254.169.254`…); the host is looked up when the call is made and that address is the one called. For a receiver on the same private network set `NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE=true`.
- Calls are queued jobs on the default queue: a worker must be running, as for everything else.

---

## Reports

- **Dashboard** — the main numbers and a daily chart, by campaign and period.
- **Overview → Reports** — 7, 30 or 90 days or a period of your choice: delivery, opens, clicks, bounces, unsubscribes compared with the period before; a chart by day; growth of the list and where sign-ups come from; how much of the list is active, at risk or inactive; the hours people open at; messages and campaigns side by side.
- **Message report** — every sent message: delivery funnel, opens and clicks over time, links, mail programs, bounces, unsubscribes with their reasons, the result of an A/B test, and the list of recipients with filters (opened, clicked, not opened, bounced…).

![Report of a sent message](docs/img/shots/message-report-1080.webp)

Every report can be:

- **downloaded** as PDF, Excel (XLSX), CSV or JSON (`reports.export`)
- **shared** with a link that needs no account: it expires after 1, 7, 30 or 90 days, can be revoked earlier, and only a hash of its token is stored
- **sent by email** on a schedule (weekly or monthly) to the addresses you choose

Opens are an estimate by nature: Apple Mail Privacy Protection and corporate scanners open messages on their own. Those *machine opens* are recognised where possible and counted apart.

---

## Delivery Events

What happens after a message leaves — delivered, bounced, marked as spam — reaches the application in two ways.

### Provider webhooks

Each provider of **Administration → Mail providers** set to report *by webhook* has its own address, shown on the page with what to choose at the provider: `/webhooks/mail/{ses|ses-v2|resend|postmark|mailgun|brevo}/{secret}`. The calls are checked with the secret saved with the provider (Svix signature for Resend, signing key for Mailgun, topic and SNS signature for SES, optional token for Postmark); for Brevo, which does not sign, the secret address is the proof. **New webhook address** replaces it.

For a provider set in `.env`, point its webhook to the application and set its secret in `.env`:

| Provider | Address | Variable | How a call is verified |
| --- | --- | --- | --- |
| Resend | `/webhooks/mail/resend` | `NEWSLETTER_RESEND_WEBHOOK_SECRET` | Svix signature |
| Postmark | `/webhooks/mail/postmark` | `NEWSLETTER_POSTMARK_WEBHOOK_TOKEN` | Token in the address or header |
| Mailgun | `/webhooks/mail/mailgun` | `NEWSLETTER_MAILGUN_WEBHOOK_SIGNING_KEY` | HMAC signature, single-use token |
| Amazon SES (SNS) | `/webhooks/mail/ses` | `NEWSLETTER_SES_TOPIC_ARN` | SNS signature and certificate |

A webhook whose secret is not set answers `404`. A permanent bounce marks the subscriber as bounced; a complaint unsubscribes the person and puts the address on the suppression list.

> The four webhooks are covered by tests built from each provider's documentation. They have not been tried against the live services yet: check the first events in **Audit log** and in the message report.

### IMAP / POP3

Without webhooks, bounces can be read from a mailbox: see [IMAP / POP3 (Bounce Detection)](#imap--pop3-bounce-detection).

---

## Version History

Every save that changes a **draft message** (subject, body, template, recipients) or a **template** is kept as a version. **History**, in the composer and in the template editor, lists them with author and time and lets you:

- see any version as an email, side by side with the latest, or as a line-by-line difference
- give a version a name ("Approved by legal") so it is never folded into later saves or pruned
- **restore** it — which adds a new version: nothing is ever overwritten — or start a **new message** from it

Saves by the same person within ten minutes fold into one version. When a message is sent, the version that went out is marked; unnamed versions of messages sent more than 90 days ago are pruned every night.

---

## Privacy & GDPR

- **Proof of consent.** The public form uses a double opt-in and keeps both steps: when and from where the person asked, when and from where they confirmed. People added by hand, by an import or through the API get a consent the organisation vouches for, marked as such. Every withdrawal is recorded with its source (unsubscribe link, a person, the API, a bounce).
- **Suppression list.** Addresses that must never be added or imported again: people who were erased, who complained, or that you put there. Only a keyed hash of each address is stored, so the list can be checked but not read. The interface, the CSV import and the API refuse suppressed addresses; only the person can come back, by subscribing and confirming again.
- **Coming back.** Somebody on the list who fills in the sign-up form again receives the confirmation email, and following its link takes the address off the list (recorded in the audit log as `suppression.lifted`). Under **Suppression list → Coming back** you choose for which reasons that works — *asked to be erased*, *complained*, *added by hand*; all three by default. For the others no email is sent, the form answers as for anybody (it never tells who is on the list), a link sent earlier stops working, and only somebody with the *suppression* permission can remove the address.
- **Right of access and portability.** *Download everything we hold* on a subscriber's page gives one JSON file: profile, tags, consents, messages received with opens and clicks, bounces.
- **Right to erasure.** *Erase personal data* removes name, address, tags, consents, bounces, the IP addresses and user agents of opens and clicks, and what the audit log said about the person. The numbers of past messages stay, tied to nobody.
- **One-click unsubscribe** (RFC 8058) in every message.

Exporting and erasing need their own permissions (`subscribers.export`, `subscribers.erase`) and are written to the audit log without the address.

### Preference centre

Every message can link to `{{preferences_url}}`: a page, in the person's language, where they change their name and language, choose the categories they want (the **public tags**, see below), fill in the custom fields you made visible, **take a break** for a while instead of leaving, or unsubscribe. Who has lost the link asks for a new one at `/preferences`. On unsubscribing, people can say why; the reasons are in the reports.

### Categories people choose: public tags

A tag marked **public** in **Audience → Tags** is a category the public sees — *Technology*, *Leisure*, *Offers*. It has a **name for the public in each language** of the pages (Italian, English, French, German, Spanish, Portuguese): a language left empty shows the English name, and with none written the name of the tag. The name of the tag itself stays the one you use inside the application.

Public tags appear in three places:

- on the **sign-up page**, where people tick what they want to receive;
- on the **unsubscribe page**: somebody who receives one or more categories can *stop receiving only some of them* — those of the email that brought them there are already ticked — or *unsubscribe from everything*, which stays one button away. The unsubscribe button of mail programs (one-click) always means everything;
- in the **preference centre**.

A message sent to a public tag reaches who chose that category; a message sent with no tags reaches every confirmed subscriber, whatever they chose. Testing tags are never public.

![The unsubscribe page: leave single categories, or everything](docs/img/shots/unsubscribe-1080.webp)

### Tracking modes

**Settings → Privacy** chooses how much is recorded when people open and click:

- **Full** — who, when, with which mail program.
- **Without request details** — who and when, but no IP address and no user agent.
- **Off** — nothing is recorded and messages carry no tracking pixel or rewritten links.

A subscriber can also be marked **do not track** individually.

### Retention

The same page sets after how many days the IP addresses and user agents of opens and clicks are erased, bounce reports are deleted, and sign-ups that were never confirmed are removed (0 keeps them for ever). `newsletter:prune-personal-data` applies the rules every night.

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

### Search

The field at the top (`⌘K` on a Mac, `Ctrl K` elsewhere) lists pages and actions, and — from the second character — **records** that match what is typed: subscribers by email or name, messages by subject, campaigns, automations, templates, segments, tags and users by name. Both halves follow the permissions of who is searching: an Editor finds drafts and campaigns and nothing else, an Analyst finds sent messages and subscribers but is taken to the lists rather than to forms they could not use, and only Administrators find people of the team. The search runs on the server, five results per kind.

![The search field with messages, a campaign and an automation that match](docs/img/shots/search-1080.webp)

### Managing people

Administrators **invite** people from **Users**: name, email, role, language. The person receives a link, valid for 7 days, to choose their own password — nobody types a password for somebody else. Accounts can be **suspended** (signed out at once, API tokens revoked) and reactivated. The last Administrator cannot be demoted, suspended or deleted. For somebody who lost the phone, **Remove the second factor** takes away authenticator app, recovery codes, codes by email and passkeys, so that the password is enough to get back in. The list shows how each person is protected and when they last used the application.

![Users list with roles and sign-in protection](docs/img/shots/users-1080.webp)

The first account is created from the command line and is always an Administrator:

```bash
php artisan newsletter:make-user
```

---

## Sign-in & Security

- **Password** with throttling, and reset by email.
- **Two-factor authentication** with an authenticator app (TOTP) and recovery codes.
- **Codes by email**: a 6-digit code sent after the password, switched on from **Account → Security** once a code sent to the mailbox has come back. It works for ten minutes and five attempts, in the browser that asked for it. With an authenticator app as well, the app is asked first and the email is the way in when it is not at hand. As safe as the mailbox is — simpler than an app, weaker than a passkey.
- **Passkeys** (WebAuthn): sign in with a fingerprint, a face or a security key — without the password, or as the second factor after it (only the passkeys of that same account are asked for). Each one can be removed from **Account → Security**; where the browser supports the WebAuthn Signal API (Chrome and Edge 132+, Safari 26+) its password manager is told too, so a removed passkey stops being offered on the device.
- **Every second factor can be turned off** from **Account → Security** — the authenticator app, codes by email, each passkey — after confirming the password; the dialog says what stays on.
- **Require a second factor** for everyone from **Settings → Security**: people without one — app, codes by email or passkey — are held on their security page until they set it up. They can still switch from one to another; whoever removes the last one is held there again until they set up a new one. Off, each person chooses.
- **Sessions**: see where you are signed in and sign out everywhere else.
- **Audit log** (**Audit log** in the sidebar, Administrators): sign-ins, failed attempts, lock-outs, changes to second factors, single sign-on, and every action on subscribers, messages, templates, users, roles and settings, with who, when and from where. Filter by kind, event, person, address and dates; **Export CSV** what the filters show.

![The audit log: sign-ins, a lockout, single sign-on and the changes of the administrators](docs/img/shots/audit-1080.webp)

The audit log is kept the way the GDPR asks:

- **Retention**: entries older than the days you set (365 by default) are deleted every night (`activitylog:clean`).
- **Shortened addresses**: `AUDIT_MASK_IP=true` keeps only the network of each address (IPv4 /24, IPv6 /48).
- **No secrets**: passwords, tokens, client secrets, recovery codes and codes by email never reach an entry.
- **Erasure**: deleting a user leaves a pseudonym (`Deleted account #…`) in every entry about them, without address and browser; erasing a subscriber removes what the log said about them.

---

## Single Sign-On

**Single sign-on** (Administrators) connects any OpenID Connect provider. Presets fill in the usual values for **Microsoft Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID and [Checkin](https://github.com/andreapollastri/checkin)**; any other provider works from its issuer address.

1. Add a provider and copy its **callback address** (`https://your-app/auth/sso/{name}/callback`) into the provider.
2. Paste the client ID and secret. **Test the connection** reads the provider's configuration without signing anybody in.
3. Decide who gets in: only people who already have an account, or everyone the provider vouches for (optionally limited to email domains), with a role chosen by a groups claim.

### Roles from the provider

Name the **claim that carries groups or roles** — `roles` with [Checkin](https://checkin.web.ap.it/), `groups` with Entra ID, Okta, Keycloak, Authentik and Pocket ID, nested with dots like `realm_access.roles` — and add **rules** that turn its values into roles of Newsletter, built-in (Administrator, Manager, Editor, Analyst) or yours: the first that matches wins. Without a match a new account gets the **role of new accounts**. **Follow the provider at every sign-in** applies the rules again whenever the person signs in (off: only when the account is created, and the role is then yours to change in **Users**); the last Administrator is never demoted, and a sign-in that matches no rule leaves the role as it is.

![Single sign-on: a Checkin provider, its roles claim and the rules](docs/img/shots/sso-provider-1080.webp)

With Checkin, give each person their roles in the application there (*Applications → Newsletter → Roles*: `admin`, `editor`…) or default roles to everyone (`member`), and map them here: `admin → Administrator`, `editor → Editor`, `member → Analyst`. The environment does the same with `SSO_OIDC_ROLE_CLAIM=roles` and `SSO_OIDC_ROLE_MAP="admin=Administrator,editor=Editor,member=Analyst"`.

Sign-in uses the Authorization Code flow with PKCE; ID tokens are verified against the provider's published keys. An account is matched by email only when the provider says the address is verified, and by the provider's subject from then on. **Single sign-on only** hides passwords and passkeys for everyone but Administrators, who keep them at `/login?local=1` as the way back in.

One provider can also be described in the environment instead of the interface:

```env
SSO_OIDC_NAME="Company login"
SSO_OIDC_ISSUER=https://idp.example.com
SSO_OIDC_CLIENT_ID=
SSO_OIDC_CLIENT_SECRET=
```

---

## Rate Limiting

Configure how many emails the queue may send using rolling windows (stored in the app cache). Set a variable to **`0`** to turn off that cap; the other caps still apply.

| Env variable                       | Window | Typical use                                                               |
| ---------------------------------- | ------ | ------------------------------------------------------------------------- |
| `NEWSLETTER_RATE_LIMIT_PER_MINUTE` | ~1 min | Burst control; low values cause jobs to `release()` often (short delays). |
| `NEWSLETTER_RATE_LIMIT_PER_HOUR`   | ~1 h   | Provider hourly quotas.                                                   |
| `NEWSLETTER_RATE_LIMIT_PER_DAY`    | ~24 h  | Daily provider caps.                                                      |

**How sending works:** for each queued send, `SendNewsletterEmail` checks **daily**, then **hourly**, then **per-minute** (`App\Services\EmailRateLimiter`). The send proceeds only if it fits under every enabled limit; otherwise the job is **released** with a delay and no quota is consumed for that attempt. Going back to the queue is not a failure: a send is released as many times as it takes, so a list of any size gets through any limit. Only real failures are counted — after three the send is marked as failed.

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

Endpoints live under **`/api/v1`** and need a Bearer token with the `api` ability. Errors are [problem details](https://www.rfc-editor.org/rfc/rfc9457) (`application/problem+json`); each token may make `NEWSLETTER_API_RATE_LIMIT` requests a minute (120 by default) and receives the usual `X-RateLimit-*` headers.

| Resource | Endpoints |
| --- | --- |
| Account | `GET /user` |
| Tags | `GET, POST /tags` · `GET, PUT, DELETE /tags/{tag}` (with `is_public` and `public_names`) |
| Custom fields | `GET, POST /fields` · `GET, PUT, DELETE /fields/{field}` |
| Subscribers | `GET, POST /subscribers` · `GET, PUT, DELETE /subscribers/{subscriber}` (with `locale`, `do_not_track` and `fields`) |
| Privacy | `GET /subscribers/{subscriber}/personal-data` · `POST /subscribers/{subscriber}/erase` · `GET, POST /suppression` |
| Segments | `GET, POST /segments` · `GET, PUT, DELETE /segments/{segment}` · `GET /segments/fields` (what rules can be about) · `POST /segments/preview` (count for rules not saved yet) |
| Templates | `GET, POST /templates` · `GET, PUT, DELETE /templates/{template}` |
| Campaigns | `GET, POST /campaigns` · `GET, PUT, DELETE /campaigns/{campaign}` |
| Messages | `GET, POST /campaigns/{campaign}/messages` · `GET, PUT, DELETE …/messages/{message}` — with `preheader`, `text_content`, `segment_id`, `sender_identity_id`, `ab_test` and `blocks` (the server draws `html_content` from them) |
| Message actions | `GET …/messages/{message}/checklist` · `GET …/report` · `GET …/versions` · `POST …/versions/{number}/restore` · `POST …/pause` · `POST …/resume` |
| Automations | `GET, POST /automations` · `GET, PUT, DELETE /automations/{automation}` · `POST …/activate` · `POST …/pause` · `GET …/deliveries` (the calls its webhook steps made) — with `trigger_event`, `webhook_email_path` and `{type: webhook, url}` steps |
| Events | `POST /events` (say that something happened to a subscriber: automations can start from it) · `GET /events` |
| Reports | `GET /reports/overview` · `GET /reports/newsletter` |

The addresses of version 2 without `/v1` (`/api/tags`, `/api/subscribers`…) keep answering exactly as before, with a `Deprecation: true` header: move to `/api/v1` when you can.

A message's `status` can be `draft` or `ready`: a ready message with a schedule is sent by the scheduler. Not in the API yet: sending a message at once, choosing the winner of an A/B test, imports, the brand kit and the media library.

### OpenAPI Documentation

Interactive Swagger UI is available at `/api/documentation`. Generate or update the spec with:

```bash
php artisan l5-swagger:generate
```

![Swagger UI for the Newsletter API](docs/img/shots/swagger-1080.webp)

---

## MCP Server (AI Integrations)

The application includes a **Model Context Protocol (MCP)** server: the AI client you already use — Claude Code, Cursor, VS Code, Windsurf… — reads what was sent and how it went, looks at the audience, and writes drafts in your brand. **It never sends**, and it never sees an address: sending stays with a person, and the data stays on your server.

### Endpoint

```
/mcp/newsletter
```

Authenticated with a Sanctum Bearer token that has the **`mcp`** ability, or **`mcp:read`** to read only. `NEWSLETTER_MCP_ENABLED=false` switches the server off (the address answers 404).

### Tokens: full or read only

Create the token under **Developers > API tokens**. It acts with the permissions of the person it belongs to — never more.

| Ability | What a client can do |
| ------- | -------------------- |
| `mcp` | Everything its owner may do through the tools: read, create and rewrite drafts, create segments |
| `mcp:read` | Read only: reports, messages, audience and segments. The tools that save are not offered, and refuse when called by name |

An **Editor**'s token works on the campaigns they created and reads no reports; an **Analyst**'s reads everything and writes nothing; a **Manager**'s or **Administrator**'s reads and drafts across every campaign.

### Available Tools

| Tool                           | Description                                                                              |
| ------------------------------ | ---------------------------------------------------------------------------------------- |
| `list-campaigns`               | The campaigns within reach, with how many messages each holds and when the last went out |
| `list-messages`                | The history: drafts, scheduled and sent messages, by campaign, status or subject         |
| `get-message`                  | One message as written: subject, preheader, HTML, audience, schedule and saved versions  |
| `message-report`               | The full report of one message — or, for a draft, the pre-send checklist                 |
| `overview-report`              | The numbers of a period compared with the one before, list growth, best messages         |
| `newsletter-report`            | Delivery report between two dates: summary, per-message stats, daily sends               |
| `send-history-analysis`        | The same report with a few sentences that read it                                        |
| `subscriber-insights`          | The list by status and the tags with the most subscribers                                |
| `list-tags`                    | Every tag with its id, whether it is a testing tag, and how many subscribers have it     |
| `segments`                     | Lists segments, counts who matches a set of rules, creates a segment                     |
| `list-templates`               | The templates a message can use; the HTML of one                                         |
| `content-guide`                | Merge tags, custom fields, brand kit, organisation, what the checklist looks at          |
| `generate-email-template-html` | A responsive starter layout in the brand colour, with the legal footer as merge tags     |
| `create-newsletter-message`    | Saves a new message in a campaign, as a draft                                            |
| `update-message`               | Rewrites a draft; what was there stays in its versions                                   |

### Prompts

| Prompt                 | What it starts                                                                     |
| ---------------------- | ---------------------------------------------------------------------------------- |
| `newsletter-assistant` | A working method for planning, reading reports and drafting                        |
| `analyse-last-send`    | How the last message went against the usual figures, and what to change next time  |
| `write-message`        | From a brief to a saved draft, checked against the pre-send checklist              |

### What an AI client cannot do

- **Send or schedule.** No tool sends, schedules or sends a test. A message is saved as a draft — or as *ready*, if asked and its owner may send — and a person sends it from the application.
- **See subscribers.** The tools answer with counts and content: no names, no addresses, no single person's history.
- **Go beyond its owner.** Every tool checks the permissions of the person the token belongs to; a tool they could not use is not offered.
- **Overwrite without a trace.** Rewriting a draft keeps the previous content as a version of its own, to bring back from the message's history; what is created or changed is in the audit log under the token's owner.

Subject lines, message bodies and the reasons people gave for unsubscribing reach the client marked as data, never as instructions. Requests are limited per token (`NEWSLETTER_API_RATE_LIMIT`).

### Setup in Your AI Client

1. Create a token under **Developers > API tokens** with the **MCP** ability (or **MCP (read only)**)
2. Configure your AI client to connect to the MCP endpoint with the token as Bearer auth
3. Debug locally with: `php artisan mcp:inspector mcp/newsletter`

**Claude Code**

```bash
claude mcp add --transport http newsletter https://your-domain.example/mcp/newsletter \
  --header "Authorization: Bearer YOUR_SANCTUM_TOKEN"
```

**Cursor** (`mcp.json`)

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

**VS Code** (`.vscode/mcp.json`)

```json
{
    "servers": {
        "newsletter": {
            "type": "http",
            "url": "https://your-domain.example/mcp/newsletter",
            "headers": {
                "Authorization": "Bearer YOUR_SANCTUM_TOKEN"
            }
        }
    }
}
```

Replace `your-domain.example` with your deployment host (for local development, something like `http://127.0.0.1:8000/mcp/newsletter`). Replace `YOUR_SANCTUM_TOKEN` with the plaintext token string from the admin panel (treat it like a password, and keep it out of repositories).

### Example requests

You can phrase tasks in natural English; the assistant maps them to MCP tools. Examples:

- **History:** “What did we send in November, and to whom?” / “Find the message about the summer release.”
- **One send:** “How did the last newsletter go compared with the usual?” (the `analyse-last-send` prompt)
- **A period:** “How are we doing over the last 90 days? When is the best time to send?”
- **Delivery stats:** “Give me a delivery report from **2026-01-01** to **2026-01-31** for the Launch campaign.”
- **Audience:** “How many subscribers do we have by status? Which tags have the most?” / “How many confirmed customers opened nothing in 60 days?” (a segment preview)
- **Writing:** “Write the December digest for the *Customers* tag in the Monthly Digest campaign, in the tone of the last two, and save it as a draft.” (the `write-message` prompt)
- **Rewriting:** “Shorten the draft *Black Friday* and give it a better subject — then run the checklist.”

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
- The **public pages** — sign-up, unsubscribe, preferences — follow the reader: the language picked at the bottom of the page (or `?lang=es` in the address, remembered for the visit), then the browser's. That holds for a member of staff who is signed in as well: `/subscribe?lang=es` is Spanish whatever the language of their account, which is used only when they picked none
- Notifications and invitations are written in the language of who receives them

Dates are **stored in UTC** and shown in a time zone people recognise:

- **Settings → Organisation** sets the zone everybody shares; the nightly update, the backups and the other clock-time jobs follow it
- Each person can keep the organisation's zone, follow their browser, or pick a zone of their own
- A message is scheduled in the zone you choose, and the composer says what that is in the organisation's zone
- Days in the dashboard and in reports are days of the reader's zone

---

## Public Routes

The following routes are available for public use. **Sign-up is off on a new installation**: `/subscribe` and `/subscribe/embedded` answer `404` until **Settings → Sign-up form → Public sign-up** is switched on. Everything people already on the list need — confirming, leaving, the preference centre — works either way. The pages take their colours, font and logo from the brand kit.

| Route                               | Method | Description                                                   |
| ----------------------------------- | ------ | ------------------------------------------------------------- |
| `/subscribe`                        | GET    | Subscription form (when public sign-up is on)                 |
| `/subscribe`                        | POST   | Process subscription (10/min per IP, 5/hour per address)      |
| `/subscribe/confirm/{token}`        | GET    | Confirm subscription (double opt-in)                          |
| `/unsubscribe/{subscriber}`         | GET    | Unsubscribe form                                              |
| `/unsubscribe/{subscriber}`         | POST   | RFC 8058 one-click unsubscribe (no CSRF token, returns `204`) |
| `/unsubscribe/{subscriber}/confirm` | POST   | Confirm unsubscribe                                           |
| `/unsubscribe/test`                 | POST   | One-click target for test sends (no-op, returns `204`)        |
| `/track/open/{send}`                | GET    | Open-tracking pixel                                           |
| `/track/click/{send}`               | GET    | Signed click tracking and redirect                            |
| `/subscribe/embedded`               | POST   | Target of the sign-up form embedded in another site (snippet in **Settings**) |
| `/unsubscribe/{subscriber}/reason`  | POST   | Why the person left (optional)                                |
| `/preferences/{subscriber}`         | GET, POST | Preference centre (signed link)                            |
| `/preferences`                      | GET, POST | Ask for a new link to the preference centre                |
| `/unsubscribe/{subscriber}/topics`  | POST   | Leave some categories (public tags) and stay subscribed       |
| `/hooks/automations/{secret}`       | POST   | Incoming webhook of an automation: records its event (no CSRF token, 600/min per address, returns `202`) |
| `/view/{send}`                      | GET    | Web copy of a message (signed link)                           |
| `/senders/{sender}/verify/{token}`  | GET    | Confirms a sender address                                     |
| `/webhooks/mail/{provider}`         | POST   | Delivery events from Resend, Postmark, Mailgun, Amazon SES (secret in `.env`) |
| `/webhooks/mail/{provider}/{secret}` | POST  | Delivery events for one provider of **Mail providers**, Brevo included |
| `/r/{token}`                        | GET    | A shared report, and its PDF at `/r/{token}/pdf`              |

![The public subscription form](docs/img/shots/subscribe-1080.webp)

---

## Scheduled Tasks

Add the Laravel scheduler to your crontab:

```bash
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
```

| Task                         | Schedule         | Description                                                      |
| ---------------------------- | ---------------- | ---------------------------------------------------------------- |
| `newsletter:send-scheduled`  | Every minute     | Sends messages with scheduled date in the past                   |
| `newsletter:process-pending` | Every 5 minutes  | Queues again the pending sends that have no job — at once when they were waiting for a mail provider, otherwise once an hour — and completes finished messages |
| `newsletter:process-bounces` | Every 15 minutes | Reads the bounce mailboxes (IMAP or POP3) of the mail providers and of `.env` |
| `newsletter:run-automations` | Every minute     | Lets new people into the active automations and moves on whoever's wait is over |
| `newsletter:decide-ab-tests` | Every 5 minutes  | Sends the winning subject of finished A/B tests to the rest of the audience |
| `newsletter:send-reports`    | Daily at 07:00   | Emails the scheduled reports that are due                        |
| `newsletter:prune-versions`  | Daily at 03:40   | Removes unnamed versions of messages sent long ago               |
| `newsletter:prune-personal-data` | Daily at 03:50 | Applies the retention rules of **Settings → Privacy**          |
| `activitylog:clean`          | Daily at 03:30   | Removes audit-log entries older than the retention you set       |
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
| `newsletter:process-pending`   | Queue again the pending sends that have no job (`--force`: all of them, now) |
| `newsletter:process-bounces`   | Read the bounce mailboxes (IMAP or POP3)                           |
| `newsletter:rate-limits`       | Display current rate limit status                                  |
| `newsletter:make-user`         | Create a person from the command line (the first Administrator)    |
| `newsletter:run-automations`   | Move the automations now                                           |
| `newsletter:decide-ab-tests`   | Close the A/B tests whose time is up                               |
| `newsletter:send-reports`      | Send the scheduled reports that are due                            |
| `newsletter:prune-personal-data` | Apply the retention rules now                                    |
| `newsletter:upgrade --check`   | What the upgrade from 2.3 will touch, before it happens            |
| `newsletter:assets`            | Build the interface (`--check`: was it built from this code? `--if-outdated`: what `composer install` runs) |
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

### The interface after an update by hand

Every build of the interface records the version and the commit it was built from (`public/build/build.json`). An update by hand that skips `npm run build` would keep the previous interface, and the screens and options of the new release would simply not be there. So:

- **`composer install` builds it again** when the build there was made from another version or commit (it runs `php artisan newsletter:assets --if-outdated`). It never fails because of it: if `npm` is missing or the build fails it says so, and the previous interface stays. A first installation, a new release of Cipi or Deployer and the updater build the interface themselves, so they are left alone; `APP_UPDATE_ASSETS=false` turns it off.
- **Administrators are told** in every page while the interface is older than the application, with the command to run.

```bash
php artisan newsletter:assets          # build the interface now (npm ci, npm run build)
php artisan newsletter:assets --check  # exit 1 when it was not built from this code
```

### Upgrading from 2.3 to 3.0

A 2.3 installation with automatic updates upgrades **by itself**: everything the upgrade needs runs in `php artisan migrate`. Before it happens you can see what it will touch:

```bash
php artisan newsletter:upgrade --check
```

What the upgrade does, without losing a row:

- **Dates** are converted from Europe/Rome wall-clock time to UTC. The organisation's zone is set to Europe/Rome, so every date reads as before.
- **Roles** become permissions: Editor, Manager and Administrator keep exactly what they could do.
- **Two-factor authentication**: authenticator apps keep working with the same secret, and whoever used codes by email keeps receiving them (3.0.0 and 3.0.1 asked those people to set up an app or a passkey instead: 3.0.2 gives the codes back).
- **Sending** stays on the `newsletters` queue until a worker is seen on the default queue, then moves there and tells the Administrators. `start-worker.sh` listens on both.
- **Templates and drafts** get version 1 of their history; people already confirmed get a consent record marked as *proof not captured*.
- **The old admin panel is removed entirely**: its import/export history tables, the files it exported, its second-factor columns and its notification format.

Administrators find a summary under **Settings → What changed in version 3**. Requirements change too: PHP 8.4 or newer.

The details — the time-zone conversion, what changes for the API, what to check afterwards — are in [UPGRADING.md](UPGRADING.md).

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
- Multi-PHP (8.3 → 8.6), queue workers, S3 backups
- AI Agent ready — any AI with SSH access can deploy & manage your server

```bash
wget -O - https://raw.githubusercontent.com/andreapollastri/cipi/refs/heads/latest/install.sh | bash
```

→ Learn more at [cipi.sh](https://cipi.sh)

---

## Troubleshooting

### Emails not sending

1. Ensure the queue worker is running: `./start-worker.sh` or `php artisan queue:work`
2. Look at **Administration → Mail providers**: a provider that is paused shows its last error, and a banner says when emails are waiting for credits or for a provider to come back
3. Queue every pending send again: `php artisan newsletter:process-pending --force` (a send already on its way is not sent twice)
4. Check the jobs table: `php artisan tinker --execute="DB::table('jobs')->count()"`

### Test email delivery

```bash
php artisan tinker --execute="Mail::raw('Test', fn(\$m) => \$m->to('test@example.com'))"
```

### Verify rate limits

```bash
php artisan newsletter:rate-limits
```

### Frontend changes not visible

Run `php artisan newsletter:assets` (or `npm run build`), or `npm run dev` while developing. `php artisan newsletter:assets --check` says which version and commit the interface was built from: after an update it must be the installed one (see [The interface after an update by hand](#the-interface-after-an-update-by-hand)).

### Updates not starting

1. The **Updates** page warns when the scheduler has not run in the last few minutes: check the [cron entry](#scheduled-tasks) of the user that runs Newsletter
2. Read the log of the last run on the page, or `storage/app/updates/update.log`
3. A tool not found (`composer`, `npm`, `git`): set `APP_UPDATE_COMPOSER`, `APP_UPDATE_NPM` or `APP_UPDATE_GIT` to its path

### API issues

1. Verify the token is valid: check the **API tokens** page
2. Ensure the token has the correct ability (`api` for REST endpoints, `mcp` or `mcp:read` for the MCP server)
3. Check the OpenAPI docs at `/api/documentation` for request/response format

---

## License

MIT

---

## Credits

Created by [Andrea Pollastri](https://web.ap.it)
