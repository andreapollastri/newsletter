// Writes the documentation pages of the website (docs/docs/) from README.md, UPGRADING.md and
// CHANGELOG.md, so there is one text to keep right. No dependencies, no build step when publishing:
// the pages are committed.
//
//   npm run docs:build
import { mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';

const site = 'https://newsletter.web.ap.it';
const out = 'docs/docs';

/** The menu: group → README sections (or whole files), each becoming one page. */
const menu = [
    ['Start', ['Features', 'Requirements', 'Installation', 'Configuration', 'Quick Start']],
    ['Audience', ['Audience']],
    ['Content', ['Writing Messages', 'Version History']],
    ['Sending', ['Sending Newsletters', 'Automations', 'Delivery Events', 'Rate Limiting', 'Testing Tags']],
    ['Reports', ['Reports']],
    ['People and security', ['People, Roles & Permissions', 'Sign-in & Security', 'Single Sign-On']],
    ['Privacy', ['Privacy & GDPR']],
    ['Developers', ['REST API', 'MCP Server (AI Integrations)', 'Public Routes']],
    ['Operations', ['Languages & Time Zones', 'Scheduled Tasks', 'Artisan Commands', 'Updates', 'Take it to production — cipi.sh', 'Troubleshooting']],
    ['Version 3', ['file:UPGRADING.md', 'file:CHANGELOG.md']],
];

const slug = (text) => text.toLowerCase().replace(/[^a-z0-9 -]/g, '').trim().replace(/\s+/g, '-');
const escape = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

// ---- the sources ------------------------------------------------------------------------------

const readme = readFileSync('README.md', 'utf8');
const sections = Object.fromEntries(readme.split(/\n(?=## )/).slice(1).map((part) => {
    const [heading, ...body] = part.split('\n');

    return [heading.slice(3).trim(), body.join('\n').replace(/\n---\s*$/, '').trim()];
}));

const pages = menu.flatMap(([group, entries]) => entries.map((entry) => {
    if (entry.startsWith('file:')) {
        const [heading, ...body] = readFileSync(entry.slice(5), 'utf8').split('\n');
        const title = heading.replace(/^# /, '').trim();

        return { group, title, file: entry.slice(5), slug: slug(entry.slice(5).replace('.md', '')), markdown: body.join('\n').trim() };
    }
    if (!(entry in sections)) {
        throw new Error(`README.md has no "## ${entry}" section`);
    }

    return { group, title: entry.replace(' (AI Integrations)', '').replace(' — cipi.sh', ''), slug: entry === 'Features' ? 'index' : slug(entry), markdown: sections[entry], anchor: slug(entry) };
}));

// Where every heading of the README lives, so links between sections become links between pages.
const anchors = {};
for (const page of pages) {
    if (page.anchor) {
        anchors[page.anchor] = `${page.slug}.html`;
    }
    for (const [, title] of page.markdown.matchAll(/^#{2,4} (.+)$/gm)) {
        anchors[slug(title)] ??= `${page.slug}.html#${slug(title)}`;
    }
}

// ---- Markdown, as much of it as these files use --------------------------------------------------

function inline(text) {
    const kept = [];
    const keep = (html) => `\u0000${kept.push(html) - 1}\u0000`;

    text = text.replace(/`([^`]+)`/g, (_, code) => keep(`<code>${escape(code)}</code>`));
    text = text.replace(/<(img|br|kbd|\/kbd)\b[^>]*>/g, (tag) => keep(tag.replace('docs/images/', '../images/')));
    text = escape(text)
        .replace(/!\[([^\]]*)\]\(([^)]+)\)/g, (_, alt, source) => `<img src="${source.replace(/^docs\//, '../')}" alt="${alt}" loading="lazy">`)
        .replace(/\[([^\]]+)\]\(([^)]+)\)/g, (_, label, target) => `<a href="${link(target)}">${label}</a>`)
        .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
        .replace(/(^|[\s(])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>');

    return text.replace(/\u0000(\d+)\u0000/g, (_, position) => kept[Number(position)]);
}

function link(target) {
    if (target.startsWith('#')) {
        return anchors[target.slice(1)] ?? target;
    }
    if (target === 'UPGRADING.md' || target === 'CHANGELOG.md') {
        return `${slug(target.replace('.md', ''))}.html`;
    }

    return target.replace(/^docs\//, '../');
}

function render(markdown) {
    const lines = markdown.split('\n');
    const html = [];
    const headings = [];
    let index = 0;

    const list = (indent) => {
        const ordered = /^\s*\d+\. /.test(lines[index]);
        const items = [];
        while (index < lines.length) {
            const match = lines[index].match(/^(\s*)([-*]|\d+\.) (.*)$/);
            if (!match || match[1].length < indent) {
                break;
            }
            if (match[1].length > indent) {
                items[items.length - 1] += list(match[1].length);
                continue;
            }
            let item = inline(match[3]);
            index++;
            // What follows an item, indented or after an empty line inside the list, belongs to it.
            while (index < lines.length && (/^\s{2,}\S/.test(lines[index]) && !/^\s*([-*]|\d+\.) /.test(lines[index]) || (lines[index] === '' && /^(```|\s{2,}\S)/.test(lines[index + 1] ?? '') && !/^\s*([-*]|\d+\.) /.test(lines[index + 1])))) {
                if (lines[index].trim().startsWith('```')) {
                    item += code();
                } else if (lines[index].trim() !== '') {
                    item += ` ${inline(lines[index].trim())}`;
                    index++;
                } else {
                    index++;
                }
            }
            if (lines[index] === '' && /^```/.test(lines[index + 1] ?? '')) {
                index++;
                item += code();
            }
            items.push(item);
            if (lines[index] === '' && /^\s*([-*]|\d+\.) /.test(lines[index + 1] ?? '')) {
                index++;
            }
        }

        return `<${ordered ? 'ol' : 'ul'}>${items.map((item) => `<li>${item}</li>`).join('')}</${ordered ? 'ol' : 'ul'}>`;
    };
    const code = () => {
        const body = [];
        index++;
        while (index < lines.length && !lines[index].trim().startsWith('```')) {
            body.push(lines[index++]);
        }
        index++;

        return `<pre><code>${escape(body.join('\n'))}</code></pre>`;
    };

    while (index < lines.length) {
        const line = lines[index];
        if (line.trim() === '' || /^---+$/.test(line.trim())) {
            index++;
        } else if (line.startsWith('```')) {
            html.push(code());
        } else if (/^#{2,4} /.test(line)) {
            const level = line.match(/^#+/)[0].length;
            const title = line.slice(level + 1).trim();
            const id = slug(title.replace(/\[([^\]]+)\]\([^)]+\)/g, '$1'));
            headings.push({ level, title: title.replace(/[`*]/g, '').replace(/\[([^\]]+)\]\([^)]+\)/g, '$1'), id });
            html.push(`<h${level} id="${id}"><a href="#${id}">${inline(title.replace(/\[([^\]]+)\]\([^)]+\)/g, '$1'))}</a></h${level}>`);
            index++;
        } else if (line.startsWith('|') && /^\|[\s:|-]+\|$/.test((lines[index + 1] ?? '').trim())) {
            const cells = (row) => row.trim().replace(/^\||\|$/g, '').split(/(?<!\\)\|/).map((cell) => inline(cell.trim()));
            const head = cells(line);
            const rows = [];
            index += 2;
            while (index < lines.length && lines[index].startsWith('|')) {
                rows.push(cells(lines[index++]));
            }
            html.push(`<div class="table"><table><thead><tr>${head.map((cell) => `<th>${cell}</th>`).join('')}</tr></thead><tbody>${rows.map((row) => `<tr>${row.map((cell) => `<td>${cell}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`);
        } else if (/^\s*([-*]|\d+\.) /.test(line)) {
            html.push(list(line.match(/^\s*/)[0].length));
        } else if (line.startsWith('>')) {
            const quote = [];
            while (index < lines.length && lines[index].startsWith('>')) {
                quote.push(lines[index++].replace(/^> ?/, ''));
            }
            html.push(`<blockquote><p>${inline(quote.join(' '))}</p></blockquote>`);
        } else {
            const paragraph = [];
            while (index < lines.length && lines[index].trim() !== '' && !/^(```|#{2,4} |\||>|\s*([-*]|\d+\.) )/.test(lines[index])) {
                paragraph.push(lines[index++].trim());
            }
            html.push(/^<img\b/.test(paragraph[0]) ? inline(paragraph.join(' ')) : `<p>${inline(paragraph.join(' '))}</p>`);
        }
    }

    return { html: html.join('\n'), headings };
}

// ---- the pages ---------------------------------------------------------------------------------

const wordmark = '<svg viewBox="0 0 620 78" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><text x="0" y="62" textLength="620" lengthAdjust="spacingAndGlyphs" font-family="Space Grotesk, sans-serif" font-size="72" font-weight="700"><tspan fill="#121a24">NEWS</tspan><tspan fill="#1d6fd8">LETTER</tspan></text></svg>';
const fonts = '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=Source+Sans+3:ital,wght@0,400;0,600;0,700;1,400&family=Space+Grotesk:wght@600;700&display=swap" rel="stylesheet">';

rmSync(out, { recursive: true, force: true });
mkdirSync(out, { recursive: true });

const search = [];
const text = (html) => html.replace(/<pre>[\s\S]*?<\/pre>/g, ' ').replace(/<[^>]+>/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/\s+/g, ' ').trim();

pages.forEach((page, position) => {
    const { html, headings } = render(page.markdown);
    const side = menu.map(([group]) => `<h2>${group}</h2><ul>${pages.filter((other) => other.group === group).map((other) => `<li><a href="${other.slug}.html"${other === page ? ' aria-current="page"' : ''}>${escape(other.title)}</a></li>`).join('')}</ul>`).join('');
    const previous = pages[position - 1];
    const next = pages[position + 1];
    const description = text(html).slice(0, 155).replace(/"/g, '&quot;');

    writeFileSync(`${out}/${page.slug}.html`, `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${escape(page.title)} — Newsletter documentation</title>
<meta name="description" content="${description}">
<link rel="canonical" href="${site}/docs/${page.slug === 'index' ? '' : `${page.slug}.html`}">
<meta property="og:title" content="${escape(page.title)} — Newsletter documentation">
<meta property="og:image" content="${site}/images/og-dashboard.jpg">
<meta name="theme-color" content="#1d6fd8">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
${fonts}
<link rel="stylesheet" href="../assets/site.css">
</head>
<body>
<header class="bar"><div class="wrap bar-in">
<a class="brand" href="../" aria-label="Newsletter, home">${wordmark}</a>
<nav aria-label="Site"><a href="../#tour">Tour</a><a href="../#inside">What is inside</a><a class="keep" href="index.html" aria-current="page">Docs</a><a class="gh keep" href="https://github.com/andreapollastri/newsletter">GitHub</a></nav>
</div></header>
<div class="wrap docs">
<aside class="side">
<button class="search" type="button"><span>Search the docs</span><kbd>Ctrl K</kbd></button>
<button class="side-toggle" type="button" aria-expanded="false">Menu: ${escape(page.title)}</button>
<nav aria-label="Documentation">${side}</nav>
</aside>
<main class="prose">
<h1>${escape(page.title)}</h1>
${html}
<nav class="pager" aria-label="Pages">${previous ? `<a href="${previous.slug}.html">Before: ${escape(previous.title)}</a>` : '<span></span>'}${next ? `<a href="${next.slug}.html">Next: ${escape(next.title)}</a>` : ''}</nav>
</main>
</div>
<footer class="foot"><div class="wrap foot-in"><span>Newsletter is open source, MIT licence. This page is written from <a href="https://github.com/andreapollastri/newsletter/blob/main/${page.file ?? 'README.md'}">${page.file ?? 'README.md'}</a>.</span><nav aria-label="Elsewhere"><a href="https://github.com/andreapollastri/newsletter">GitHub</a><a href="changelog.html">Changelog</a><a href="../llms.txt">llms.txt</a></nav></div></footer>
<dialog class="finder" data-index="search.json" aria-label="Search the documentation"><input type="search" placeholder="Search the documentation" aria-label="Search"><ol></ol><p></p></dialog>
<script src="../assets/site.js" defer></script>
</body>
</html>
`);

    // One search entry for the page and one for each of its parts.
    const parts = html.split(/(?=<h[23] id=")/);
    search.push({ t: page.title, p: page.group, u: `${page.slug}.html`, x: text(parts[0]).slice(0, 600) });
    parts.slice(1).forEach((part) => {
        const id = part.match(/^<h[23] id="([^"]+)"/)[1];
        const heading = headings.find((candidate) => candidate.id === id);
        search.push({ t: heading.title, p: page.title, u: `${page.slug}.html#${id}`, x: text(part).slice(0, 600) });
    });
});

writeFileSync(`${out}/search.json`, JSON.stringify(search));
writeFileSync('docs/sitemap.xml', `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${[`${site}/`, ...pages.map((page) => `${site}/docs/${page.slug === 'index' ? '' : `${page.slug}.html`}`)].map((address) => `  <url><loc>${address}</loc></url>`).join('\n')}\n</urlset>\n`);
writeFileSync('docs/llms.txt', `# Newsletter\n\n> A self-hosted newsletter system for Laravel: segments and custom fields, a block editor, automations, A/B tests, reports, a privacy toolkit for the GDPR, a REST API and an MCP server. Open source (MIT).\n\n${menu.map(([group]) => `## ${group}\n\n${pages.filter((page) => page.group === group).map((page) => `- [${page.title}](${site}/docs/${page.slug === 'index' ? '' : `${page.slug}.html`}): ${text(render(page.markdown).html).slice(0, 140).trim()}…`).join('\n')}`).join('\n\n')}\n\n## Source\n\n- [README](https://github.com/andreapollastri/newsletter/blob/main/README.md): the same documentation in one file\n- [Repository](https://github.com/andreapollastri/newsletter)\n`);

console.log(`${pages.length} pages, ${search.length} search entries, ${readdirSync(out).length} files in ${out}`);
