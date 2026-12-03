import { html } from '@codemirror/lang-html';
import CodeMirror, { type ReactCodeMirrorRef } from '@uiw/react-codemirror';
import { useEffect, useRef, useState, type RefObject } from 'react';

/** What a page can ask of the editor: write `text` where the cursor is, in place of what is selected. */
export type InsertIntoEditor = (text: string) => void;

/**
 * HTML source editor (CodeMirror 6). Loaded only by the pages that edit templates.
 */
export default function CodeEditor({ value, onChange, height = '100%', insertRef }: { value: string; onChange: (value: string) => void; height?: string; insertRef?: RefObject<InsertIntoEditor | null> }) {
    const [dark, setDark] = useState(() => document.documentElement.classList.contains('dark'));
    const editor = useRef<ReactCodeMirrorRef>(null);

    useEffect(() => {
        const observer = new MutationObserver(() => setDark(document.documentElement.classList.contains('dark')));
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });

        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        if (!insertRef) {
            return;
        }
        insertRef.current = (text) => {
            const view = editor.current?.view;
            if (!view) {
                return;
            }
            const { from, to } = view.state.selection.main;
            // What was written stays selected, with the cursor at its start: the view scrolls there, not to the end of a long line.
            view.dispatch({ changes: { from, to, insert: text }, selection: { anchor: from + text.length, head: from }, scrollIntoView: true });
            view.focus();
        };

        return () => {
            insertRef.current = null;
        };
    }, [insertRef]);

    return (
        <CodeMirror
            ref={editor}
            value={value}
            onChange={onChange}
            height={height}
            theme={dark ? 'dark' : 'light'}
            extensions={[html()]}
            basicSetup={{ foldGutter: true, highlightActiveLine: true, tabSize: 2 }}
            className="h-full text-[13px]"
        />
    );
}
