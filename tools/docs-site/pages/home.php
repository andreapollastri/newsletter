<?php

$faq = [
    ['Is Newsletter free?', 'Yes. Newsletter is open source under the MIT license. Install it on as many servers as you like and write to as many people as you like: no price per subscriber, no price per email, no plan to outgrow. You pay your server and your mail provider.'],
    ['What do I need to run it?', 'A server with PHP 8.4, Composer, Node 22 and a database Laravel supports (MySQL, MariaDB, PostgreSQL or SQLite), a queue worker and a cron entry for the scheduler. And a mail provider: any that Laravel can send through. <a href="https://cipi.sh/">Cipi</a> sets the server up with one command.'],
    ['Which mail providers work?', 'Any Laravel mail driver: SMTP, Amazon SES, Postmark, Resend, Mailgun, Brevo, Cloudflare, sendmail. Use several at once, in the order you choose and with the credits each one has: when one runs out or fails, the next takes over with the same email, so nothing is lost. Bounces and complaints come back through the webhooks of Resend, Postmark, Mailgun, Amazon SES and Brevo, or from a mailbox read over IMAP or POP3. The webhooks are tested against the providers’ documentation; they have not been tried with the live services yet.'],
    ['I run version 2. What happens to my data?', 'It stays where it is. An installation of 2.3 upgrades in place — by itself, if automatic updates are on: dates become UTC, roles become permissions, the old panel is removed. The <a href="/docs/upgrading/">upgrade guide</a> says what changes and what to check.'],
    ['Is it compliant with the GDPR?', 'It gives you the tools: double opt-in with proof of consent, a preference centre, export and erasure of a person’s data, a suppression list, tracking you can reduce or turn off, retention rules, an audit log. How you collect addresses and what you tell people is still yours to get right.'],
    ['Is it multilingual?', 'The interface and the public pages speak six languages — Italian, English, French, German, Spanish, Portuguese — and every person chooses their own. The content of a message is written once: there are no per-language versions of the same message yet.'],
    ['Can I try it before sending anything?', 'Yes. <code>php artisan newsletter:seed-data</code> fills it with four hundred subscribers, sent messages with opens, clicks and bounces, and a welcome series with people at every step. Most of what you see on this site comes from it.'],
];

