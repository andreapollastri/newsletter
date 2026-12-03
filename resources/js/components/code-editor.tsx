import { html } from '@codemirror/lang-html';
import CodeMirror from '@uiw/react-codemirror';
import { useEffect, useState } from 'react';

/**
 * HTML source editor (CodeMirror 6). Loaded only by the pages that edit templates.
 */
export default function CodeEditor({ value, onChange, height = '100%' }: { value: string; onChange: (value: string) => void; height?: string }) {
    const [dark, setDark] = useState(() => document.documentElement.classList.contains('dark'));

    useEffect(() => {
        const observer = new MutationObserver(() => setDark(document.documentElement.classList.contains('dark')));
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });

        return () => observer.disconnect();
    }, []);

    return (
        <CodeMirror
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
