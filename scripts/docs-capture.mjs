// Takes the screenshots and the short recording used by the website (docs/) and the README.
//
//   php artisan newsletter:seed-data && php artisan serve
//   npm run docs:capture
//
// It signs in and photographs real pages: nothing is drawn. Sign in as a person whose language is
// English. Pages that need a particular record (a message written in blocks, an import, a segment)
// are skipped, with a note, when the installation has none.
//
// Environment: BASE_URL (http://127.0.0.1:8000), EMAIL (admin@newsletter.test), PASSWORD (password),
// CHROME_PATH (a Chrome or Chromium to drive; otherwise the one Playwright installed), ONLY (a
// comma-separated list of names, to redo a few).
import { spawnSync } from 'node:child_process';
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:8000';
const email = process.env.EMAIL ?? 'admin@newsletter.test';
const password = process.env.PASSWORD ?? 'password';
const only = process.env.ONLY ? new Set(process.env.ONLY.split(',')) : null;
const images = 'docs/images';
const media = 'docs/media';
const desktop = { width: 1440, height: 900 };

mkdirSync(images, { recursive: true });
mkdirSync(media, { recursive: true });

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || undefined, args: ['--no-sandbox'] });

async function signedIn(options = {}) {
    const context = await browser.newContext({ viewport: desktop, locale: 'en-GB', ...options });
    const page = await context.newPage();
    await page.goto(`${base}/login`);
    await page.fill('#email', email);
    await page.fill('#password', password);
    await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/login')), page.click('button[type=submit]')]);

    return { context, page };
}

