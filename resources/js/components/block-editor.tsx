import {
    AlignCenter, AlignLeft, AlignRight, ArrowDown, ArrowUp, Bookmark, Columns2, Copy, GripVertical, Heading, Image as ImageIcon, Minus, Monitor, MousePointerClick, MoveVertical, Plus,
    Smartphone, Trash2, Type, X,
} from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { EmailFrame } from '@/components/email-preview';
import { Field } from '@/components/field';
import { MediaPicker } from '@/components/media-picker';
import { RichEditor } from '@/components/rich-editor';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Toggle } from '@/components/ui/toggle';
import { request, requestText } from '@/lib/http';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type Align = 'left' | 'center' | 'right';

export type Block = { id: string } & (
    | { type: 'heading'; text: string; level: 1 | 2 | 3; align: Align }
    | { type: 'text'; html: string }
    | { type: 'image'; src: string; alt: string; href: string; width: number; align: Align }
    | { type: 'button'; label: string; href: string; align: Align; style: 'filled' | 'outline' }
    | { type: 'divider' }
    | { type: 'spacer'; height: number }
    | { type: 'columns'; left: string; right: string }
);

export interface SavedBlock {
    id: number;
    name: string;
    block: Omit<Block, 'id'>;
}

const newId = () => Math.random().toString(36).slice(2, 10);

/** Blocks as they are stored carry no id: the editor gives them one to tell them apart while they move. */
export function withIds(blocks: unknown[] | null): Block[] {
    return (blocks ?? []).map((block) => ({ ...(block as Block), id: newId() }));
}

export function withoutIds(blocks: Block[]): Array<Omit<Block, 'id'>> {
    return blocks.map(({ id: _id, ...block }) => block);
}

const kinds: Array<{ type: Block['type']; label: string; icon: ReactNode; make: () => Omit<Block, 'id'> }> = [
    { type: 'heading', label: msg('Heading'), icon: <Heading className="size-4" />, make: () => ({ type: 'heading', text: '', level: 2, align: 'left' }) },
    { type: 'text', label: msg('Text'), icon: <Type className="size-4" />, make: () => ({ type: 'text', html: '' }) },
    { type: 'image', label: msg('Picture'), icon: <ImageIcon className="size-4" />, make: () => ({ type: 'image', src: '', alt: '', href: '', width: 100, align: 'center' }) },
    { type: 'button', label: msg('Button'), icon: <MousePointerClick className="size-4" />, make: () => ({ type: 'button', label: '', href: '', align: 'center', style: 'filled' }) },
    { type: 'columns', label: msg('Two columns'), icon: <Columns2 className="size-4" />, make: () => ({ type: 'columns', left: '', right: '' }) },
    { type: 'divider', label: msg('Line'), icon: <Minus className="size-4" />, make: () => ({ type: 'divider' }) },
    { type: 'spacer', label: msg('Space'), icon: <MoveVertical className="size-4" />, make: () => ({ type: 'spacer', height: 24 }) },
];

const plain = (html: string) => html.replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();

function summary(block: Block): string {
    switch (block.type) {
        case 'heading':
            return block.text;
        case 'text':
            return plain(block.html);
        case 'image':
            return block.alt || block.src.split('/').pop() || '';
        case 'button':
            return [block.label, block.href].filter(Boolean).join(' → ');
        case 'columns':
            return [plain(block.left), plain(block.right)].filter(Boolean).join(' | ');
        case 'spacer':
            return `${block.height} px`;
        default:
            return '';
    }
}

function AlignPicker({ value, onChange }: { value: Align; onChange: (align: Align) => void }) {
    const options: Array<[Align, string, ReactNode]> = [
        ['left', msg('Left'), <AlignLeft key="l" className="size-4" />],
        ['center', msg('Centre'), <AlignCenter key="c" className="size-4" />],
        ['right', msg('Right'), <AlignRight key="r" className="size-4" />],
    ];

    return (
        <div className="flex gap-1" role="group" aria-label={t('Alignment')}>
            {options.map(([align, label, icon]) => (
                <Toggle key={align} size="sm" variant="outline" pressed={value === align} onPressedChange={() => onChange(align)} aria-label={t(label)} title={t(label)} className="size-9 p-0">
                    {icon}
                </Toggle>
            ))}
        </div>
    );
}

