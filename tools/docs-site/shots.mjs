// The screenshots of the docs: Newsletter's real screens, from an installation seeded with the demo data.
//
//   php artisan migrate:fresh --seed --seeder=DemoSeeder && php artisan serve
//   cd tools/docs-site && npm install && node shots.mjs [--chrome=/path/to/chrome] [--server=127.0.0.1:8000] [name …]
//
// The browser opens http://newsletter.example.com and Chrome resolves it to --server, so the addresses on the screens
// (the endpoint of the Installation tab, share links) read like a real installation's.
//
// Each shot is a PNG of 1440×900 at 2× in .shots/ (not committed: media.mjs turns them into docs/img/shots/*.webp),
// and boxes.json keeps where the elements the clips point at are, as fractions of the picture.
// Nothing here saves anything: the shots can be taken again on the same data. Sign in as somebody whose language
// is English. --video also records the block editor at work (docs/media/block-editor.*; needs ffmpeg).

import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const here = dirname(fileURLToPath(import.meta.url));
const arg = (name, fallback) => process.argv.find((a) => a.startsWith(`--${name}=`))?.split('=').slice(1).join('=') ?? fallback;
const server = arg('server', '127.0.0.1:8000');
const base = arg('base', 'http://newsletter.example.com');
const chrome = arg('chrome');
const only = process.argv.slice(2).filter((a) => !a.startsWith('--'));
const out = join(here, '.shots');
await mkdir(out, { recursive: true });

const boxesFile = join(here, 'boxes.json');
const boxes = JSON.parse(await readFile(boxesFile, 'utf8').catch(() => '{}'));

const resolve = `--host-resolver-rules=MAP ${new URL(base).hostname} ${server}`;
const browser = await chromium.launch({ ...(chrome ? { executablePath: chrome } : {}), args: ['--no-sandbox', resolve] });

async function context(theme = 'light', viewport = { width: 1440, height: 900 }, scale = 2) {
    const ctx = await browser.newContext({ viewport, deviceScaleFactor: scale, colorScheme: theme, reducedMotion: 'reduce', timezoneId: 'Europe/Rome', locale: 'en-GB' });
    return ctx;
}

async function signIn(page) {
    await page.goto(`${base}/login`);
    await page.fill('#email', arg('email', 'admin@newsletter.test'));
    await page.fill('#password', arg('password', 'password'));
    await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/login')), page.click('button[type=submit]')]);
    // Single sign-on and security ask for the password once more.
    await page.goto(`${base}/settings/sso`);
    if (page.url().includes('confirm-password')) {
        await page.fill('#password', arg('password', 'password'));
        await Promise.all([page.waitForURL(/settings\/sso/), page.click('button[type=submit]')]);
    }
}

async function settle(page) {
    await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => undefined);
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(500);
}

/** Where an element is, as [x, y, width, height] fractions of the viewport. */
async function box(page, locator) {
    const b = await locator.first().boundingBox({ timeout: 2000 }).catch(() => null);
    const v = page.viewportSize();
    return b ? [b.x / v.width, b.y / v.height, b.width / v.width, b.height / v.height].map((n) => Math.round(n * 1000) / 1000) : null;
}

async function shot(page, name, marks = {}) {
    if (only.length && !only.includes(name)) return;
    await settle(page);
    boxes[name] = {};
    for (const [key, locator] of Object.entries(marks)) boxes[name][key] = await box(page, locator);
    await page.screenshot({ path: join(out, `${name}.png`) });
    process.stdout.write(`${name} `);
}

const ctx = await context();
const page = await ctx.newPage();
await signIn(page);

/** The address of the first record linked from a list page whose link text contains `text`. */
async function find(list, text = '', under = '/') {
    await page.goto(`${base}${list}`, { waitUntil: 'networkidle' });
    return page.evaluate(([wanted, prefix]) => {
        const record = /\/(?:[0-9a-f]{8}-[0-9a-f-]{27}|\d+)(?:\/edit)?$/;
        const link = [...document.querySelectorAll('main a[href], [data-slot="sidebar-inset"] a[href]')].find((a) => {
            const path = new URL(a.href).pathname;
            return path.startsWith(prefix) && record.test(path) && a.textContent.includes(wanted);
        });
        return link ? new URL(link.href).pathname.replace(/\/edit$/, '') : null;
    }, [text, under]);
}