/** The address of the first link on a list page whose text contains `text` (any link to a record when empty). */
async function find(page, list, text = '', under = '/') {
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

async function shoot(page, name, { type = 'webp', quality = 84, full = false } = {}) {
    if (full) {
        const height = await page.evaluate(() => document.documentElement.scrollHeight);
        await page.setViewportSize({ width: page.viewportSize().width, height: Math.min(height, 4000) });
        await page.waitForTimeout(300);
    }
    const session = await page.context().newCDPSession(page);
    const { data } = await session.send('Page.captureScreenshot', { format: type, quality });
    writeFileSync(`${images}/${name}.${type === 'jpeg' ? 'jpg' : type}`, Buffer.from(data, 'base64'));
    console.log(`  ${name}`);
}

const light = await signedIn();
const dark = await signedIn({ colorScheme: 'dark' });

const sent = await find(light.page, '/messages?status=sent');
const inBlocks = await find(light.page, '/messages?search=Autumn', 'Autumn');
const draft = await find(light.page, '/messages?status=draft', 'digest');
const automation = await find(light.page, '/automations');
const segment = await find(light.page, '/segments');
// Somebody who clicked a message has the fullest timeline.
const subscriber = (sent && (await find(light.page, `${sent}?show=clicked`, '', '/subscribers/'))) ?? (await find(light.page, '/subscribers?status=confirmed'));
const dataImport = await find(light.page, '/imports');
const template = await find(light.page, '/templates');

/** name → [address, { both themes, scroll to this text first, anything `shoot` takes }] */
const pages = {
    dashboard: ['/', { themes: true }],
    reports: ['/reports', { themes: true }],
    'message-report': [sent, { themes: true }],
    'composer-blocks': [inBlocks && `${inBlocks}/edit`, { themes: true, scrollTo: 'Message Content' }],
    composer: [draft && `${draft}/edit`, {}],
    automation: [automation && `${automation}/edit`, { themes: true }],
    automations: ['/automations', {}],
    segment: [segment && `${segment}/edit`, {}],
    subscribers: ['/subscribers', {}],
    subscriber: [subscriber, {}],
    import: [dataImport, {}],
    template: [template && `${template}/edit`, {}],
    starters: ['/templates/starters', {}],
    brand: ['/brand', {}],
    media: ['/media', {}],
    users: ['/users', {}],
    roles: ['/roles', {}],
    audit: ['/audit-log', {}],
    'api-tokens': ['/api-tokens', {}],
    sso: ['/settings/sso', {}],
    swagger: ['/api/documentation', {}],
};

for (const [name, [address, { themes = false, scrollTo, ...options }]] of Object.entries(pages)) {
    if (only && !only.has(name)) {
        continue;
    }
    if (!address) {
        console.log(`  ${name}: skipped, this installation has no such record`);
        continue;
    }
    for (const [session, suffix] of themes ? [[light, ''], [dark, '-dark']] : [[light, '']]) {
        await session.page.setViewportSize(desktop);
        await session.page.goto(`${base}${address}`, { waitUntil: 'networkidle' });
        if (scrollTo) {
            await session.page.getByText(scrollTo, { exact: true }).first().evaluate((element) => window.scrollTo({ top: element.getBoundingClientRect().top + window.scrollY - 88 }));
        }
        await session.page.waitForTimeout(900);
        await shoot(session.page, `${name}${suffix}`, options);
    }
}

// The pages people who are not signed in see, the email itself, a phone, and the picture for link previews.
if (!only) {
    const visitor = await browser.newContext({ viewport: { width: 1100, height: 760 }, locale: 'en-GB' });
    const outside = await visitor.newPage();
    await outside.goto(`${base}/subscribe`, { waitUntil: 'networkidle' });
    await shoot(outside, 'subscribe');
    await visitor.close();

    if (inBlocks) {
        await light.page.setViewportSize({ width: 720, height: 900 });
        await light.page.goto(`${base}${inBlocks}/preview`, { waitUntil: 'networkidle' });
        await shoot(light.page, 'email', { full: true });
    }

    const phone = await signedIn({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true });
    await phone.page.goto(`${base}/reports`, { waitUntil: 'networkidle' });
    await phone.page.waitForTimeout(900);
    await shoot(phone.page, 'reports-phone');
    await phone.context.close();

    await light.page.setViewportSize({ width: 1200, height: 630 });
    await light.page.goto(`${base}/`, { waitUntil: 'networkidle' });
    await light.page.waitForTimeout(900);
    await shoot(light.page, 'og-dashboard', { type: 'jpeg', quality: 82 });
}

await light.context.close();
await dark.context.close();

// A short recording of the block editor: a heading is rewritten, a button is added, the preview follows.
// The frames come from the browser itself, each time the page changes, and ffmpeg joins them.
if (inBlocks && (!only || only.has('video'))) {
    if (spawnSync('ffmpeg', ['-version']).status !== 0) {
        console.log('  block-editor (recording): skipped, ffmpeg is not installed');
    } else {
        const { context, page } = await signedIn({ viewport: { width: 1280, height: 800 } });
        await page.goto(`${base}${inBlocks}/edit`, { waitUntil: 'networkidle' });
        await page.getByText('Message Content', { exact: true }).first().evaluate((element) => window.scrollTo({ top: element.getBoundingClientRect().top + window.scrollY - 72 }));
        await page.waitForTimeout(1500);

        const frames = [];
        const session = await context.newCDPSession(page);
        session.on('Page.screencastFrame', ({ data, metadata, sessionId }) => {
            frames.push({ data, at: metadata.timestamp });
            session.send('Page.screencastFrameAck', { sessionId }).catch(() => undefined);
        });
        await session.send('Page.startScreencast', { format: 'jpeg', quality: 90, everyNthFrame: 1 });
        await page.waitForTimeout(1200);

        await page.getByRole('button', { name: /^Heading/ }).first().click();
        const heading = page.getByPlaceholder('Write the heading');
        await heading.fill('');
        await heading.pressSequentially('Autumn Blend is back, {{name}}', { delay: 55 });
        await page.waitForTimeout(1800);

        await page.getByRole('button', { name: 'Add block' }).click();
        await page.waitForTimeout(500);
        await page.getByRole('menuitem', { name: 'Button' }).click();
        await page.getByLabel('Text on the button').pressSequentially('See the offer', { delay: 55 });
        await page.getByLabel('Where it leads').pressSequentially('https://example.com/offer', { delay: 30 });
        await page.waitForTimeout(2000);

        await page.getByRole('tab', { name: 'Phone' }).click();
        await page.waitForTimeout(2200);
        await page.getByRole('tab', { name: 'Desktop' }).click();
        await page.waitForTimeout(1800);
        await session.send('Page.stopScreencast');
        const ended = Date.now() / 1000;
        await context.close();

        const raw = `${media}/raw`;
        mkdirSync(raw, { recursive: true });
        const list = frames.map((frame, index) => {
            writeFileSync(`${raw}/${index}.jpg`, Buffer.from(frame.data, 'base64'));

            return `file '${index}.jpg'\nduration ${Math.max(0.02, (frames[index + 1]?.at ?? Math.max(ended, frame.at + 0.5)) - frame.at).toFixed(3)}`;
        });
        writeFileSync(`${raw}/frames.txt`, `${list.join('\n')}\nfile '${frames.length - 1}.jpg'\n`);

        const encode = (...args) => spawnSync('ffmpeg', ['-y', '-loglevel', 'error', '-f', 'concat', '-safe', '0', '-i', `${raw}/frames.txt`, '-vf', 'fps=30,format=yuv420p', '-an', ...args]).status === 0;
        encode('-c:v', 'libvpx-vp9', '-b:v', '0', '-crf', '40', '-row-mt', '1', `${media}/block-editor.webm`);
        encode('-c:v', 'libx264', '-crf', '28', '-preset', 'slow', '-movflags', '+faststart', `${media}/block-editor.mp4`);
        writeFileSync(`${media}/block-editor.jpg`, Buffer.from(frames.at(-1).data, 'base64'));
        rmSync(raw, { recursive: true });
        console.log(`  block-editor (recording, ${frames.length} frames)`);
    }
}

await browser.close();