function BlockFields({ block, change }: { block: Block; change: (patch: Record<string, unknown>) => void }) {
    const [picking, setPicking] = useState(false);

    switch (block.type) {
        case 'heading':
            return (
                <div className="grid gap-3">
                    <Input autoFocus value={block.text} maxLength={300} placeholder={t('Write the heading')} aria-label={t('Heading')} onChange={(event) => change({ text: event.target.value })} />
                    <div className="flex flex-wrap items-center gap-3">
                        <Select value={String(block.level)} onValueChange={(value) => change({ level: Number(value) })}>
                            <SelectTrigger className="w-36" aria-label={t('Size')}>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="1">{t('Large')}</SelectItem>
                                <SelectItem value="2">{t('Medium')}</SelectItem>
                                <SelectItem value="3">{t('Small')}</SelectItem>
                            </SelectContent>
                        </Select>
                        <AlignPicker value={block.align} onChange={(align) => change({ align })} />
                    </div>
                </div>
            );
        case 'text':
            return <RichEditor value={block.html} onChange={(html) => change({ html })} />;
        case 'image':
            return (
                <div className="grid gap-3">
                    <Field label={t('Picture address')} htmlFor={`src-${block.id}`}>
                        <div className="flex gap-2">
                            <Input id={`src-${block.id}`} type="url" value={block.src} placeholder="https://" onChange={(event) => change({ src: event.target.value })} />
                            <Button type="button" variant="outline" onClick={() => setPicking(true)}>
                                {t('Library')}
                            </Button>
                        </div>
                    </Field>
                    <div className="grid items-start gap-3 sm:grid-cols-2">
                        <Field label={t('Description (alt text)')} htmlFor={`alt-${block.id}`} hint={t('Read aloud by screen readers and shown when pictures are blocked.')}>
                            <Input id={`alt-${block.id}`} value={block.alt} maxLength={300} onChange={(event) => change({ alt: event.target.value })} />
                        </Field>
                        <Field label={t('Link (optional)')} htmlFor={`href-${block.id}`}>
                            <Input id={`href-${block.id}`} type="url" value={block.href} placeholder="https://" onChange={(event) => change({ href: event.target.value })} />
                        </Field>
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <label className="flex items-center gap-2 text-sm">
                            {t('Width')}
                            <input type="range" min={10} max={100} step={5} value={block.width} onChange={(event) => change({ width: Number(event.target.value) })} className="w-36 accent-foreground" />
                            <span className="w-10 text-muted-foreground tabular-nums">{block.width}%</span>
                        </label>
                        <AlignPicker value={block.align} onChange={(align) => change({ align })} />
                    </div>
                    <MediaPicker open={picking} onOpenChange={setPicking} onSelect={(src) => change({ src })} />
                </div>
            );
        case 'button':
            return (
                <div className="grid gap-3">
                    <div className="grid items-start gap-3 sm:grid-cols-2">
                        <Field label={t('Text on the button')} htmlFor={`label-${block.id}`}>
                            <Input id={`label-${block.id}`} autoFocus value={block.label} maxLength={120} onChange={(event) => change({ label: event.target.value })} />
                        </Field>
                        <Field label={t('Where it leads')} htmlFor={`href-${block.id}`}>
                            <Input id={`href-${block.id}`} type="text" value={block.href} placeholder="https://" onChange={(event) => change({ href: event.target.value })} />
                        </Field>
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <Select value={block.style} onValueChange={(value) => change({ style: value })}>
                            <SelectTrigger className="w-36" aria-label={t('Style')}>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="filled">{t('Filled')}</SelectItem>
                                <SelectItem value="outline">{t('Outline')}</SelectItem>
                            </SelectContent>
                        </Select>
                        <AlignPicker value={block.align} onChange={(align) => change({ align })} />
                    </div>
                </div>
            );
        case 'columns':
            return (
                <div className="grid gap-3 xl:grid-cols-2">
                    <RichEditor value={block.left} onChange={(left) => change({ left })} />
                    <RichEditor value={block.right} onChange={(right) => change({ right })} />
                </div>
            );
        case 'spacer':
            return (
                <label className="flex items-center gap-2 text-sm">
                    {t('Height')}
                    <input type="range" min={8} max={96} step={4} value={block.height} onChange={(event) => change({ height: Number(event.target.value) })} className="w-44 accent-foreground" />
                    <span className="w-12 text-muted-foreground tabular-nums">{block.height} px</span>
                </label>
            );
        default:
            return <p className="text-sm text-muted-foreground">{t('A thin line across the message. Nothing to set.')}</p>;
    }
}

