# newsletter.web.ap.it — the docs site

The site Netlify publishes from `docs/` is **built**, not written by hand: change the sources here, run the build,
and commit both. It shares the look and the machinery of [larapilot.web.ap.it](https://larapilot.web.ap.it/),
[studio.web.ap.it](https://studio.web.ap.it/) and [boogle.web.ap.it](https://boogle.web.ap.it/), in Newsletter's blue.

| Source | What it is |
| --- | --- |
| `pages/home.php`, `pages/404.php` | The home page and the page for an address that is not there |
| `readme-pages.php` | **The docs.** Every `## ` section of `README.md` is a page, and so are `UPGRADING.md` and `CHANGELOG.md`: one text to keep right. The map at the top says which section goes to which address |
| `partials/layout.php` | The shell of every page: head and SEO, header, docs sidebar and table of contents, footer, search |
| `helpers.php` | `shot()`, `clips()`, `term()`, `install_player()`, `code()`, `callout()`, `table()`, `cards()`, `icon()`, `logo()`, the addresses of the screenshots (`shot_url()`) and the order of the docs (`nav_sections()`) |
| `clips.php` | The clips: short scenes over the real screenshots — a camera that pans and zooms, a cursor that clicks, a caption |
| `install-steps.php` | The installation step by step, for the terminal of the home page |
| `legacy.json` | The anchors of the old one-page site (`/#install`, `/#docs`…) and the page each one lives on now |
| `assets/` | `site.css`, `site.js` (search, theme, clips, terminal), and the fonts — Geist, Geist Mono, Caveat (OFL) |
| `shots.mjs` | The screenshots: Newsletter's real screens as PNGs in `.shots/`, where the clips point (`boxes.json`), and with `--video` the recording of the block editor (`docs/media/`, needs ffmpeg) |
| `media.mjs` | The PNGs of `.shots/` as WebP in `docs/img/shots/` (full size and 1080 wide), and the icons from `docs/favicon.svg` |
| `og.mjs` | One 1200×630 social card per page in `docs/og/` |

## Build

```bash
php tools/docs-site/build.php      # always: pages, search.json, sitemap.xml, robots.txt, llms.txt, llms-full.txt, manifest
cd tools/docs-site && npm install  # sharp, playwright-core — only for the Node steps
node og.mjs --chrome=/path/to/chrome   # when a title changed
```

`build.php` needs only PHP 8.1. It writes every page to `docs/<path>/index.html` and the search index the ⌘K dialog
reads, checks every link between the pages and every old anchor, and reports each one that leads nowhere. Preview
with `php -S 127.0.0.1:8090 -t docs`, then open what you changed in light and dark, on a laptop and on a phone.

**Changing the docs means changing `README.md`** (or `UPGRADING.md`, `CHANGELOG.md`) and building again. A picture is
written `![what it shows](docs/img/shots/<name>-1080.webp)`: GitHub shows it, and the site frames it.

## Screenshots

```bash
php artisan newsletter:seed-data
APP_URL=http://newsletter.example.com php artisan serve      # in the repository root
cd tools/docs-site
node shots.mjs --chrome=/path/to/chrome [--video] [name …]   # all of them, or only the ones named
node media.mjs
php build.php
```

`shots.mjs` opens `http://newsletter.example.com` and has Chrome resolve it to `--server` (`127.0.0.1:8000`), so the
addresses on the screens read like a real installation's. Sign in (`--email`, `--password`) as somebody whose
language is English. The pictures in the repository come from a seeded installation plus a few records made by hand:
a message written in blocks, a brand kit, pictures in the media library, an import, a segment and custom fields.
Where an installation has none of these, the script skips the shot and says so.

A clip is a list of shots in `clips.php`. `cam` is `[scale, focus x, focus y]` and `cur` is `[x, y]`, fractions of the
screenshot: when a picture is taken again and its layout moved, check the clips that use it against `boxes.json`.

## Videos

The explainers and demos of the site (`docs/video/`) are rendered from `videos/`: see [videos/README.md](videos/README.md). The product sections of the home page (videos, security & GDPR, who it is for, works with) are the `mk_*()` helpers of `helpers.php`.
