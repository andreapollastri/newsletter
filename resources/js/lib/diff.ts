export interface DiffLine {
    kind: 'same' | 'added' | 'removed';
    text: string;
}

/** Beyond this many line pairs the comparison would freeze the page: both texts are shown whole. */
const MAX_CELLS = 4_000_000;

/**
 * Line-by-line difference between two texts (longest common subsequence).
 */
export function diffLines(before: string, after: string): DiffLine[] {
    const left = before.split('\n');
    const right = after.split('\n');

    // Lines that are equal at both ends are never part of the difference: skipping them keeps the
    // table small for the usual case of one edit in a long document.
    let start = 0;
    while (start < left.length && start < right.length && left[start] === right[start]) {
        start++;
    }
    let endLeft = left.length;
    let endRight = right.length;
    while (endLeft > start && endRight > start && left[endLeft - 1] === right[endRight - 1]) {
        endLeft--;
        endRight--;
    }

    const head: DiffLine[] = left.slice(0, start).map((text) => ({ kind: 'same', text }));
    const tail: DiffLine[] = left.slice(endLeft).map((text) => ({ kind: 'same', text }));
    const a = left.slice(start, endLeft);
    const b = right.slice(start, endRight);

    if (a.length * b.length > MAX_CELLS) {
        return [...head, ...a.map((text): DiffLine => ({ kind: 'removed', text })), ...b.map((text): DiffLine => ({ kind: 'added', text })), ...tail];
    }

    const width = b.length + 1;
    const table = new Uint32Array((a.length + 1) * width);
    for (let i = a.length - 1; i >= 0; i--) {
        for (let j = b.length - 1; j >= 0; j--) {
            table[i * width + j] = a[i] === b[j] ? table[(i + 1) * width + j + 1] + 1 : Math.max(table[(i + 1) * width + j], table[i * width + j + 1]);
        }
    }

    const middle: DiffLine[] = [];
    let i = 0;
    let j = 0;
    while (i < a.length && j < b.length) {
        if (a[i] === b[j]) {
            middle.push({ kind: 'same', text: a[i] });
            i++;
            j++;
        } else if (table[(i + 1) * width + j] >= table[i * width + j + 1]) {
            middle.push({ kind: 'removed', text: a[i++] });
        } else {
            middle.push({ kind: 'added', text: b[j++] });
        }
    }
    while (i < a.length) {
        middle.push({ kind: 'removed', text: a[i++] });
    }
    while (j < b.length) {
        middle.push({ kind: 'added', text: b[j++] });
    }

    return [...head, ...middle, ...tail];
}

/**
 * The changed lines with a few unchanged ones around them; long unchanged stretches become `null`.
 */
export function withContext(lines: DiffLine[], context = 3): Array<DiffLine | null> {
    const keep = new Array<boolean>(lines.length).fill(false);
    lines.forEach((line, index) => {
        if (line.kind !== 'same') {
            for (let near = Math.max(0, index - context); near <= Math.min(lines.length - 1, index + context); near++) {
                keep[near] = true;
            }
        }
    });

    const result: Array<DiffLine | null> = [];
    lines.forEach((line, index) => {
        if (keep[index]) {
            result.push(line);
        } else if (result.length > 0 && result[result.length - 1] !== null) {
            result.push(null);
        }
    });

    return result.length > 0 && result[result.length - 1] === null ? result.slice(0, -1) : result;
}

/**
 * Markup written on one line (as rich-text editors do) is broken at tags, so a change shows as a
 * few lines instead of the whole document.
 */
export function splitMarkup(html: string): string {
    return html.includes('\n') ? html : html.replace(/>\s*</g, '>\n<');
}