// Where things are in the demo. What an installation does not have is skipped, with a note.
const sent = await find('/messages?status=sent');
const inBlocks = await find('/messages?search=Autumn', 'Autumn');
const draft = await find('/messages?status=draft', 'digest');
const automation = (await find('/automations', 'Welcome')) ?? (await find('/automations'));
const automationEvent = await find('/automations', 'purchase');
const segment = await find('/segments');
const subscriber = (sent && (await find(`${sent}?show=clicked`, '', '/subscribers/'))) ?? (await find('/subscribers?status=confirmed'));
const dataImport = await find('/imports');
const template = await find('/templates');

const text = (p, t) => p.getByText(t, { exact: true });
const button = (p, name) => p.getByRole('button', { name });
/** Scrolls until this text sits just under the bar at the top. */
const toTop = (p, t) => text(p, t).first().evaluate((el) => window.scrollTo({ top: el.getBoundingClientRect().top + window.scrollY - 72 }));
/** The palette of Add block: its tiles, not the blocks of the message with the same name. */
const tile = (p, name) => p.locator('[data-slot="popover-content"]').getByRole('button', { name });

/** name → [address, the elements the clips point at, { both themes, scroll to this text first }] */
const screens = {
    dashboard: ['/', (p) => ({ sent: text(p, 'Total Emails Sent'), opens: text(p, 'Open Rate'), chart: text(p, 'Sends') }), { themes: true }],
    reports: ['/reports', (p) => ({ download: button(p, /Download/), share: button(p, /Share/), period: p.getByRole('tab').first() }), { themes: true }],
    'message-report': [sent, (p) => ({ funnel: text(p, 'From sent to clicked'), share: button(p, /Share/), download: button(p, /Download/), opens: text(p, 'Open rate') }), { themes: true }],
    'composer-blocks': [inBlocks && `${inBlocks}/edit`, (p) => ({ add: button(p, 'Add block'), hero: button(p, /^Hero/), title: p.getByLabel('Title'), figures: button(p, /^Figures/), card: button(p, /^Card/), preview: text(p, 'Preview'), phone: p.getByRole('tab', { name: 'Phone' }), mode: p.getByRole('tab', { name: 'Blocks' }) }), { themes: true, scrollTo: 'Message Content' }],
    composer: [draft && `${draft}/edit`, (p) => ({ checklist: text(p, 'Before sending'), recipients: text(p, 'Recipients'), editor: text(p, 'Message Content'), test: button(p, /Send Test/) }), {}],
    email: [inBlocks && `${inBlocks}/preview`, () => ({}), {}],
    automation: [automation && `${automation}/edit`, (p) => ({ trigger: text(p, 'It starts when'), email: text(p, 'Send an email'), wait: text(p, 'Wait'), tag: text(p, 'Change a tag'), inside: text(p, 'Inside now'), pause: button(p, /Pause/) }), { themes: true }],
    'automation-event': [automationEvent && `${automationEvent}/edit`, (p) => ({ trigger: text(p, 'It starts when'), webhook: text(p, 'Call a webhook'), calls: text(p, 'Webhook calls') }), {}],
    automations: ['/automations', () => ({}), {}],
    segment: [segment && `${segment}/edit`, (p) => ({ rules: text(p, 'Rules'), save: button(p, 'Save') }), {}],
    segments: ['/segments', () => ({}), {}],
    subscribers: ['/subscribers', (p) => ({ import: p.getByRole('link', { name: /Import/ }) }), {}],
    subscriber: [subscriber, (p) => ({ timeline: text(p, 'Timeline'), details: text(p, 'Details') }), {}],
    import: [dataImport, () => ({}), {}],
    template: [template && `${template}/edit`, (p) => ({ preview: text(p, 'Preview'), history: button(p, /History/) }), {}],
    starters: ['/templates/starters', (p) => ({ use: button(p, 'Use this template'), showing: p.getByRole('tab', { name: 'Dark' }) }), {}],
    brand: ['/brand', (p) => ({ colours: text(p, 'Colours'), preview: text(p, 'Preview') }), {}],
    media: ['/media', () => ({}), {}],
    users: ['/users', () => ({}), {}],
    roles: ['/roles', () => ({}), {}],
    audit: ['/audit-log', () => ({}), {}],
    'api-tokens': ['/api-tokens', () => ({}), {}],
    sso: ['/settings/sso', () => ({}), {}],
    'mail-providers': ['/settings/sending', (p) => ({ add: button(p, /Add a provider/), order: text(p, 'In order') }), { themes: true }],
    swagger: ['/api/documentation', () => ({}), {}],
};