/**
 * The message as the server draws it, a moment behind the editor. Shown at 640 pixels and scaled to
 * the space there is, so the desktop layout can be judged in a narrow column.
 */
function LivePreview({ blocks, templateId }: { blocks: Block[]; templateId: string | null }) {
    const [html, setHtml] = useState('');
    const [problem, setProblem] = useState<string | null>(null);
    const [device, setDevice] = useState('desktop');
    const [width, setWidth] = useState(640);
    const box = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (blocks.length === 0) {
            setHtml('');
            setProblem(null);

            return;
        }
        let cancelled = false;
        const timer = setTimeout(() => {
            requestText('/messages/blocks/preview', { blocks: withoutIds(blocks), template_id: templateId || null })
                .then((document) => {
                    if (!cancelled) {
                        setHtml(document);
                        setProblem(null);
                    }
                })
                .catch((error: Error) => !cancelled && setProblem(error.message));
        }, 500);

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [blocks, templateId]);

    useEffect(() => {
        if (!box.current) {
            return;
        }
        const observer = new ResizeObserver(([entry]) => setWidth(entry.contentRect.width));
        observer.observe(box.current);

        return () => observer.disconnect();
    }, []);

    const frame = device === 'mobile' ? 390 : 640;
    const scale = Math.min(1, width / frame);

    return (
        <div className="grid min-w-0 grid-cols-1 gap-2 xl:sticky xl:top-[4.5rem]">
            <div className="flex h-9 items-center justify-between">
                <span className="text-sm font-medium">{t('Preview')}</span>
                <Tabs value={device} onValueChange={setDevice}>
                    <TabsList>
                        <TabsTrigger value="desktop" aria-label={t('Desktop')}>
                            <Monitor className="size-4" />
                        </TabsTrigger>
                        <TabsTrigger value="mobile" aria-label={t('Phone')}>
                            <Smartphone className="size-4" />
                        </TabsTrigger>
                    </TabsList>
                </Tabs>
            </div>
            <div ref={box} className="h-[70vh] overflow-hidden rounded-md border bg-muted/40">
                {html === '' ? (
                    <p className="p-6 text-center text-sm text-muted-foreground">{t('The message appears here as you add blocks.')}</p>
                ) : (
                    <div style={{ width: frame, height: `${100 / scale}%`, transform: `scale(${scale})`, transformOrigin: 'top left', marginLeft: Math.max(0, (width - frame * scale) / 2) }}>
                        <EmailFrame srcDoc={html} />
                    </div>
                )}
            </div>
            {problem && (
                <p className="text-xs text-muted-foreground" role="status">
                    {t('Not shown yet: :problem', { problem })}
                </p>
            )}
        </div>
    );
}

