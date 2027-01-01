# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [3.8.0] - 2026-12-30

### Added

- **Resend account usage** appears alongside local credits in Administration → Mail providers. When the API key allows it, the page shows daily and monthly usage, plan limits, messages sent and received, and reset times.
- **Provider usage** shows Brevo’s remaining email credits by plan, Amazon SES and SES v2 regional quotas for the last 24 hours, and Mailgun’s custom monthly limit or outgoing volume when available. Postmark reports sends for the selected stream and Cloudflare reports deliveries for the account this month. These figures require read access and leave local credit limits unchanged.
- **PHP 8.6.** Newsletter runs on it. PHP 8.4 and 8.5 still do. The tests of the application run on all three.

### Changed

- **Composer packages** are brought to versions that support PHP 8.6 — Laravel 13.50 among them. An installation that updates runs `composer install` as usual.
- **`andreapollastri/checkpoint`** is no longer a development dependency.

### Fixed

- **Send Test** uses the same provider order, credits and fallback rules as newsletter delivery. Submitting the test dialog no longer saves the message behind it. A failed test keeps the dialog open and shows an error.
- **Provider failover** releases the credit when a transport declines a message and gives the next provider a clean copy. Workers also recheck whether a provider is enabled and unpaused before reserving a credit.
- **Message editor** cards adapt to the available width. Checklist items, recipient estimates and long tags are easier to read on narrow screens. Message details, segments and automations also handle narrow layouts better.
- **A Cipi or Deployer release with no Vite build** no longer goes live without `public/build/manifest.json`. `composer install` now builds the interface when there is none, not only when an existing one is outdated. Login and every other page that uses Vite would otherwise return 500.

### Docs

- Requirements, the website and the upgrade notes name PHP 8.6.

### Security

- **`openspout/openspout` 5.21**, which reads the CSV and Excel files of an import, and **`spomky-labs/cbor-php` 3.5.2**, which reads what a passkey sends at sign-in: the versions before have known vulnerabilities.
- **What builds the interface** (Vite, axios, follow-redirects) is on its fixed versions. `composer audit` and `npm audit` find nothing.

## [3.7.0] - 2026-12-16

### Added