const dark = await context('dark');
const darkPage = await dark.newPage();
await signIn(darkPage);

for (const [name, [address, marks, { themes = false, scrollTo }]] of Object.entries(screens)) {
    if (!address) {
        if (!only.length || only.includes(name)) console.log(`\n${name}: skipped, this installation has no such record`);
        continue;
    }
    for (const [p, suffix] of themes ? [[page, ''], [darkPage, '-dark']] : [[page, '']]) {
        if (only.length && !only.includes(name + suffix)) continue;
        await p.goto(`${base}${address}`, { waitUntil: 'networkidle' });
        if (scrollTo) await toTop(p, scrollTo);
        await shot(p, name + suffix, suffix ? {} : marks(p));
    }
}

// The block editor in more states, for the clip that edits a message: the palette of Add block, its sections,
// an HTML block written by hand and moved to the top, the phone. The first block is open, so a new one goes under it.
const invitation = `<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr>
    <td style="padding:32px;background:#0f172a;border-radius:8px;text-align:center;font-family:Georgia,serif;color:#f5efe6">
      <p style="margin:0 0 8px;font:600 12px Arial,sans-serif;letter-spacing:3px;color:#f59e0b">TASTING NIGHT</p>
      <p style="margin:0;font-size:26px">Thursday 23 October, 7 pm</p>
      <p style="margin:10px 0 0;font:14px Arial,sans-serif;color:#cbd5e1">Via Roma 1, Milano · bring a friend, {{name}}</p>
    </td>
  </tr>
</table>`;
if (inBlocks && (!only.length || only.some((n) => n.startsWith('composer-blocks-')))) {
    await page.goto(`${base}${inBlocks}/edit`, { waitUntil: 'networkidle' });
    await toTop(page, 'Message Content');
    await button(page, 'Add block').click();
    await page.waitForTimeout(300);
    await shot(page, 'composer-blocks-menu', { sections: page.getByRole('tab', { name: 'Sections' }), hero: tile(page, /^Hero/), html: tile(page, /^HTML/), search: page.getByPlaceholder('Search').last() });
    await page.getByRole('tab', { name: 'Sections' }).click();
    await page.waitForTimeout(300);
    await shot(page, 'composer-blocks-sections', { sections: page.getByRole('tab', { name: 'Sections' }), first: tile(page, /^Opening/) });
    await page.getByRole('tab', { name: 'Blocks' }).last().click();
    await tile(page, /^HTML/).click();
    await page.waitForTimeout(1000);
    await button(page, 'Move up').nth(1).click();
    await page.locator('.cm-content').first().click();
    await page.keyboard.insertText(invitation);
    await page.waitForTimeout(1500);
    await toTop(page, 'Message Content');
    await shot(page, 'composer-blocks-html', { code: page.locator('.cm-editor').first(), preview: text(page, 'Preview') });
    await page.getByRole('tab', { name: 'Phone' }).click();
    await page.waitForTimeout(600);
    await shot(page, 'composer-blocks-phone', { phone: page.getByRole('tab', { name: 'Phone' }) });
}

