// Newsletter — website. Everything here answers something a visitor does; nothing moves on its own.
const all = (selector, root = document) => [...root.querySelectorAll(selector)];

// Copy buttons: next to a command, and on every code block of the documentation.
all('.prose pre').forEach((block) => {
    const button = Object.assign(document.createElement('button'), { className: 'copy', type: 'button', textContent: 'Copy' });
    block.append(button);
});
document.addEventListener('click', (event) => {
    const button = event.target.closest('.copy');
    if (!button) {
        return;
    }
    const source = button.dataset.copy ?? button.parentElement.querySelector('code')?.textContent ?? '';
    navigator.clipboard?.writeText(source.trim()).then(() => {
        button.textContent = 'Copied';
        setTimeout(() => (button.textContent = 'Copy'), 1600);
    });
});

// Tabs: the product window and the tour. Arrow keys move between them.
all('[role="tablist"]').forEach((list) => {
    const tabs = all('[role="tab"]', list);
    const select = (tab) => {
        tabs.forEach((other) => {
            other.setAttribute('aria-selected', String(other === tab));
            other.tabIndex = other === tab ? 0 : -1;
            const panel = document.getElementById(other.getAttribute('aria-controls'));
            if (panel && panel !== document.getElementById(tab.getAttribute('aria-controls'))) {
                panel.hidden = true;
                all('video', panel).forEach((video) => video.pause());
            }
        });
        const panel = document.getElementById(tab.getAttribute('aria-controls'));
        if (panel) {
            panel.hidden = false;
        }
        list.dispatchEvent(new CustomEvent('tab', { detail: tab }));
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => select(tab));
        tab.addEventListener('keydown', (event) => {
            const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
            if (step) {
                const next = tabs[(index + step + tabs.length) % tabs.length];
                next.focus();
                select(next);
            }
        });
    });
});

// The product window shows one picture: the tab chooses the screen, the switch chooses light or dark.
const frame = document.querySelector('[data-window]');
if (frame) {
    const picture = frame.querySelector('img');
    const theme = document.querySelector('[data-theme]');
    let screen = picture.dataset.screen;
    let dark = false;
    const show = (alt) => {
        picture.src = `images/${screen}${dark ? '-dark' : ''}.webp`;
        if (alt) {
            picture.alt = alt;
        }
    };
    document.querySelector('.window-tabs').addEventListener('tab', (event) => {
        screen = event.detail.dataset.screen;
        show(event.detail.dataset.alt);
    });
    theme.addEventListener('click', () => {
        dark = !dark;
        theme.setAttribute('aria-pressed', String(dark));
        theme.textContent = dark ? 'Show light' : 'Show dark';
        show();
    });
}

// The terminal session is written out in full; "Replay" types it again.
all('[data-replay]').forEach((button) => {
    const output = document.getElementById(button.dataset.replay);
    const html = output.innerHTML;
    let timer;
    button.addEventListener('click', () => {
        clearInterval(timer);
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        const pieces = html.split(/(<[^>]+>)/);
        let piece = 0;
        let character = 0;
        let shown = '';
        output.innerHTML = '';
        timer = setInterval(() => {
            for (let burst = 0; burst < 3 && piece < pieces.length; burst++) {
                if (pieces[piece].startsWith('<')) {
                    shown += pieces[piece++];
                } else if (character < pieces[piece].length) {
                    shown += pieces[piece][character++];
                } else {
                    piece++;
                    character = 0;
                }
            }
            output.innerHTML = shown;
            if (piece >= pieces.length) {
                clearInterval(timer);
                output.innerHTML = html;
            }
        }, 16);
    });
});

// Documentation: the menu on a phone, and search over an index written when the pages are built.
document.querySelector('.side-toggle')?.addEventListener('click', (event) => {
    const open = event.currentTarget.parentElement.classList.toggle('open');
    event.currentTarget.setAttribute('aria-expanded', String(open));
});

const finder = document.querySelector('dialog.finder');
if (finder) {
    const input = finder.querySelector('input');
    const results = finder.querySelector('ol');
    const empty = finder.querySelector('p');
    let index = null;
    let selected = 0;

    const open = async () => {
        index ??= await fetch(finder.dataset.index).then((response) => response.json()).catch(() => []);
        finder.showModal();
        input.select();
        search();
    };
    const search = () => {
        const words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
        const found = words.length === 0 ? [] : index
            .map((entry) => {
                const title = entry.t.toLowerCase();
                const text = entry.x.toLowerCase();
                const score = words.reduce((total, word) => (total < 0 ? total : title.includes(word) ? total + 5 : text.includes(word) ? total + 1 : -1), 0);

                return { entry, score };
            })
            .filter((match) => match.score > 0)
            .sort((left, right) => right.score - left.score)
            .slice(0, 12);
        selected = 0;
        results.replaceChildren(...found.map(({ entry }, position) => {
            const item = document.createElement('li');
            item.setAttribute('aria-selected', String(position === 0));
            const link = Object.assign(document.createElement('a'), { href: entry.u, textContent: entry.t });
            link.append(Object.assign(document.createElement('small'), { textContent: entry.p }));
            item.append(link);

            return item;
        }));
        empty.hidden = found.length > 0;
        empty.textContent = words.length === 0 ? 'Type what you are looking for: a setting, a command, a page.' : 'Nothing found. Try another word.';
    };
    input.addEventListener('input', search);
    input.addEventListener('keydown', (event) => {
        const items = all('li', results);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            selected = (selected + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % Math.max(1, items.length);
            items.forEach((item, position) => item.setAttribute('aria-selected', String(position === selected)));
            items[selected]?.scrollIntoView({ block: 'nearest' });
        }
        if (event.key === 'Enter') {
            items[selected]?.querySelector('a').click();
        }
    });
    finder.addEventListener('click', (event) => event.target === finder && finder.close());
    all('.search').forEach((button) => button.addEventListener('click', open));
    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            open();
        }
    });
}