- **A Design tab for gallery templates.** A template added from the gallery keeps its design next to its HTML: layout, appearance, colours, fonts, corners, logo and its height, tagline, the "View in browser" link, a note in the footer and links to the website and social pages. Its editor changes all of it again without touching any code, with a live preview at desktop and phone width; eight ready palettes and **Brand kit** set the colours in one click. The HTML is drawn again from the design, and changes made to it by hand are replaced only after asking (they stay in the template's history). The design is also part of its versions and of the configuration bundle.
- **Light, dark and automatic templates.** Every gallery template can be light, dark, or automatic: light, and dark where the reader uses dark mode and the mail program allows it (`prefers-color-scheme`, plus the attributes Outlook.com uses), with dark colours of its own. The preview switches between the two.
- **New blocks**: **Hero** (a large opening on colour, a gradient or a picture), **Card** (picture above or beside a title, a line, a text and a link), **Quote** (a quotation, a note or a statement on colour), **Figures** (up to four numbers), **Coupon** (a code to copy with a button) and **HTML** (code written by hand in a code editor, sent exactly as it is). Buttons gain a size, the secondary colour and the full width; pictures a caption and rounded corners; lines dashes, dots and a stroke of colour.
- **Ready-made sections** in **Add block** — opening, product launch, numbers of the month, event invitation, testimonial, special offer — that add several blocks at once. **Add block** is now a palette with search, the blocks by group, the sections and the saved blocks.
- **The checklist before sending counts links that still lead to `example.com`**, the sample address of the sections.

### Changed

- **The gallery has ten new layouts** — Essential, Aurora, Spotlight, Editorial, Poster, Duo, Digest, Frame, Letter, Neon — shown as designed, light or dark, and customised before they are added. Templates added from the old gallery, and every template written by hand, are untouched: they have no design and work as before.
- **Blocks take the design of their template**: inside a gallery template, headings, buttons, links and every other block use its colours, fonts and corners — light text on a dark template — and the drafts in blocks that use a template are drawn again when its design changes. Inside a template written by hand they take the brand kit, as before. A message already sent stays as it went out.
- The brand kit preview shows a message in the Aurora layout.

### Docs

- Step by step, in the README and on the website: a template from the gallery, the Design tab, which appearance to choose (light, dark or automatic) and where each works, writing in blocks, the sections and the HTML block with an example. New screenshots of the gallery, the Design tab, the palette of Add block and the HTML block, and a new clip in the tour, *Design a template*.

## [3.6.0] - 2026-12-16

### Added

- **`composer install` builds the interface again when it is outdated.** Every build of the interface now records the version and the commit it was built from (`public/build/build.json`). An update by hand that skipped `npm run build` kept the previous interface, and the screens and options of the new release were simply not there: now `composer install` builds it again when the build there was made from another version or commit. It never fails because of it — if `npm` is missing or the build fails it says so, and the previous interface stays. A first installation, a new release of Cipi or Deployer and the updater build the interface themselves, so they are left alone; `APP_UPDATE_ASSETS=false` turns it off.
- **`php artisan newsletter:assets`** builds the interface (`npm ci`, `npm run build`). With `--check` it says which version and commit the interface was built from, and exits with 1 when it is not the installed one.
- **Administrators are told when the interface is older than the application**: a notice in every page, in the six languages, with the command to run.

### Fixed

- **3.5.0 could not be installed by the updater.** It was tagged while the `VERSION` file still said `3.4.0`, and the updater installs a release only when the two agree: every installation refused it (*The VERSION file of 3.5.0 does not say 3.5.0; nothing was changed*) and stayed as it was. 3.6.0 carries everything 3.5.0 has: what is listed under it here below, and the interface built again by `composer install`, which was already in that tag without being written in this file.

## [3.5.0] - 2026-12-16

### Changed

- **Every second factor can be removed from Account → Security**, as clearly as it is set up. Each passkey has its own **Remove** button (it was an icon alone); removing one now says so, and goes through `DELETE /account/passkeys/{passkey}` — after confirming the password, recorded in the audit log as before. Turning off the authenticator app says so too.
- **The confirmation says what stays on**: the other second factors, or the password alone — and, with **Require a second factor** on, that another one has to be set up before going on. The setting itself is unchanged: people can switch from one second factor to another, and whoever removes the last one is held on Account → Security until they set up a new one.
- **A removed passkey stops being offered by the device.** Account → Security tells the browser's password manager which passkeys of the account still work (WebAuthn Signal API — Chrome and Edge 132+, Safari 26+), and which one was just removed: iCloud Keychain and Google Password Manager drop it instead of offering a passkey that no longer signs in. Passkeys removed before this update, or by an Administrator, are dropped the next time the person opens the page. Elsewhere, the dialog says to delete it from the password manager.

## [3.4.0] - 2026-12-13

### Added

- **Read-only MCP tokens.** Beside the existing MCP ability, a token can now be limited to **`mcp:read`**: the AI client reads campaigns, messages, templates, tags and reports, but every write tool answers with an error and nothing changes.
- **Tools for the content of a newsletter.** `list-messages`, `get-message`, `list-templates`, `list-tags` and `content-guide` (merge tags, custom fields, brand colours, the organisation's name and address) give an AI client what it needs to read and write a message.
- **`update-message`** rewrites a draft — never one that is ready, sending, sent or automated — and keeps what was there before in its versions, never folded together.
- Two new prompts, **`analyse-last-send`** and **`write-message`**.

### Fixed

- **The MCP server's tools answered to names the documentation never gave** (an internal suffix was still attached); they now match exactly what `list-campaigns`, `create-newsletter-message` and the rest are documented as.
- **Several MCP tools skipped a permission check** — reports and subscriber figures could be read, and a message created, by a token that should not have reached them.
- **A tool's "error" was plain text an AI client could read as success**; errors now come back as the protocol expects.
- **No token on the MCP address redirected to the sign-in page** instead of answering with JSON.
- **The sample email template** could carry an unescaped title into the page, and accepted a colour that wasn't one; both are validated now.

Nothing is sent or scheduled from the MCP server: a message an AI client asks to make "ready" is saved as a draft.

## [3.3.0] - 2026-12-12

### Added

- **Several mail providers, in order, with credits and fallback.** A new page, **Administration → Mail providers**, holds the services newsletters leave through — SMTP, Amazon SES (API v1 and v2), Resend, Mailgun, Postmark, Brevo, Cloudflare, sendmail, and a log provider for testing — with credentials encrypted with `APP_KEY`. Each one can have **credits** (in total, a day or a month, in the organisation's time zone): when they run out the next provider takes over. When a provider **fails** (expired key, server down, its own quota, a setting that makes no sense) the same email is tried at once on the next one; after a few failures in a row it is **paused** for a while and tried again later. Providers are used **in order** or **taking turns**. An address refused by the server (`550 5.1.1` to `RCPT TO`, or a recipient Postmark marked as inactive) is recorded as a bounce instead of moving on to the next provider. Optional: the mailer of `.env` as **last resort**, and the providers **for the emails of the application** too (always with `.env` behind them, so that nobody is locked out). **Send me a test email** checks a provider on its own. With no provider, everything leaves through `.env` as before.
- **Emails wait when no provider can send** — all paused or out of credits — without failing, those that had failed while the providers were going down included. They leave by themselves within five minutes of a pause ending or the credits starting again, and at once when a provider is resumed, changed or added. The page says how many are waiting and until when; the bell menu says **Sending is waiting** and **Mail provider paused**.
- **Which provider carried what.** Every send remembers the provider it left through, and the page of a message shows how many emails each one carried (to who manages the providers; never in a shared report).
- **Bounces per provider**: by **webhook**, with an address of its own for each provider and the secret saved with it (SES, Resend, Mailgun, Postmark and — new — **Brevo**), or **from a mailbox over IMAP or POP3**. Only bounces and complaints are taken from the mailbox — delivery status notifications (RFC 3464), feedback-loop complaints (ARF) and the usual notices of mail servers — and then marked as read, deleted, moved to a folder or left alone; every other message stays exactly as it was. **Only the headers are read**: a body is downloaded when the headers say it may be a bounce, never otherwise, nor above 5 MB. Only what arrived since the previous read is looked at. The bounce is linked to its send by the `X-Newsletter-Send` header of the returned email.
- **Self-signed certificates**: the check can be switched off for an SMTP provider and for a bounce mailbox (`NEWSLETTER_IMAP_VALIDATE_CERT` for the one of `.env`).
- **Automations: wait for an open or a click** (#34). A new step waits until the person opens — or clicks in — an earlier email of the sequence, for a while at most; *if they do* and *if not, when the time is over*, the person goes on or stops there.
- **Automations for people who stopped opening** (#35). A new start, *somebody stops opening the emails*: no open and no click for a number of days while receiving at least a number of emails. Unlike the other starts it also lets in who was inactive already when it is switched on. A new step, **take off the list**, unsubscribes the person with *inactive* as the reason. People who asked not to be tracked never count as inactive; such an automation cannot be switched on while tracking is off, and lets nobody in while it is off or when not one open or click was recorded in the whole period.
- **Suppression list → Coming back** (#33): somebody on the list who signs up again receives the confirmation email, and following it takes the address off the list (now recorded in the audit log as `suppression.lifted`). You choose for which reasons that works; for the others nothing is sent, the form answers as for anybody, and only you can remove the address.
- `newsletter:process-pending --force` queues every pending send again, now; a send already on its way is not sent twice.
- `NEWSLETTER_IMAP_PROTOCOL`, `NEWSLETTER_IMAP_AFTER`, `NEWSLETTER_IMAP_MOVE_TO`, `NEWSLETTER_IMAP_VALIDATE_CERT` for the bounce mailbox of the environment.

### Changed

- **A send has one job at a time, and waiting for a sending limit is not a failure.** A send held back by the limits a minute, an hour or a day goes back to the queue as many times as it takes; only real failures are counted, and after three the send is marked as failed, with what each provider answered.
- **The pass over pending sends** (`newsletter:process-pending`, every five minutes) queues again what has no job once an hour, and at once when emails were waiting for a provider — instead of queueing every pending send again each time.
- **Queue workers follow the settings.** What is changed in **Mail providers** reaches the workers within half a minute, without restarting them.
- **Bounce mailboxes need nothing installed.** `webklex/laravel-imap` is no longer needed: IMAP goes through `directorytree/imapengine`, POP3 through a client of the application, both in pure PHP. The mailbox of `.env` keeps working as before, and now reads only bounces and complaints, and only what is new (the first time, the last week).
- The mail drivers are installed with the application: `symfony/mailgun-mailer`, `symfony/postmark-mailer`, `symfony/brevo-mailer`, `symfony/http-client`, `resend/resend-php`, `aws/aws-sdk-php`.
- An automation for inactive people may consist of tags only.

### Fixed

- **A send that went back to the queue three times for a sending limit was given up** and stayed pending: with a limit switched on and a list larger than it, part of a message could never leave.
- The job that queues the pending sends again went to a queue no worker listened to (`newsletter-admin`), so it never ran: it now goes to the queue of the sending.
- The webhook route of Resend broke as soon as the Resend SDK was installed (`resend` was taken for its class).

### Docs

- Mail providers, bounces by webhook and by mailbox, the new starts and steps of automations, coming back from the suppression list; `UPGRADING.md` from 3.2.x.

---

## [3.2.0] - 2026-12-05

### Added

- **Passkeys as a second factor.** After the password, a passkey or security key of the same account counts too, beside the authenticator app (and its recovery codes) and codes by email.
- **Roles from the provider in the environment**: `SSO_OIDC_ROLE_CLAIM`, `SSO_OIDC_ROLE_MAP` and `SSO_OIDC_SYNC_ROLES`, for the provider described in `.env`, like the one set up in the interface.
- **Single sign-on**: a Checkin preset (with its roles claim), Zitadel, and role claims nested in objects.
- **Audit log, GDPR options**: addresses can be shortened (`AUDIT_MASK_IP`), entries are kept `AUDIT_RETENTION_DAYS`, and deleted accounts keep their history under a pseudonym.

### Changed

- **The sign-in page of the family.** The sign-in, the second factor, the code by email, the password reset and the confirmation share one full-screen layout with the other products: the form on one side and, from 1024px, a dark panel in Newsletter's blue with the motto *Send it. Keep the list.* It fits the window at any size — a 13" laptop included — and keeps still when the system asks for reduced motion. In every language of the interface.

### Docs

- How the roles claim and its rules choose the role, with Checkin as the example; the audit log and its GDPR rules; new screenshots and a new clip in the tour; the family of products in the footer.

---

## [3.1.0] - 2026-12-03

### Added

- **Automations start from events.** A new start, *an event arrives from another system*: a name (`purchase`, `trial.started`…) that something outside says happened to a subscriber, with optional data. Two ways to send it: `POST /api/v1/events` with an API token, or the **incoming webhook** each such automation has — a secret address (`/hooks/automations/…`) for systems that can only call a URL, which reads the email from the field you say. Events never add subscribers, start an automation once per person, are shown in the subscriber's timeline, belong to their data export and are erased with them. `GET /api/v1/events` lists them.
- **Automations call webhooks.** A new step, *Call a webhook*, posts the subscriber, the automation and what started it to an address of yours. Calls are signed (`X-Newsletter-Signature`, HMAC-SHA256 with a secret per automation that can be replaced), tried again after 1, 5 and 30 minutes when the other side is down or busy, and listed in the builder with what was answered (`GET /api/v1/automations/{id}/deliveries` in the API). Only public addresses are called — not the server itself or its private network — unless `NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE` says otherwise. An automation may now consist of webhooks only.
- **The search field finds records.** Besides pages and actions, typing two characters or more shows matching subscribers, messages, campaigns, automations, templates, segments, tags and users. Every kind is shown only to who may see its list, a message that was sent only to who may see sent messages, and a result leads to a page that person can open.
- **Public categories.** A tag marked *public* gets a **name for the public in each language** and is offered as a category on the sign-up page, in the preference centre and — new — on the **unsubscribe page**, where a person can stop receiving only some categories (those of the email they came from are already ticked) or everything. The API reads and writes `is_public` and `public_names` on tags; the configuration file carries them.
- `NEWSLETTER_WEBHOOKS_ALLOW_PRIVATE`, `NEWSLETTER_WEBHOOKS_TIMEOUT`, `NEWSLETTER_WEBHOOKS_KEEP_DAYS` (events and the log of calls are kept 90 days).

### Changed

- **Every email ends with a "Powered by newsletter" mark**, linked to newsletter.web.ap.it — a small line on a white plate under your template, and a line at the end of the plain-text part. It is added when a message is rendered (send, test, web copy, previews), not written in the templates, and there is no setting that hides it. **It appears from the first message sent after the update.** Its link is not counted among the clicks.
- The public tags on the sign-up page and in the preference centre are listed by their public name, in the reader's language.

### Fixed

- **The language of a public page followed the account of whoever was signed in**, not the reader's choice: `/subscribe?lang=es` stayed in the language of a member of staff looking at it. Public pages now follow the language chosen on the page first (then the account of whoever is signed in, then the browser); the application keeps following the account.
- The limit on requests of the public pages counted every page that sends no email address (such as the reason for leaving) as the same visitor.

---

## [3.0.2] - 2026-12-03

### Added

- **Codes by email are a second factor again.** A 6-digit code sent after the password, switched on from **Account → Security** once a code sent to the mailbox has come back; ten minutes and five attempts per code, in the browser that asked for it, with a limit per person on codes asked for and on wrong ones. With an authenticator app too, the app is asked first and the email is the way in without it. It counts for **Require a second factor**. People who used codes by email in 2.x — whom 3.0.0 and 3.0.1 asked to set up an app or a passkey — get them back with this update.
- **Remove the second factor** of somebody who lost their phone, from **Users** (asks for your password again, recorded in the audit log).
- **Public sign-up is a switch**, off on a new installation: **Settings → Sign-up form → Public sign-up**. Off, `/subscribe` and the form for other sites answer "not found"; confirming, leaving and the preference centre keep working. An installation that already has subscribers keeps it **on** — an update must not take a working form down — and its Administrators get a notice telling them where the switch is.
- **The brand kit dresses the public pages** — sign-up, confirmation, unsubscribe, preference centre — and the emails they send: colours, font, corners and logo. It gains a **secondary colour**, a clearer logo control (upload or choose from the media library, with a preview) and a preview of the public pages next to the one of a message. Its page says where the kit is used.
- **Twelve gallery templates** instead of six — Spotlight, Duo, Contrast, Frame, Ribbon and Masthead are new — drawn with five colours (primary, secondary, background, surface, text) that start from the brand kit and can be changed for each template before it is added. The HTML opens with a comment listing the colours and what each one does, and marks its parts (`HEADER`, `BODY`, `FOOTER`); the gallery is documented in `app/Support/StarterTemplates.php`.
- **Insert image** in the template editor: a picture chosen from the media library or uploaded there is written where the cursor is, with its description.
- **Segments explained and connected**: the page says what a segment is next to a tag and where it is used; each segment leads to who matches it now (the subscribers list has a **segment filter**, which the export follows) and to a new message with the segment as its audience.

### Changed

- **Last access** on the Users page is the last time the person used the application (written at most every quarter of an hour), not only the last time they typed a password.
- **The public pages change look on update**: they now take colours, font, corners and logo from the brand kit. With a kit never touched, the button goes from black to the kit's blue and the pages keep following the reader's dark mode; with a kit you set, they wear it.
- The preview of the template editor fills in the organisation's name and address and the links of the footer.

### Fixed

- **"Last access" stayed at "never"** for sessions that outlived their sign-in, such as those that survived the upgrade to version 3.
- **A second factor looked required when the setting was off**: the upgrade from 2.x had marked whoever used codes by email as having to set up a new factor, whatever the setting. The mark is lifted (they have their codes back), the Users page tells who still owes a factor only when one is owed, and the wording no longer blames "your organisation".
- **The list of notifications grew past its box** with many or long notices: it now scrolls inside it, and long words wrap.
- A logo placed over a coloured band of a gallery template could not be read: it now sits on a small plate of the surface colour.
- A brand kit stored in a form it should not have (a row edited by hand) falls back to the defaults instead of reaching styles and attributes.

---

## [3.0.1] - 2026-12-03

### Fixed

- **Version 3 could not be installed by the updater.** `3.0.0` was tagged while the `VERSION` file still said `3.0.0-dev`, and the updater installs a release only when the two agree: every installation refused it (*The VERSION file of 3.0.0 does not say 3.0.0; nothing was changed*) and stayed as it was. 3.0.1 is the first release of version 3 that installs. A test now fails when `VERSION` and the newest entry of this file disagree.

### Documentation

- **The website is built again**, on the generator shared with Larapilot, Studio and Boogle (`tools/docs-site`): a home page with clips over the real screens and a recording of the block editor, and the docs as pages written from `README.md`, `UPGRADING.md` and this file (`php tools/docs-site/build.php`).

---

## [3.0.0] - 2026-12-03

Version 3 is a new application on the same data. The admin panel built with Filament is replaced by an interface written with Inertia, React and shadcn/ui; a 2.3 installation upgrades in place, by itself. See [UPGRADING.md](UPGRADING.md).

### Added

- **New interface** — sidebar, light and dark theme, `⌘K` command palette, notifications; every page works on a phone. Six languages (Italian, English, French, German, Spanish, Portuguese), each person their own, with dates in their time zone.
- **Roles and permissions** — Administrator, Manager, Editor, Analyst and custom roles from a permission matrix; invitations; account suspension; `newsletter:make-user`.
- **Sign-in** — passkeys, two-factor authentication (TOTP) that can be required, and **single sign-on** with OpenID Connect: presets for Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID and Checkin, provisioning rules, single-sign-on-only mode.
- **Audit log** — who signed in and who did what, with filters and CSV export.
- **Custom fields and segments** — your own data on subscribers; groups described by rules on profile, tags, fields and activity, with a live count.
- **Subscriber timeline, preference centre, public tags** — everything that happened to a person; a page where people change their data, choose topics, take a break or leave, saying why.
- **Import and export** — a checked import of CSV and Excel files with a trial run, a report of the rows left out and an undo; the set-up (tags, fields, segments, templates, campaigns) moved between installations as one file.
- **Block editor** — messages written in blocks with a live preview, saved blocks, a media library and a **brand kit**; six **starter templates** drawn with it.
- **Composer** — preheader, plain-text part, verified sender identities, a pre-send checklist, **version history** of drafts and templates (compare, name, restore).
- **A/B tests** of the subject line, with automatic or manual choice of the winner.
- **Automations** — sequences of emails, waits and tags started by a confirmed subscription or a tag.
- **Sending** — on Laravel's default queue with any Laravel mail driver (`NEWSLETTER_MAILER` to pick one); pause, resume and stop; each recipient is sent a message at most once.
- **Delivery events** from provider webhooks: Resend, Postmark, Mailgun, Amazon SES.
- **Reports** — an overview and a report per message, as PDF, Excel, CSV and JSON; share links; reports by email on a schedule.
- **Privacy** — proof of consent, a suppression list kept as keyed hashes, download and erasure of a person's data, tracking modes (full, without request details, off), per-person do-not-track, retention rules.
- **REST API v1** under `/api/v1`: custom fields, segments, automations, suppression list, personal data and erasure; messages with blocks, preheader, segment, sender and A/B test, their checklist, report, versions, pause and resume; overview report; problem-details errors; per-token rate limit.
- **MCP** — `overview-report`, `message-report` and `segments` tools.
- **Demo data** — `newsletter:seed-data` also builds a welcome series with people at every step.

### Changed

- **Dates are stored in UTC** and shown in the organisation's or each person's time zone. Existing dates are converted by the upgrade.
- **Opens and clicks** — `opens_count` and `clicks_count` are totals; reports show people next to events and tell machine opens apart.
- **The 2.x API addresses** (`/api/...` without `/v1`) keep working and answer with a `Deprecation` header. A message's `status` is accepted only as `draft` or `ready`, as the documentation always said.
- **Requirements** — PHP 8.4 or newer; Laravel 13.

### Removed

- **Filament and Livewire**, and everything the panel left in the database and on disk.
- **Two-factor codes by email**: use an authenticator app or a passkey.

### Not in this release

Outgoing webhooks, OAuth for MCP, fine-grained API token scopes, branches and conditions in automations, A/B tests of content, MJML. The four provider webhooks and single sign-on are covered by tests but have not been tried against the live services.

---

## [2.3.1] - 2026-10-15

### Fixed

- **Email sign-in codes were always rejected as invalid.** Filament 5.10 keeps the code's expiry date in the cache, and the cache allowed no PHP class to be read back (`serializable_classes => false`), so the expiry came back incomplete. The cache now allows the Carbon date classes only.

### Documentation

- Updates documented on the website and in the README: channels, what an update does, installations, settings, command line, upgrading from 2.2.0 or earlier.

## [2.3.0] - 2026-10-14

### Added

- **Self-updating** — Newsletter keeps itself on the newest build of its channel: *Stable* follows the release tags, *Beta* the head of `main`, and an update never goes backwards. The new **Updates** page (user menu, Administrators only) shows the installed release and build, the newest one and why an update waits; **Check now**, **Update to …** and **Force update** (both with a confirmation), the channel switch, the nightly update on/off, a live banner while an update runs and the log of the last run. Translated in IT/EN/DE/FR/ES/PT.
- **Safe updates** — every update backs up the database (`storage/app/updates/backups`), installs the build, runs `composer install --no-dev`, builds the assets, migrates, rebuilds the caches, restarts the queue workers and checks that the application boots; if a step fails, the previous code and the database come back. A git checkout is updated in place; a release of a deploy (`releases/`, `current`, `shared/`, as Cipi and Deployer make them) gets the new build next to the running one.
- **Scheduler** — `app:update pending` every minute (the update an Administrator asked for) and `app:update apply --auto` daily at `APP_UPDATE_TIME` (04:00 by default).
- **`app:update` command** — `status`, `check`, `apply [--force]`, `channel stable|beta`, `auto on|off`.
- **Configuration** — `config/updates.php` with `APP_UPDATES`, `APP_UPDATE_REPOSITORY`, `APP_UPDATE_CHANNEL`, `APP_UPDATE_AUTO`, `APP_UPDATE_TIME`, `APP_UPDATE_BACKUP`, `APP_UPDATE_ASSETS`, `APP_UPDATE_PHP`, `APP_UPDATE_COMPOSER`, `APP_UPDATE_NPM`, `APP_UPDATE_GIT` (commented in `.env.example`).
- **`VERSION` file** — the installed release, also available as `config('app.version')`.

### Changed

- **OpenAPI scan** — `l5-swagger:generate` scans only `app/Http/Controllers/Api` and `app/OpenApi`, where the annotations are, instead of the whole `app/` directory: the generated spec is unchanged, the generation is lighter.

---

## [2.2.0] - 2026-10-07

### Added

- **Exclude tags** ([#12](https://github.com/andreapollastri/newsletter/issues/12)) — messages can exclude subscribers that carry any of the selected tags (e.g. *Customers*, but not *Partners*), from Filament, the REST API (`excluded_tag_ids`) and MCP. Audience badges show exclusions as `not {tag}`.
- **One-click unsubscribe** ([#10](https://github.com/andreapollastri/newsletter/issues/10), thanks @bilogic) — `List-Unsubscribe` and `List-Unsubscribe-Post` headers (RFC 8058) on newsletters and test sends, with CSRF-exempt `POST` endpoints.
- **Estimated recipients** — live count of confirmed subscribers matching the include/exclude tag selection in the message form (Managers and Administrators).
- **Email preview** — *Preview* action on messages (table, view and edit pages) and templates; renders the saved email inside its template in a sandboxed iframe.
- **Opens in the dashboard chart** — the sends chart is now a daily bar chart of emails sent **and** opens, capped in height.
- **Bounces per message** — new *Bounces* statistic on the message page (`Message::bounces()` relation).
- **Realistic demo data** — `newsletter:seed-data` builds a reproducible dataset (400 subscribers by default, `--subscribers=`), with opens, clicks, bounces, unsubscribes, failed sends, a scheduled message, drafts and a testing-tag message. All addresses use reserved `example.*` domains; it refuses to run in production without `--force`.
- **Real screenshots** in the README and on the docs site, captured from the demo dataset.

### Changed

- **Bounce detection** ([#9](https://github.com/andreapollastri/newsletter/issues/9), [#13](https://github.com/andreapollastri/newsletter/issues/13)) — "Undelivered Mail Returned to Sender" reports are recognised; RFC 3464 delivery-status fields are parsed when present (only `Action: failed` recipients bounce, `5.x.x` = hard, `4.x.x` = soft); delay warnings are ignored; your own sender/mailbox address is never marked as bounced; the original send is found in quoted-printable returned messages too; opens and clicks recorded for a bounced send are discarded (and ignored afterwards), with a migration that cleans existing data.
- **Sending pipeline** — *Send Now* and `newsletter:send-scheduled` share `MessageDispatchService`: recipients are streamed in chunks, already-queued subscribers are skipped (no duplicate sends), and a due scheduled message without recipients returns to **Draft** with a notification instead of staying in *Sending* forever.
- **Email HTML** — real sends, test sends and previews share `App\Support\NewsletterHtml`.
- **First user is an Administrator** — on a fresh install the first account created without a role (e.g. `php artisan make:filament-user`) becomes an Administrator; later accounts still default to Editor. `newsletter:seed-data` now creates `admin@newsletter.test` as an Administrator.
- **Panel layout** — content width raised to 1536px so the messages table fits without horizontal scrolling; subscribers are sorted newest first; message content renders with typography.
- **Dependencies** — Laravel Framework **13.35**, Filament **5.10**, Livewire **4.4.7**, Laravel MCP **1.0.1**, Laravel Boost **2.10**, PHPUnit **13.4**, Spatie Laravel Backup **10.3.3**; Vite **8**, laravel-vite-plugin **3**, Tailwind CSS **4.3**, concurrently **10**, axios **1.20** (`shell-quote` pinned to a patched release via `overrides`). This resolves the advisories reported for the previous lockfiles (Filament MFA re-authentication, Laravel debug-page XSS, `league/commonmark`, `shell-quote`, `source-map-js`).
- **Queue worker** — `start-worker.sh` also processes the `newsletters` queue (thanks @bilogic).
- **Boost guidelines** — `AGENTS.md` and `boost.json` refreshed for Laravel Boost 2.10.

### Fixed

- **Unsubscribe links crashed** — unsubscribing from an email link (`?message_send=…`), via the confirmation page or one-click `POST`, raised a `TypeError` (message ids are UUIDs); malformed `message_send` values are now ignored.
- **Open redirect on click tracking** — tracked links are signed (relative signature, robust to proxies/APP_URL drift); unsigned links are only honoured for an existing send, so emails sent before this release keep working.
- **Tracked links with query strings** — `&amp;` in hrefs was not decoded, producing broken destination URLs; `mailto:`, `tel:` and `#anchor` links are no longer wrapped (they used to fail with `400`).
- **Relative times** — "1 day ago ago" in the *Sent At* column and "in 3 days from now" in *Scheduled At*.
- **Images in emails** — `/storage/...` sources no longer become `/storage/storage/...`; `data:`, `cid:` and protocol-relative sources are left alone.
- **Subscription form abuse** — `POST /subscribe` is rate limited (10/min per IP, 5/hour per address) since each request can send a confirmation email.
- **Subscriber export 404** ([#5](https://github.com/andreapollastri/newsletter/issues/5)) — exports are written to the default filesystem disk.
- **Translations** — 16 strings that were missing in every locale (including pre-existing *Details*, *Update Status*, *Add Tags*) are now translated in IT/EN/DE/FR/ES/PT; duplicate JSON keys removed.
- **Test suite** — rate-limit job tests resolve `SendNewsletterEmail::handle()` dependencies through the container.

---

## [2.1.1] - 2026-07-24

### Added

- **Product docs site** — static marketing/docs pages under `docs/` (home + 404), deployable via Netlify (`netlify.toml`, publish directory `docs`).
- **Boogle error tracking** — exceptions are reported via `Boogle::handle()` in the application exception pipeline; `config/boogle.php` gains HTTP snapshot options (query, payload, cookies; session/headers off by default). Requires `BOOGLE_KEY` and `BOOGLE_PROJECT_KEY` (active in `production` only).

### Changed

- **Dependencies** — Composer and npm lockfile refresh; Filament frontend assets republished.

---

## [2.1.0] - 2026-07-21

### Added

- **`MessageCompletionService`** — shared completion logic for send/pending recovery jobs (status transition, notifications, testing-audience purge).
- **Scheduled recovery** — `newsletter:process-pending` runs every 5 minutes (`withoutOverlapping`).
- **Unique open/click tracking** — one open per message send; one click per send + URL (DB unique indexes + controller dedupe).
- **IMAP bounce docs/config** — `NEWSLETTER_IMAP_ENABLED` (default `false`); optional `webklex/laravel-imap` dependency documented; bounce rows link to the latest successful `message_send` when possible.

### Changed

- **Dependencies** — Composer lockfile refresh and Filament frontend assets republished. Notable bumps include Laravel Framework **13.21.1**, Filament **5.7.1**, Livewire **4.3.3**, Laravel MCP **0.6.7**, Laravel Boost **2.4.8**, and Spatie Laravel Backup **10.3.0**.
- **`andreapollastri/checkpoint`** — moved from `require` to `require-dev` (development-only tooling).
- **AI / Boost guidelines** — refreshed `AGENTS.md` and `boost.json` for the updated Laravel Boost stack.
- **Subscription confirmation email** — subject and body use translation keys (IT/EN/DE/FR/ES/PT) instead of hardcoded Italian.
- **IMAP bounce job** — no hard Composer dependency; skips cleanly when disabled, unconfigured, or missing the IMAP package.

### Removed

- **Legacy models** — unused `SendLog` / `LinkClick` (and `SendLogFactory`) from the pre-`MessageSend` pipeline.

---

## [2.0.7] - 2026-04-08

### Added

- **README (MCP)** — Cursor `mcp.json` HTTP example, English example prompts for AI clients, and a note that Manager/Administrator tokens see all campaigns in MCP reports (aligned with the admin panel).

### Changed

- **Newsletter reporting & MCP** — `NewsletterReportingService`, `list-campaigns`, `newsletter-report`, `send-history-analysis`, and `create-newsletter-message` scope campaigns like Filament: **Managers** and **Administrators** use all campaigns; **Editors** remain limited to campaigns they own (`User::canAccessCampaign()`).

---

## [2.0.6] - 2026-04-08

### Added

- **Password rules** - Added Password::defaults() rules to manage secure passwords.

### Changed

- **Click / open tracking after testing-only sends** — when per-recipient `MessageSend` rows are removed after a testing-audience send completes, tracking URLs still resolve: clicks redirect to the original link (without recording a click) and the open pixel still returns a transparent GIF (without recording an open). Invalid non-UUID path segments continue to return **404**.

---

## [2.0.5] - 2026-04-08

### Changed

- **Sent / sending messages are immutable** — `MessagePolicy::update` and `MessagePolicy::delete` now deny modifications and deletion when the message status is **sent** or **sending**, for every role (including administrators and managers). Editors remain limited to draft-only edits as before.
- **Filament — Messages** — the delete action on the message **edit** page is shown only when `MessageResource::canDelete()` allows it (same policy rules). The messages table delete action already relied on policy-backed visibility.
- **REST API** — `PUT` and `DELETE` on sent or sending messages align with the policy: **403 Forbidden** when authorization fails; partial updates to sent/sending messages with a body still fail validation with **422** and the existing _“Sent or sending messages cannot be modified via API.”_ message (`UpdateMessageRequest`).

---

## [2.0.4] - 2026-04-08

### Changed

- **Campaign detail** — messages relation table inside a campaign now also hides sent testing-only messages.
- **Campaign list** — messages count per campaign excludes sent testing-only messages.
- **`Message::scopeExcludeSentTestingOnly()`** — new reusable Eloquent scope centralising the filtering logic; dashboard widgets already excluded testing-only via `forStatistics()`.

---

## [2.0.3] - 2026-04-08

### Changed

- **Messages list** — sent messages whose audience consists entirely of testing tags are now hidden from the table. Non-sent testing messages (draft, ready, sending) remain visible for management.
- **Audience column** — recipient groups now render as native Filament badges instead of custom HTML spans; "All subscribers" shown as a warning badge, tag names as info badges.

---

## [2.0.2] - 2026-04-08

### Added

- **User roles** — `UserRole` enum (`Editor`, `Manager`, `Administrator`) stored on `users.role`; **Editor** focuses on drafting/sending campaigns; **Manager** and **Administrator** get dashboard, subscribers, templates, tags, and full campaign management.
- **Filament Users** — CRUD resource for administrators (`UserPolicy`); role and locale on create/edit; user menu entry and navigation gated by `canManageUsers()`.
- **Migrations** — `add_role_to_users_table`, `set_all_existing_users_to_legacy_administrator_role` so existing installs keep full access.
- **Role-aware policies** — `CampaignPolicy`, `MessagePolicy`, `SubscriberPolicy`, `TagPolicy`, `TemplatePolicy`, and `UserPolicy` replace a blanket “allow all authenticated” gate: e.g. editors cannot view sent/sending messages, cannot update/delete except drafts; managers/admins retain broader access per resource.

### Changed

- **Panel home URL** — Editors land on campaigns; managers and administrators land on the dashboard (`NewsletterPanelProvider`).
- **`ManageApiTokens`** — visible only to administrators (`canManageApiTokens()`).
- **`GET /api/reports/newsletter`** — returns **403** for users without management features (e.g. **Editor**), consistent with Filament reporting access.
- **Translations** — new strings for roles, user resource, and profile labels across supported locales.

### Fixed

- **Filament Messages list** (`/messages`) and **campaign → Messages** relation table — no longer apply `Message::forStatistics()` to the query. Messages whose audience is **only testing tags** were hidden even as **drafts**; they now appear like any other message. **Dashboard statistics and charts** still use `forStatistics()` so testing-only audiences stay out of aggregate metrics; **send history** for testing sends is still cleared after a completed testing send (existing job behaviour).

---

## [2.0.1] - 2026-04-08

### Added

- **OpenAPI coverage** extended for all authenticated REST routes: `GET /api/user`, `GET /api/reports/newsletter`, and full CRUD for tags, subscribers, and templates (in addition to campaigns and messages). `App\OpenApi\ApiUserEndpoint` documents the `/api/user` route implemented as a closure in `routes/api.php`.
- **`L5SwaggerDocumentationTest`** — asserts `/docs` serves JSON and the Swagger UI page does not embed a bogus `?api-docs.json` query string on the spec URL.
- Composer **`post-install-cmd`** runs `php artisan l5-swagger:generate` so `storage/api-docs/api-docs.json` is regenerated after `composer install` (helps production deployments).

### Removed

- **Per-model Laravel policies** (Campaign, Message, Subscriber, Tag, Template). Authorization no longer enforces ownership per resource.

### Changed

- **Authorization model** — `Gate::before` in `AppServiceProvider` allows any `authorize()` check for **authenticated** users (shared admin / API access; no per-user isolation via policies).
- **Filament Messages** — `MessageResource` lists **all** messages; the table query is not scoped to campaigns owned by the current user.
- **`GET /api/campaigns`** — returns **all** campaigns (no `user_id` filter on the index). Creating a campaign still sets `user_id` to the authenticated user for attribution.
- **Filament Messages list** (`/messages`): table rows are **clickable** — **view** for sent messages, **edit** for other statuses (`recordUrl`). New **Audience** column shows selected tags as blue badges, or an amber **“All subscribers”** badge when the message has no tags. New columns **Emails sent** (count of completed sends) and **Opens (total)** (sum of opens on sent rows). `MessageResource::getEloquentQuery()` eager-loads tags/campaign and adds the aggregates.
- **Filament Message → Sends** relation manager: optional filter **“Hide sends to test-only subscribers”** (enabled by default) hides rows where the recipient has tags but only testing tags; `subscriber.tags` is eager-loaded. Labels added for the messages table and filter in all six locales.
- **`App\Http\Controllers\L5SwaggerController`** extends the package Swagger controller and fixes documentation file URL generation so Laravel does not append a spurious `?api-docs.json` query string to `/docs` (Swagger UI fetch error in production). Registered via container binding in `AppServiceProvider`.

### Fixed

- **Swagger / OpenAPI UI** could return **404** or fail to load the spec when the generated JSON was missing on the server, or when the UI requested `/docs?api-docs.json`; URL generation and deploy-time generation (see `post-install-cmd` above) address this.
- **Duplicate message** action could fail after loading the list query with `withCount` / `withSum` — **`Message::replicate()`** now strips aggregate attributes (`emails_sent_count`, `opens_sum`) that are not real columns.

---

## [2.0.0] - 2026-04-08

### Added

- **REST API** powered by **Laravel Sanctum**: full CRUD endpoints for subscribers, tags, templates, campaigns, and campaign messages (`/api/*`), protected by personal access tokens with fine-grained abilities.
- **API token management** page in the Filament admin panel — create, list, and revoke Sanctum tokens with selectable abilities (`api`, `mcp`).
- **Newsletter report API** endpoint (`GET /api/reports/newsletter`) with per-campaign filtering, date range, per-message breakdown, and daily timeseries.
- **OpenAPI / Swagger documentation** via `l5-swagger` — auto-generated spec available at `/api/documentation`.
- **MCP server** (`/mcp/newsletter`) for AI integrations (Cursor, Claude Code, etc.) using `laravel/mcp`, authenticated with Sanctum Bearer tokens (`mcp` ability). Includes six tools: list campaigns, newsletter report, send history analysis, subscriber insights, generate email template HTML, and create newsletter message. Ships with a reusable `newsletter-assistant` prompt.
- **Policies** for all API-exposed models (Campaign, Message, Subscriber, Tag, Template) enforcing ownership-based authorization (removed in **2.0.1** in favor of shared access; see that release).
- **Eloquent API Resources** for consistent JSON serialization (CampaignResource, MessageResource, SubscriberResource, TagResource, TemplateResource).
- **Form request classes** for API validation (store/update for each resource, plus the newsletter report request).
- **NewsletterReportingService** — dedicated service class for building report payloads (summary, per-message stats, timeseries), shared between the API and MCP tools.
- **Testing tags** (`is_testing` on tags): optional flag in Filament when creating or editing a tag; indicator column in the tags table.
- When a message targets recipients **only via testing tags** (all tags marked as testing), its sends are **excluded from dashboard statistics** (emails sent, opens, clicks, bounces, send chart).
- After a testing-audience send **completes**, per-recipient `MessageSend` rows (and related bounces) are **removed**, so they no longer appear in send history.
- **Validation** on messages: testing tags and normal tags cannot be mixed on the same message.
- **User language** (`locale` on users): Italian, English, German, French, Spanish, or Portuguese selectable in the Filament **profile**; panel UI and notifications use the chosen locale.
- **Locale before login**: the Filament login page uses the browser `Accept-Language` header when it matches a supported code; otherwise defaults to English. New users inherit locale from the browser on creation.
- Full **translations** for all six supported languages (`de`, `en`, `es`, `fr`, `it`, `pt`) — including all new API token and MCP labels.

### Changed

- **Newsletter rate limits:** `NEWSLETTER_RATE_LIMIT_PER_MINUTE` is read from the environment again (alongside `NEWSLETTER_RATE_LIMIT_PER_HOUR` / `_PER_DAY`). Config and README describe rolling windows, queue `release()` behaviour, estimated send time, and worker/`retry_after` tuning.
- `Controller` base class now uses `AuthorizesRequests` trait for policy-based authorization in API controllers.
- `User` model updated with `HasApiTokens` trait (Sanctum) and locale support.
- Application routing now includes `api.php` and `ai.php` route files; Sanctum `abilities` middleware registered.

### New Dependencies

- `laravel/sanctum` ^4.0
- `laravel/mcp` ^0.6.5
- `darkaonline/l5-swagger` ^11.0

---

## [1.0.3] - 2026-04-08

### Added

- Campaign **slug** field (unique), pre-filled from the campaign name in the Filament form; automatic numeric suffix when the slug collides with an existing one.
- **UTM parameters** on outbound newsletter links (`utm_source=nl`, `utm_medium=newsletter`, `utm_campaign=<campaign slug>`, `utm_content=<message id>`), merged onto HTTP(S) URLs before click tracking.

---

## [1.0.2] - 2026-04-08

### Fixed

- Env issue while Composer installing

## Deleted

- MCP configurations

---

## [1.0.1] - 2026-04-08

### Fixed

- Issue related to Composer dependecies

---

## [1.0.0] - 2026-03-04

### Added

- **Subscriber Management**
    - CRUD operations for subscribers
    - CSV import and export
    - Tagging system
    - Status management (pending, confirmed, unsubscribed)
    - Double opt-in subscription flow

- **Campaigns & Messages**
    - Hierarchical campaign organization
    - Message creation with subject, content, and template selection
    - Message status workflow (draft, ready, sending, sent)
    - Immediate and scheduled sending

- **HTML Templates**
    - Customizable HTML templates
    - Placeholder support for personalization

- **Sending**
    - Queue-based email delivery
    - Scheduled sending via cron (`newsletter:send-scheduled`)
    - Rate limiting (per-minute, per-hour, per-day)

- **Tracking**
    - Open tracking
    - Click tracking
    - Unsubscribe tracking
    - Per-recipient send logs

- **Targeting**
    - Filter recipients by tags
    - Filter by subscriber status

- **Admin Panel (Filament 5)**
    - Dashboard with statistics and widgets
    - Subscribers, Campaigns, Messages, Templates, Tags resources
    - Multi-factor authentication (App, Email)
    - Top navigation layout

- **Public Routes**
    - `/subscribe` — subscription form and confirmation
    - `/unsubscribe/{subscriber}` — unsubscribe flow

- **Artisan Commands**
    - `newsletter:seed-data` — seed sample data
    - `newsletter:send-scheduled` — send scheduled messages
    - `newsletter:process-pending` — process pending queue
    - `newsletter:process-bounces` — process IMAP bounces
    - `newsletter:rate-limits` — display rate limit status

- **Bounce Detection**
    - IMAP integration for bounce processing
    - Scheduled `newsletter:process-bounces` every 15 minutes

- **Backup**
    - Spatie Laravel Backup integration
    - SFTP backup destination support
    - Daily backup schedule