// The gallery: Aurora opened to be made one's own (Cancel, never added). Then the Design tab of a template added from
// the gallery — Aurora, added once by hand: this script adds nothing — and the same in Automatic, seen as in dark mode.
if (!only.length || only.some((n) => ['starters-customise', 'template-design', 'template-design-dark'].includes(n))) {
    await page.goto(`${base}/templates/starters`, { waitUntil: 'networkidle' });
    await button(page, 'Use this template').nth(1).click();
    await page.waitForTimeout(1500);
    await shot(page, 'starters-customise', { appearance: text(page, 'Appearance'), palettes: text(page, 'Colours'), add: button(page, 'Add to my templates'), preview: text(page, 'Preview') });
    await page.keyboard.press('Escape');
    const designed = await find('/templates', 'Aurora');
    if (!designed) {
        console.log('\ntemplate-design: skipped, add Aurora from the gallery first');
    } else {
        await page.goto(`${base}${designed}/edit`, { waitUntil: 'networkidle' });
        await page.waitForTimeout(1500);
        await shot(page, 'template-design', { design: page.getByRole('tab', { name: /Design/ }), html: page.getByRole('tab', { name: /HTML/ }), layout: text(page, 'Layout'), preview: text(page, 'Preview') });
        await page.getByRole('radio', { name: 'Automatic' }).click();
        await page.getByRole('tab', { name: 'As in dark mode' }).click();
        await page.waitForTimeout(1500);
        await shot(page, 'template-design-dark', { appearance: text(page, 'Appearance'), dark: page.getByRole('tab', { name: 'As in dark mode' }) });
    }
}

// The search field: pages and records together, each kind only for who may see it.
if (!only.length || only.includes('search')) {
    await page.goto(`${base}/`, { waitUntil: 'networkidle' });
    await page.keyboard.press('Control+k');
    await page.getByPlaceholder(/Search/).last().fill('welcome');
    await page.waitForTimeout(1200);
    await shot(page, 'search');
    await page.keyboard.press('Escape');
}

// What people who are not signed in see, and a phone.
if (!only.length || only.includes('subscribe')) {
    const visitor = await (await context()).newPage();
    await visitor.goto(`${base}/subscribe`);
    await shot(visitor, 'subscribe');
}
if (!only.length || only.includes('unsubscribe')) {
    // Somebody who chose a category: the search field knows the tag, the list of who has it gives the person.
    const category = await page.evaluate(() => fetch('/search?q=News', { headers: { Accept: 'application/json' } }).then((r) => r.json()).then((found) => found.groups.find((g) => g.type === 'tags')?.items[0]?.href ?? null));
    const reader = category && (await find(`${category}&status=confirmed`, '', '/subscribers/'));
    if (reader) {
        const visitor = await (await context()).newPage();
        await visitor.goto(`${base}${reader.replace('/subscribers/', '/unsubscribe/')}`);
        await shot(visitor, 'unsubscribe');
    } else {
        console.log('\nunsubscribe: skipped, nobody here chose a public category');
    }
}
if (!only.length || only.includes('mobile-reports')) {
    const phone = await (await context('light', { width: 390, height: 844 }, 3)).newPage();
    await signIn(phone);
    await phone.goto(`${base}/reports`);
    await shot(phone, 'mobile-reports');
}

await writeFile(boxesFile, `${JSON.stringify(boxes, null, 2)}\n`);
console.log('\nboxes.json written');