export function BlockEditor({
    blocks,
    onChange,
    templateId,
    saved,
    error,
}: {
    blocks: Block[];
    onChange: (blocks: Block[]) => void;
    templateId: string | null;
    saved: SavedBlock[];
    error?: string;
}) {
    const [selected, setSelected] = useState<string | null>(blocks[0]?.id ?? null);
    const [library, setLibrary] = useState(saved);
    const [saving, setSaving] = useState<Block | null>(null);
    const [name, setName] = useState('');
    const [dragging, setDragging] = useState<number | null>(null);
    const [over, setOver] = useState<number | null>(null);

    const add = (block: Omit<Block, 'id'>) => {
        const created = { ...block, id: newId() } as Block;
        const position = selected === null ? blocks.length : blocks.findIndex((existing) => existing.id === selected) + 1;
        onChange([...blocks.slice(0, position), created, ...blocks.slice(position)]);
        setSelected(created.id);
    };
    const change = (id: string, patch: Record<string, unknown>) => onChange(blocks.map((block) => (block.id === id ? ({ ...block, ...patch } as Block) : block)));
    const move = (from: number, to: number) => {
        if (to < 0 || to >= blocks.length || from === to) {
            return;
        }
        const next = [...blocks];
        next.splice(to, 0, ...next.splice(from, 1));
        onChange(next);
    };
    const remove = (id: string) => {
        onChange(blocks.filter((block) => block.id !== id));
        setSelected(null);
    };

    const save = () => {
        if (!saving) {
            return;
        }
        const { id: _id, ...block } = saving;
        request<SavedBlock>('/saved-blocks', { method: 'POST', body: { name, block } })
            .then((created) => {
                setLibrary([...library, created].sort((left, right) => left.name.localeCompare(right.name)));
                setSaving(null);
                setName('');
                toast.success(t('Block saved: you find it under "Add block".'));
            })
            .catch((failure: Error) => toast.error(failure.message));
    };
    const forget = (savedBlock: SavedBlock) => {
        request(`/saved-blocks/${savedBlock.id}`, { method: 'DELETE' })
            .then(() => setLibrary(library.filter((existing) => existing.id !== savedBlock.id)))
            .catch((failure: Error) => toast.error(failure.message));
    };

    return (
        <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-2">
            <div className="grid min-w-0 grid-cols-1 gap-2">
                <div className="flex h-9 items-center justify-between">
                    <span className="text-sm font-medium">{t('Blocks')}</span>
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button type="button" variant="outline" size="sm">
                                <Plus className="size-4" />
                                {t('Add block')}
                            </Button>
                        </DropdownMenuTrigger>
                        {/* Focus goes to the first field of the new block, not back to this button. */}
                        <DropdownMenuContent align="end" className="w-60" onCloseAutoFocus={(event) => event.preventDefault()}>
                            {kinds.map((kind) => (
                                <DropdownMenuItem key={kind.type} onClick={() => add(kind.make())}>
                                    {kind.icon}
                                    {t(kind.label)}
                                </DropdownMenuItem>
                            ))}
                            {library.length > 0 && (
                                <>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuLabel>{t('Saved blocks')}</DropdownMenuLabel>
                                    {library.map((savedBlock) => (
                                        <DropdownMenuItem key={savedBlock.id} onClick={() => add(savedBlock.block)} className="justify-between">
                                            <span className="flex min-w-0 items-center gap-2">
                                                <Bookmark className="size-4 shrink-0" />
                                                <span className="truncate">{savedBlock.name}</span>
                                            </span>
                                            <button
                                                type="button"
                                                aria-label={t('Delete the saved block :name', { name: savedBlock.name })}
                                                className="rounded p-0.5 text-muted-foreground hover:text-destructive"
                                                onClick={(event) => {
                                                    event.stopPropagation();
                                                    forget(savedBlock);
                                                }}
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </DropdownMenuItem>
                                    ))}
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>

                <ol className={cn('grid grid-cols-1 gap-2', error && 'rounded-md ring-1 ring-destructive')}>
                    {blocks.length === 0 && (
                        <li className="rounded-md border border-dashed px-4 py-10 text-center text-sm text-muted-foreground">{t('Start with a heading or a text: "Add block" is up here on the right.')}</li>
                    )}
                    {blocks.map((block, index) => {
                        const kind = kinds.find((candidate) => candidate.type === block.type)!;
                        const open = selected === block.id;

                        return (
                            <li
                                key={block.id}
                                onDragOver={(event) => {
                                    if (dragging !== null) {
                                        event.preventDefault();
                                        setOver(index);
                                    }
                                }}
                                onDrop={() => {
                                    if (dragging !== null) {
                                        move(dragging, index);
                                    }
                                    setDragging(null);
                                    setOver(null);
                                }}
                                className={cn('min-w-0 rounded-md border bg-card shadow-xs', open && 'border-ring', over === index && dragging !== index && 'ring-2 ring-ring/40', dragging === index && 'opacity-50')}
                            >
                                <div className="flex items-center gap-1 px-2 py-1.5">
                                    <span
                                        draggable
                                        onDragStart={(event) => {
                                            event.dataTransfer.effectAllowed = 'move';
                                            setDragging(index);
                                        }}
                                        onDragEnd={() => {
                                            setDragging(null);
                                            setOver(null);
                                        }}
                                        className="cursor-grab p-1 text-muted-foreground active:cursor-grabbing"
                                        title={t('Drag to move')}
                                    >
                                        <GripVertical className="size-4" />
                                    </span>
                                    <button type="button" onClick={() => setSelected(open ? null : block.id)} aria-expanded={open} className="flex min-w-0 flex-1 items-center gap-2 rounded px-1 py-1 text-left text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring/50">
                                        <span className="text-muted-foreground">{kind.icon}</span>
                                        <span className="shrink-0 font-medium">{t(kind.label)}</span>
                                        <span className="truncate text-muted-foreground">{summary(block)}</span>
                                    </button>
                                    <Button type="button" variant="ghost" size="icon" className="size-7" disabled={index === 0} aria-label={t('Move up')} onClick={() => move(index, index - 1)}>
                                        <ArrowUp className="size-3.5" />
                                    </Button>
                                    <Button type="button" variant="ghost" size="icon" className="size-7" disabled={index === blocks.length - 1} aria-label={t('Move down')} onClick={() => move(index, index + 1)}>
                                        <ArrowDown className="size-3.5" />
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="size-7"
                                        aria-label={t('Duplicate')}
                                        title={t('Duplicate')}
                                        onClick={() => {
                                            const copy = { ...block, id: newId() } as Block;
                                            onChange([...blocks.slice(0, index + 1), copy, ...blocks.slice(index + 1)]);
                                            setSelected(copy.id);
                                        }}
                                    >
                                        <Copy className="size-3.5" />
                                    </Button>
                                    <Button type="button" variant="ghost" size="icon" className="size-7" aria-label={t('Save for reuse')} title={t('Save for reuse')} onClick={() => setSaving(block)}>
                                        <Bookmark className="size-3.5" />
                                    </Button>
                                    <Button type="button" variant="ghost" size="icon" className="size-7 hover:text-destructive" aria-label={t('Remove block')} title={t('Remove block')} onClick={() => remove(block.id)}>
                                        <Trash2 className="size-3.5" />
                                    </Button>
                                </div>
                                {open && (
                                    <div className="border-t p-3">
                                        <BlockFields block={block} change={(patch) => change(block.id, patch)} />
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ol>
                {error && (
                    <p className="text-xs font-medium text-destructive" role="alert">
                        {error}
                    </p>
                )}
                <p className="text-xs text-muted-foreground">{t('Colours, font and corners come from the brand kit. Merge tags such as {{name}} work in headings, texts and buttons.')}</p>
            </div>

            <LivePreview blocks={blocks} templateId={templateId} />

            <Dialog open={saving !== null} onOpenChange={(next) => !next && setSaving(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('Save this block for reuse')}</DialogTitle>
                        <DialogDescription>{t('It appears under "Add block" in every message, for everybody who writes messages.')}</DialogDescription>
                    </DialogHeader>
                    <Input
                        autoFocus
                        value={name}
                        maxLength={80}
                        placeholder={t('For example: Signature, Footer note, Offer box')}
                        aria-label={t('Name')}
                        onChange={(event) => setName(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                save();
                            }
                        }}
                    />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setSaving(null)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="button" disabled={name.trim() === ''} onClick={save}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
