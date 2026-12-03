import { describe, expect, it } from 'vitest';
import { diffLines, splitMarkup, withContext } from '@/lib/diff';

const compact = (before: string, after: string) => diffLines(before, after).map((line) => `${{ same: ' ', added: '+', removed: '-' }[line.kind]}${line.text}`);

describe('diffLines', () => {
    it('finds nothing in equal texts', () => {
        expect(compact('a\nb', 'a\nb')).toEqual([' a', ' b']);
    });

    it('marks added, removed and changed lines', () => {
        expect(compact('a\nb\nc', 'a\nc\nd')).toEqual([' a', '-b', ' c', '+d']);
        expect(compact('one\ntwo', 'one\n2')).toEqual([' one', '-two', '+2']);
    });

    it('handles an empty side', () => {
        expect(compact('', 'a')).toEqual(['-', '+a']);
        expect(compact('a\nb', 'a')).toEqual([' a', '-b']);
    });

    it('keeps the lines of both texts, in order', () => {
        const before = 'h\na\nb\nc\nd\nt';
        const after = 'h\nb\nx\nd\ny\nt';
        const lines = diffLines(before, after);

        expect(lines.filter((line) => line.kind !== 'added').map((line) => line.text).join('\n')).toBe(before);
        expect(lines.filter((line) => line.kind !== 'removed').map((line) => line.text).join('\n')).toBe(after);
    });

    it('falls back to showing both texts when they are too large to compare', () => {
        const before = Array.from({ length: 2100 }, (_, index) => `left ${index}`).join('\n');
        const after = Array.from({ length: 2100 }, (_, index) => `right ${index}`).join('\n');
        const lines = diffLines(before, after);

        expect(lines).toHaveLength(4200);
        expect(lines[0]).toEqual({ kind: 'removed', text: 'left 0' });
        expect(lines[4199]).toEqual({ kind: 'added', text: 'right 2099' });
    });
});

describe('withContext', () => {
    it('folds long unchanged stretches', () => {
        const before = Array.from({ length: 20 }, (_, index) => `line ${index}`);
        const after = [...before];
        after[10] = 'changed';

        const shown = withContext(diffLines(before.join('\n'), after.join('\n')), 1);

        expect(shown.map((line) => (line === null ? '…' : line.text))).toEqual(['line 9', 'line 10', 'changed', 'line 11']);
    });

    it('shows nothing when nothing changed', () => {
        expect(withContext(diffLines('a\nb', 'a\nb'))).toEqual([]);
    });

    it('separates distant changes', () => {
        const before = Array.from({ length: 30 }, (_, index) => `${index}`);
        const after = [...before];
        after[2] = 'x';
        after[25] = 'y';

        const shown = withContext(diffLines(before.join('\n'), after.join('\n')), 0);

        expect(shown.map((line) => (line === null ? '…' : line.text))).toEqual(['2', 'x', '…', '25', 'y']);
    });
});

describe('splitMarkup', () => {
    it('breaks one-line markup at tags and leaves multi-line markup alone', () => {
        expect(splitMarkup('<p>Hello</p><p>World</p>')).toBe('<p>Hello</p>\n<p>World</p>');
        expect(splitMarkup('<p>Hello</p>\n<p>World</p>')).toBe('<p>Hello</p>\n<p>World</p>');
    });
});