// The block editor at work, recorded: the frames come from the browser each time the page changes, ffmpeg joins them.
// Nothing is saved: the hero's new title and colour stay in the page.
if (process.argv.includes('--video') && inBlocks) {
    const { spawnSync } = await import('node:child_process');
    const { mkdirSync, rmSync, writeFileSync } = await import('node:fs');
    const media = join(here, '../../docs/media');
    if (spawnSync('ffmpeg', ['-version']).status !== 0) {
        console.log('recording skipped: ffmpeg is not installed');
    } else {
        const video = await browser.newContext({ viewport: { width: 1280, height: 800 }, locale: 'en-GB' });
        const p = await video.newPage();
        await signIn(p);
        await p.goto(`${base}${inBlocks}/edit`, { waitUntil: 'networkidle' });
        await toTop(p, 'Message Content');
        await p.waitForTimeout(1500);
        const frames = [];
        const session = await video.newCDPSession(p);
        session.on('Page.screencastFrame', ({ data, metadata, sessionId }) => {
            frames.push({ data, at: metadata.timestamp });
            session.send('Page.screencastFrameAck', { sessionId }).catch(() => undefined);
        });
        await session.send('Page.startScreencast', { format: 'jpeg', quality: 90, everyNthFrame: 1 });
        await p.waitForTimeout(1200);
        // The Autumn message starts with a hero, open as the first block is.
        const title = p.getByLabel('Title', { exact: true });
        await title.click();
        await title.fill('');
        await title.pressSequentially('Autumn Blend is back, {{name}}', { delay: 55 });
        await p.waitForTimeout(1800);
        await button(p, 'Secondary').click();
        await p.waitForTimeout(1800);
        await button(p, 'Gradient').click();
        await p.waitForTimeout(1500);
        await button(p, 'Add block').click();
        await p.waitForTimeout(1600);
        await p.getByRole('tab', { name: 'Sections' }).click();
        await p.waitForTimeout(1800);
        await p.keyboard.press('Escape');
        await p.waitForTimeout(700);
        await p.getByRole('tab', { name: 'Phone' }).click();
        await p.waitForTimeout(2200);
        await p.getByRole('tab', { name: 'Desktop' }).click();
        await p.waitForTimeout(1800);
        await session.send('Page.stopScreencast');
        const ended = Date.now() / 1000;
        const raw = join(media, 'raw');
        mkdirSync(raw, { recursive: true });
        const list = frames.map((frame, index) => {
            writeFileSync(join(raw, `${index}.jpg`), Buffer.from(frame.data, 'base64'));
            return `file '${index}.jpg'\nduration ${Math.max(0.02, (frames[index + 1]?.at ?? Math.max(ended, frame.at + 0.5)) - frame.at).toFixed(3)}`;
        });
        writeFileSync(join(raw, 'frames.txt'), `${list.join('\n')}\nfile '${frames.length - 1}.jpg'\n`);
        const encode = (...args) => spawnSync('ffmpeg', ['-y', '-loglevel', 'error', '-f', 'concat', '-safe', '0', '-i', join(raw, 'frames.txt'), '-vf', 'fps=30,format=yuv420p', '-an', ...args]);
        encode('-c:v', 'libvpx-vp9', '-b:v', '0', '-crf', '40', '-row-mt', '1', join(media, 'block-editor.webm'));
        encode('-c:v', 'libx264', '-crf', '28', '-preset', 'slow', '-movflags', '+faststart', join(media, 'block-editor.mp4'));
        writeFileSync(join(media, 'block-editor.jpg'), Buffer.from(frames.at(-1).data, 'base64'));
        rmSync(raw, { recursive: true });
        console.log(`recording: ${frames.length} frames → docs/media/block-editor.*`);
    }
}

// Single sign-on: a provider open on the roles claim and its rules; the sign-in page with the provider.
if (!only.length || only.includes('sso-provider')) {
    await page.goto(`${base}/settings/sso`, { waitUntil: 'networkidle' });
    await button(page, 'Actions').first().click();
    await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
    await page.waitForTimeout(600);
    await page.getByText('Claim that carries groups or roles').evaluate((el) => el.scrollIntoView({ block: 'start' }));
    await page.waitForTimeout(300);
    await shot(page, 'sso-provider', { claim: page.getByText('Claim that carries groups or roles'), rules: button(page, /Add a rule/) });
    await page.keyboard.press('Escape');
}
if (!only.length || only.includes('login')) {
    const visitor = await (await context()).newPage();
    await visitor.goto(`${base}/login`);
    await shot(visitor, 'login', { sso: visitor.getByText(/Continue with/).first() });
}

await browser.close();
