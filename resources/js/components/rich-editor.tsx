import Image from '@tiptap/extension-image';
import TextAlign from '@tiptap/extension-text-align';
import { EditorContent, useEditor, type Editor } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import {
    AlignCenter, AlignLeft, AlignRight, Bold, Code2, Heading2, Heading3, ImagePlus, Italic, Link2, List, ListOrdered, Quote, Redo2, Strikethrough, Underline, Undo2,
} from 'lucide-react';
import { useRef, useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { Textarea } from '@/components/ui/textarea';
import { Toggle } from '@/components/ui/toggle';
import { request } from '@/lib/http';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

function Tool({ label, active, disabled, onClick, children }: { label: string; active?: boolean; disabled?: boolean; onClick: () => void; children: ReactNode }) {
    return (
        <Toggle size="sm" pressed={active ?? false} disabled={disabled} onPressedChange={onClick} aria-label={label} title={label} className="size-8 p-0">
            {children}
        </Toggle>
    );
}

function Toolbar({ editor, onImage, source, onSource }: { editor: Editor; onImage: () => void; source: boolean; onSource: () => void }) {
    const chain = () => editor.chain().focus();

    const link = () => {
        const previous = (editor.getAttributes('link').href as string | undefined) ?? '';
        const url = window.prompt(t('Link address'), previous || 'https://');
        if (url === null) {
            return;
        }
        if (url.trim() === '') {
            chain().extendMarkRange('link').unsetLink().run();
        } else {
            chain().extendMarkRange('link').setLink({ href: url.trim() }).run();
        }
    };

    return (
        <div className="flex flex-wrap items-center gap-0.5 border-b p-1.5">
            <Tool label={t('Bold')} active={editor.isActive('bold')} disabled={source} onClick={() => chain().toggleBold().run()}>
                <Bold className="size-4" />
            </Tool>
            <Tool label={t('Italic')} active={editor.isActive('italic')} disabled={source} onClick={() => chain().toggleItalic().run()}>
                <Italic className="size-4" />
            </Tool>
            <Tool label={t('Underline')} active={editor.isActive('underline')} disabled={source} onClick={() => chain().toggleUnderline().run()}>
                <Underline className="size-4" />
            </Tool>
            <Tool label={t('Strikethrough')} active={editor.isActive('strike')} disabled={source} onClick={() => chain().toggleStrike().run()}>
                <Strikethrough className="size-4" />
            </Tool>
            <Tool label={t('Link')} active={editor.isActive('link')} disabled={source} onClick={link}>
                <Link2 className="size-4" />
            </Tool>
            <span className="mx-1 h-5 w-px bg-border" />
            <Tool label={t('Heading')} active={editor.isActive('heading', { level: 2 })} disabled={source} onClick={() => chain().toggleHeading({ level: 2 }).run()}>
                <Heading2 className="size-4" />
            </Tool>
            <Tool label={t('Subheading')} active={editor.isActive('heading', { level: 3 })} disabled={source} onClick={() => chain().toggleHeading({ level: 3 }).run()}>
                <Heading3 className="size-4" />
            </Tool>
            <Tool label={t('Bulleted list')} active={editor.isActive('bulletList')} disabled={source} onClick={() => chain().toggleBulletList().run()}>
                <List className="size-4" />
            </Tool>
            <Tool label={t('Numbered list')} active={editor.isActive('orderedList')} disabled={source} onClick={() => chain().toggleOrderedList().run()}>
                <ListOrdered className="size-4" />
            </Tool>
            <Tool label={t('Quote')} active={editor.isActive('blockquote')} disabled={source} onClick={() => chain().toggleBlockquote().run()}>
                <Quote className="size-4" />
            </Tool>
            <span className="mx-1 h-5 w-px bg-border" />
            <Tool label={t('Align left')} active={editor.isActive({ textAlign: 'left' })} disabled={source} onClick={() => chain().setTextAlign('left').run()}>
                <AlignLeft className="size-4" />
            </Tool>
            <Tool label={t('Align centre')} active={editor.isActive({ textAlign: 'center' })} disabled={source} onClick={() => chain().setTextAlign('center').run()}>
                <AlignCenter className="size-4" />
            </Tool>
            <Tool label={t('Align right')} active={editor.isActive({ textAlign: 'right' })} disabled={source} onClick={() => chain().setTextAlign('right').run()}>
                <AlignRight className="size-4" />
            </Tool>
            <Tool label={t('Insert image')} disabled={source} onClick={onImage}>
                <ImagePlus className="size-4" />
            </Tool>
            <span className="mx-1 h-5 w-px bg-border" />
            <Tool label={t('Undo')} disabled={source || !editor.can().undo()} onClick={() => chain().undo().run()}>
                <Undo2 className="size-4" />
            </Tool>
            <Tool label={t('Redo')} disabled={source || !editor.can().redo()} onClick={() => chain().redo().run()}>
                <Redo2 className="size-4" />
            </Tool>
            <span className="ml-auto" />
            <Tool label={t('Edit HTML')} active={source} onClick={onSource}>
                <Code2 className="size-4" />
            </Tool>
        </div>
    );
}

/**
 * The body of a message. What was saved is kept byte for byte until the person changes it:
 * opening a message never rewrites its HTML.
 */
export function RichEditor({ value, onChange, invalid }: { value: string; onChange: (html: string) => void; invalid?: boolean }) {
    const [source, setSource] = useState(false);
    const file = useRef<HTMLInputElement>(null);

    const editor = useEditor({
        extensions: [
            StarterKit.configure({ heading: { levels: [2, 3] }, link: { openOnClick: false, autolink: true } }),
            Image,
            TextAlign.configure({ types: ['heading', 'paragraph'] }),
        ],
        content: value,
        editorProps: { attributes: { class: 'prose-email min-h-72 px-4 py-3', 'aria-label': t('Message Content') } },
        onUpdate: ({ editor: instance }) => onChange(instance.isEmpty ? '' : instance.getHTML()),
    });

    if (!editor) {
        return <div className="min-h-80 rounded-md border" />;
    }

    const upload = async (image: File) => {
        const body = new FormData();
        body.append('image', image);
        try {
            const { url } = await request<{ url: string }>('/messages/images', { method: 'POST', body });
            editor.chain().focus().setImage({ src: url, alt: '' }).run();
        } catch (error) {
            toast.error((error as Error).message || t('The image could not be uploaded.'));
        }
    };

    const toggleSource = () => {
        if (source) {
            editor.commands.setContent(value, { emitUpdate: false });
        }
        setSource(!source);
    };

    return (
        <div className={cn('overflow-hidden rounded-md border bg-background shadow-xs focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50', invalid && 'border-destructive')}>
            <Toolbar editor={editor} onImage={() => file.current?.click()} source={source} onSource={toggleSource} />
            {source ? (
                <Textarea
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                    spellCheck={false}
                    className="min-h-72 resize-y rounded-none border-0 font-mono text-xs shadow-none focus-visible:ring-0"
                    aria-label={t('Edit HTML')}
                />
            ) : (
                <EditorContent editor={editor} />
            )}
            <input
                ref={file}
                type="file"
                accept="image/png,image/jpeg,image/gif,image/webp"
                className="hidden"
                onChange={(event) => {
                    const image = event.target.files?.[0];
                    if (image) {
                        void upload(image);
                    }
                    event.target.value = '';
                }}
            />
        </div>
    );
}