return [
    'path' => '/',
    'title' => 'Newsletter — Send newsletters from your own server',
    'seo_title' => 'Newsletter — A self-hosted newsletter system for Laravel',
    'description' => 'Newsletter is an open-source, self-hosted Laravel app for email newsletters: segments, a block editor, automations, A/B tests, reports to download and share, a privacy toolkit for the GDPR, a REST API and an MCP server.',
    'layout' => 'home',
    'og' => ['title' => 'Send newsletters. {Keep the list.}', 'kicker' => 'A newsletter system you host yourself'],
    'faq' => $faq,
    'body' => function () use ($faq) { ?>

<section class="hero">
  <div class="wrap hero-in">
    <a class="pill" href="/docs/changelog/"><b>v<?= e(VERSION) ?></b><span>Events and webhooks for automations, categories people choose, records in search</span><?= icon('arrow') ?></a>
    <h1>Send newsletters.<span class="line2"><span class="mark draw">Keep the list.</span></span></h1>
    <p class="lede">Newsletter is a Laravel app for <strong>email newsletters</strong>: segments and custom fields, a <strong>block editor</strong>, automations, A/B tests, and reports you can hand to a client. It runs on your server and sends through your mail provider. Self-hosted, open source, yours.</p>
    <div class="hero-cta">
      <a class="btn btn-primary" href="/docs/installation/">Install Newsletter <?= icon('arrow') ?></a>
      <a class="btn btn-ghost" href="#tour" data-play-clips="tour"><?= icon('play') ?> Watch it work</a>
    </div>
    <div class="install-wrap">
      <?= install(INSTALL, 'install-hero') ?>
      <div class="install-note hand" aria-hidden="true">then migrate, build, send<?= scribble(3) ?></div>
    </div>
    <p class="tagline">Write it. <strong>Send it. Read the numbers.</strong></p>
  </div>

  <div class="wrap">
    <div class="showcase reveal">
      <?= str_replace('<div class="clips" data-clips>', '<div class="clips" data-clips id="tour">', clips(['write', 'design', 'check', 'automate', 'read', 'audience', 'team', 'access'])) ?>
      <div class="annot annot-l" aria-hidden="true">real screens, in motion<?= scribble(2) ?></div>
    </div>
    <div class="agents">
      Sends through
      <ul><li>SMTP</li><li>Amazon SES</li><li>Postmark</li><li>Resend</li><li>Mailgun</li><li>Brevo</li><li>Cloudflare</li><li>several at once</li></ul>
    </div>
  </div>
</section>


<section class="section section-alt">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">Why</span>
      <h2>A newsletter tool you own,<br>for the list you built.</h2>
      <p>Hosted services charge by subscriber and keep your list on their servers. Newsletter is a Laravel app like yours: it runs next to them, keeps every address in your database, and does what a team needs to write, send and measure — well.</p>
    </div>
    <div class="trio">
      <div class="card reveal">
        <div class="was">“what will it cost at fifty thousand?”</div>
        <h3>No price per subscriber</h3>
        <p>The list can grow without the bill growing with it. You pay a server and the emails your provider sends, at your provider’s price.</p>
      </div>
      <div class="card reveal">
        <div class="was">“where is my list, exactly?”</div>
        <h3>Your database, your rules</h3>
        <p>Subscribers, consent, opens and clicks stay with you. Export them, erase a person, set how long details are kept, or turn tracking off.</p>
      </div>
      <div class="card reveal">
        <div class="was">“can the client see how it went?”</div>
        <h3>Reports you can hand over</h3>
        <p>Every message has a report: as a PDF or an Excel file, by a link that expires, or by email every week.</p>
      </div>
    </div>
  </div>
</section>

<?= mk_videos(['Watch', 'Newsletter, <span class="mark">in a minute</span>', 'A hand-drawn explainer, then the real panel at work. Pick one, sound on.'], ['what-is-newsletter', 'demo-panel']) ?>

<section class="section">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">01 — Writing</span>
        <h2>Write in blocks, see the email as you go</h2>
        <p>Headings, texts, pictures, heroes, cards, figures, coupons, your own HTML: a message is a list of blocks, and the preview beside it is drawn by the server — so it is exactly what will be stored and sent. Or write it as plain rich text, or bring your own HTML template.</p>
        <ul class="ticks">
          <li><strong>A brand kit</strong> — colours, font, corners and logo, set once: messages, templates and the public pages all wear it</li>
          <li><strong>Saved blocks</strong> — a signature, a footer note, an offer box, one click away</li>
          <li><strong>Ten gallery layouts</strong> — light, dark or automatic, in your colours, restyled from a Design tab without touching any HTML</li>
          <li><strong>Version history</strong> — every save, to compare and restore</li>
        </ul>
        <a class="more" href="/docs/writing-messages/">Writing messages <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <div class="frame"><div class="frame-bar" aria-hidden="true"><i></i><i></i><i></i><span>newsletter.example.com/messages/01a2…/edit</span></div><video controls muted playsinline preload="none" poster="<?= media('/media/block-editor.jpg') ?>" width="1280" height="800" aria-label="A recording of the block editor: the title of a hero is rewritten and its colour changed, the palette of Add block opens on its blocks and sections, the preview follows and then switches to the width of a phone"><source src="<?= media('/media/block-editor.webm') ?>" type="video/webm"><source src="<?= media('/media/block-editor.mp4') ?>" type="video/mp4"></video></div>
        <div class="media-note" style="left:-30px;bottom:-70px" aria-hidden="true">recorded, not drawn — press play<?= scribble(1) ?></div>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="feature flip">
      <div class="feature-text reveal">
        <span class="eyebrow">02 — Audience</span>
        <h2>The right people, described by rules</h2>
        <p>Tags and your own custom fields on every subscriber, and segments built from them: who has a tag, who lives where, who opened something in the last ninety days. A segment is worked out when the message leaves, so it is never stale.</p>
        <ul class="ticks">
          <li>The count follows the rules as you write them</li>
          <li>Imports of CSV and Excel are tried first, and can be undone</li>
          <li>A timeline of everything that happened to each person</li>
        </ul>
        <a class="more" href="/docs/audience/">Subscribers, fields and segments <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('segment', 'The segment editor: rules on tags, custom fields and activity, with the number of people who match', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">03 — Automations</span>
        <h2>A welcome series that runs itself</h2>
        <p>Emails, waits, tags and calls to a webhook, in the order you set. It starts when somebody confirms their subscription, receives a tag, or when another system says something happened — a purchase, a booking — and each person goes through it on their own clock.</p>
        <ul class="ticks">
          <li>Each email is an ordinary message, with its own report</li>
          <li>How many people are waiting at every step</li>
          <li>Events come in by API or by a webhook address; calls going out are signed and retried</li>
          <li>Whoever unsubscribes leaves the sequence</li>
        </ul>
        <a class="more" href="/docs/automations/">How automations work <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('automation', 'The automation builder: a welcome series of three emails, two waits and a tag, with the people at each step', ['bare' => true]) ?>
        <div class="media-note" style="left:-30px;bottom:-70px" aria-hidden="true">28 inside, 39 finished<?= scribble(1) ?></div>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt" id="screens">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">04 — The panel</span>
      <h2>A new interface, light and dark, on a phone too</h2>
      <p>Version 3 is written again on <a href="https://ui.shadcn.com/">shadcn/ui</a>, in six languages, with <kbd>⌘K</kbd> to jump anywhere and every date in your time zone.</p>
    </div>
    <?php $tour = [
        ['dashboard', 'Dashboard', 'The numbers of the period and a daily chart of sends and opens, by campaign.'],
        ['reports', 'Reports', 'The period against the one before, the growth of the list, the hours people open at.'],
        ['message-report', 'One message', 'From sent to clicked, links, bounces, unsubscribes and their reasons, and who did what.'],
        ['subscriber', 'A subscriber', 'Profile, custom fields, consent, and a timeline of everything that happened.'],
        ['import', 'Import', 'A trial run says what would be added, updated and left out before anything changes.'],
        ['starters', 'Templates', 'Ten layouts in the colours of your brand kit, light, dark or automatic, to restyle from a Design tab — or your own HTML in a code editor.'],
        ['dashboard-dark', 'Dark', 'Light, dark, or the system’s.'],
    ]; ?>
    <div class="tour-tabs" role="tablist" aria-label="The panel" data-tabs>
      <?php foreach ($tour as $i => [$n, $label]): ?><button type="button" role="tab" id="tab-<?= $n ?>" aria-controls="panel-<?= $n ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" tabindex="<?= $i === 0 ? '0' : '-1' ?>"><?= e($label) ?></button><?php endforeach ?>
    </div>
    <?php foreach ($tour as $i => [$n, $label, $text]): ?>
      <div class="tour-panel" role="tabpanel" id="panel-<?= $n ?>" aria-labelledby="tab-<?= $n ?>"<?= $i === 0 ? '' : ' hidden' ?>>
        <?= shot($n, 'The '.$label.' screen of Newsletter', ['bare' => true, 'sizes' => '(max-width: 1200px) 100vw, 1150px']) ?>
        <p><?= e($text) ?></p>
      </div>
    <?php endforeach ?>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="feature flip">
      <div class="feature-text reveal">
        <span class="eyebrow">05 — Sending</span>
        <h2>On your queue, through your provider</h2>
        <p>A message leaves now or at the time you set, on Laravel’s standard queue, with the limits you give it. A checklist reads it first: sender, audience, unsubscribe link, postal address, broken links, size.</p>
        <ul class="ticks">
          <li><strong>A/B tests</strong> — up to four subjects on part of the audience; the best goes to the rest</li>
          <li><strong>Pause, resume, stop</strong> — and nobody receives a message twice</li>
          <li><strong>Several providers</strong> — in your order, with their credits, and the next one takes over when one fails</li>
          <li><strong>Bounces and complaints</strong> — from each provider’s webhooks, or an IMAP or POP3 mailbox</li>
          <li><strong>One-click unsubscribe</strong> — the headers Gmail and Yahoo ask for</li>
        </ul>
        <a class="more" href="/docs/sending-newsletters/">Sending, step by step <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('composer', 'The composer: the content of a message, the checklist before sending and the audience with its estimated recipients', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">06 — API and MCP</span>
        <h2>For your code, and for your AI client</h2>
        <p>A versioned REST API, described with OpenAPI, for everything from subscribers to automations. And an MCP server: Claude Code, Cursor and other clients read the history and the reports, build segments and write drafts in your brand, with a token that can be read-only — they never see an address, and sending stays with a person who has the right to send.</p>
        <ul class="ticks">
          <li>One token per integration, with only the abilities you give it</li>
          <li>Errors as problem details, a rate limit per token</li>
          <li>The addresses of version 2 keep answering</li>
        </ul>
        <a class="more" href="/docs/rest-api/">The API <?= icon('arrow') ?></a> &nbsp; <a class="more" href="/docs/mcp-server/">The MCP server <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= term([
            ['c' => 'curl https://newsletter.example.com/api/v1/segments/preview \\'],
            ['o' => [['  -H ', 'dim'], ['"Authorization: Bearer $TOKEN"', 'str'], [' \\', 'dim']], 'd' => 100],
            ['o' => [['  -d ', 'dim'], ['\'{"rules": {"match": "all", "rules": [', 'str']], 'd' => 100],
            ['o' => [['        {"field": "tag", "operator": "has", "value": "…"},', 'str']], 'd' => 100],
            ['o' => [['        {"field": "opened", "operator": "in_last_days", "value": 90}]}}\'', 'str']], 'd' => 100],
            ['o' => [['{', 'dim'], ['"matching"', 'key'], [': 128, ', 'dim'], ['"confirmed"', 'key'], [': 121', 'dim'], ['}', 'dim']], 'd' => 700],
            ['wait' => 500],
            ['c' => 'claude "How did the August digest do?"'],
            ['o' => [['tool ', 'dim'], ['message-report', 'key']], 'd' => 600],
            ['o' => 'Sent to 213 people: 41.9% opened it, 11.9% clicked,', 'd' => 500],
            ['o' => '3 addresses bounced and 4 people unsubscribed.', 'd' => 100],
        ], ['title' => 'newsletter — api and mcp', 'prompt' => '~$']) ?>
      </div>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">And also</span>
      <h2>What a team needs around it</h2>
    </div>
    <div class="connectors">
      <?php foreach ([
          ['/docs/people-roles-permissions/', 'users', 'Roles', 'Four roles and your own, from a matrix'],
          ['/docs/sign-in-security/', 'fingerprint', 'Passkeys and 2FA', 'Authenticator app, codes by email, recovery codes'],
          ['/docs/single-sign-on/', 'key', 'Single sign-on', 'Entra ID, Google, Okta, Keycloak…'],
          ['/docs/privacy-gdpr/', 'shield', 'Privacy', 'Consent, erasure, tracking modes'],
          ['/docs/reports/', 'activity', 'Reports', 'PDF, Excel, share links, by email'],
          ['/docs/languages-time-zones/', 'globe', 'Six languages', 'And every date in your time zone'],
          ['/docs/updates/', 'refresh', 'Self-updates', 'Nightly, with backup and rollback'],
          ['/docs/mail-providers/', 'mail', 'Mail providers', 'SES, Resend, Mailgun, Postmark, Brevo, SMTP — with fallback'],
      ] as [$href, $i, $n, $t]): ?>
        <a class="connector reveal" href="<?= $href ?>"><?= icon($i) ?><span><b><?= e($n) ?></b><span><?= e($t) ?></span></span></a>
      <?php endforeach ?>
    </div>
  </div>
</section>

<?= mk_trust(['Security · GDPR · ownership', 'A list you own,<br>and can defend.', 'Your subscribers are personal data, and your list is worth more than any plan. Keep both on your server, with consent you can prove and rights you can honour in one click.'], [
    ['server', 'You own the list', 'Subscribers, consents, messages and statistics live in your database. No per-contact price, no export to beg for.', ['Self-hosted, MIT licence', 'Any Laravel mail driver: SES, Resend, SMTP…', 'No lock-in: switch providers, or use several', 'Import and export, safely']],
    ['scale', 'GDPR, built in', 'The toolkit a data protection officer asks for, not a checkbox.', ['Double opt-in with proof of consent', 'One-click unsubscribe and a preference centre', 'Access, portability and erasure per person', 'Tracking full, without details, or off']],
    ['shield', 'Secure by default', 'Every person with the role they need, and every change on the record.', ['Roles and a permission matrix', 'Passkeys, two factors, single sign-on', 'A hashed suppression list, an audit log']],
], 'privacy-gdpr') ?>

<?= mk_audiences(['Built for', 'One newsletter system,<br>four ways to use it', 'No per-contact pricing, so it grows with you instead of billing you.'], [
    ['code', 'Developers', 'A Laravel app you can read, extend and integrate.', ['REST API with OpenAPI', 'MCP server for AI clients', 'The standard Laravel queue and mailer']],
    ['building', 'Agencies', 'Newsletters for your clients, with the right people writing, sending and reading.', ['Editors who cannot send, analysts who only read', 'Brand kits and templates', 'Reports to download, share and schedule']],
    ['cloud', 'Hosting providers', 'Offer newsletters to your customers on your own infrastructure, without a SaaS in between.', ['One install per customer or brand', 'Their own sending domain and driver', 'Six languages, every time zone']],
    ['server', 'Sysadmins & DPOs', 'A system you can run boringly and answer for in an audit.', ['Retention applied every night', 'Audit log, single sign-on', 'Self-updates and scheduled tasks']],
]) ?>

<?= mk_family(['Works with', 'Part of a family of tools<br>you host yourself', 'Deploy it in minutes, sign in with the accounts you already have.'], [
    ['Cipi', 'https://cipi.sh/', 'Newsletter is a Laravel app: Cipi deploys it on your own VPS with zero downtime, HTTPS, the queue worker and the scheduler. The guide is in Production.', 'Take it to production'],
    ['Checkin', 'https://github.com/andreapollastri/checkin', 'Single sign-on with Checkin, the family’s own login portal, among the presets — roles read from its claims.', 'Single sign-on'],
]) ?>

<section class="section section-alt" id="quickstart">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">Quickstart</span>
      <h2>Five steps, a few minutes</h2>
      <p>Clone it, set it up, build it, try the demo if you like — then run it.</p>
    </div>
    <?= install_player() ?>
    <p style="text-align:center;margin-top:44px"><a class="btn btn-primary" href="/docs/installation/">Read the full guide <?= icon('arrow') ?></a></p>
  </div>
</section>

<section class="section" id="questions">
  <div class="wrap">
    <div class="section-head reveal"><span class="eyebrow">Questions</span><h2>Asked before installing</h2></div>
    <div class="faq">
      <?php foreach ($faq as [$q, $a]): ?><details><summary><?= e($q) ?></summary><p><?= $a ?></p></details><?php endforeach ?>
    </div>
  </div>
</section>

<section class="cta-band">
  <svg class="sketch-ring" viewBox="0 0 100 100" aria-hidden="true"><path d="M50 4C76 3 97 22 96 50S74 97 48 96 3 76 4 49 26 5 52 6" fill="none" stroke="currentColor" stroke-width=".9" stroke-linecap="round"/></svg>
  <?= logo() ?>
  <h2>Send newsletters. Keep the list.</h2>
  <p>Open source, MIT. One Laravel app, your mail provider, your database.</p>
  <div style="margin-top:32px"><?= install(INSTALL, 'install-cta') ?></div>
  <div class="hero-cta"><a class="btn btn-primary" href="/docs/installation/">Get started <?= icon('arrow') ?></a><a class="btn btn-ghost" href="<?= REPO ?>"><?= icon('github') ?> Star on GitHub</a></div>
</section>
<?php },
];
