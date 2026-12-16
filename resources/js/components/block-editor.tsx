import {
    AlignCenter, AlignLeft, AlignRight, ArrowDown, ArrowUp, Bookmark, ChartColumn, CodeXml, Columns2, Copy, GripVertical, Heading, IdCard, Image as ImageIcon, LayoutTemplate, Minus, Monitor,
    MousePointerClick, MoveVertical, Plus, Quote, Search, Smartphone, Sparkles, Ticket, Trash2, Type, X,
} from 'lucide-react';
import { lazy, Suspense, useEffect, useRef, useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { EmailFrame } from '@/components/email-preview';
import { Field } from '@/components/field';
import { MediaPicker } from '@/components/media-picker';
import { RichEditor } from '@/components/rich-editor';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { Toggle } from '@/components/ui/toggle';
import { request, requestText } from '@/lib/http';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

const CodeEditor = lazy(() => import('@/components/code-editor'));

type Align = 'left' | 'center' | 'right';

export type Block = { id: string } & (
    | { type: 'heading'; text: string; level: 1 | 2 | 3; align: Align }
    | { type: 'text'; html: string }
    | { type: 'image'; src: string; alt: string; href: string; width: number; align: Align; caption?: string; rounded?: boolean }
    | { type: 'button'; label: string; href: string; align: Align; style: 'filled' | 'outline'; size?: 'small' | 'medium' | 'large'; colour?: 'primary' | 'secondary'; full?: boolean }
    | { type: 'divider'; style?: 'line' | 'dashed' | 'dots' | 'accent' }
    | { type: 'spacer'; height: number }
    | { type: 'columns'; left: string; right: string }
    | { type: 'hero'; kicker: string; title: string; text: string; label: string; href: string; background: 'gradient' | 'primary' | 'secondary' | 'tint' | 'image'; image: string; align: 'left' | 'center' }
    | { type: 'card'; image: string; alt: string; title: string; text: string; meta: string; label: string; href: string; layout: 'stacked' | 'side' }
    | { type: 'quote'; text: string; author: string; role: string; style: 'quote' | 'note' | 'highlight' }
    | { type: 'stats'; items: Array<{ value: string; label: string }> }
    | { type: 'coupon'; code: string; title: string; text: string; label: string; href: string }
    | { type: 'html'; html: string }
);

type BlockData = Omit<Block, 'id'>;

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

type Group = 'text' | 'media' | 'showcase' | 'layout' | 'advanced';

interface Kind {
    type: Block['type'];
    label: string;
    description: string;
    group: Group;
    icon: ReactNode;
    make: () => BlockData;
}

const groups: Array<[Group, string]> = [
    ['text', msg('Text')],
    ['media', msg('Pictures and actions')],
    ['showcase', msg('To stand out')],
    ['layout', msg('Layout')],
    ['advanced', msg('Advanced')],
];

const kinds: Kind[] = [
    { type: 'heading', label: msg('Heading'), description: msg('A title in three sizes.'), group: 'text', icon: <Heading className="size-4" />, make: () => ({ type: 'heading', text: '', level: 2, align: 'left' }) },
    { type: 'text', label: msg('Text'), description: msg('Paragraphs, lists, links.'), group: 'text', icon: <Type className="size-4" />, make: () => ({ type: 'text', html: '' }) },
    { type: 'quote', label: msg('Quote'), description: msg('A quotation, a note, a statement.'), group: 'text', icon: <Quote className="size-4" />, make: () => ({ type: 'quote', text: '', author: '', role: '', style: 'quote' }) },
    { type: 'image', label: msg('Picture'), description: msg('With a link and a caption.'), group: 'media', icon: <ImageIcon className="size-4" />, make: () => ({ type: 'image', src: '', alt: '', href: '', width: 100, align: 'center', caption: '', rounded: false }) },
    { type: 'button', label: msg('Button'), description: msg('A call to action.'), group: 'media', icon: <MousePointerClick className="size-4" />, make: () => ({ type: 'button', label: '', href: '', align: 'center', style: 'filled', size: 'medium', colour: 'primary', full: false }) },
    { type: 'card', label: msg('Card'), description: msg('An article, a product, an event.'), group: 'media', icon: <IdCard className="size-4" />, make: () => ({ type: 'card', image: '', alt: '', title: '', text: '', meta: '', label: '', href: '', layout: 'stacked' }) },
    { type: 'hero', label: msg('Hero'), description: msg('A large opening on colour.'), group: 'showcase', icon: <Sparkles className="size-4" />, make: () => ({ type: 'hero', kicker: '', title: '', text: '', label: '', href: '', background: 'gradient', image: '', align: 'left' }) },
    { type: 'stats', label: msg('Figures'), description: msg('Up to four numbers that count.'), group: 'showcase', icon: <ChartColumn className="size-4" />, make: () => ({ type: 'stats', items: [{ value: '', label: '' }, { value: '', label: '' }, { value: '', label: '' }] }) },
    { type: 'coupon', label: msg('Coupon'), description: msg('A code to copy, an offer.'), group: 'showcase', icon: <Ticket className="size-4" />, make: () => ({ type: 'coupon', code: '', title: '', text: '', label: '', href: '' }) },
    { type: 'columns', label: msg('Two columns'), description: msg('Side by side, stacked on phones.'), group: 'layout', icon: <Columns2 className="size-4" />, make: () => ({ type: 'columns', left: '', right: '' }) },
    { type: 'divider', label: msg('Line'), description: msg('A line, dashes, dots or a stroke.'), group: 'layout', icon: <Minus className="size-4" />, make: () => ({ type: 'divider', style: 'line' }) },
    { type: 'spacer', label: msg('Space'), description: msg('Room to breathe.'), group: 'layout', icon: <MoveVertical className="size-4" />, make: () => ({ type: 'spacer', height: 24 }) },
    { type: 'html', label: 'HTML', description: msg('Code written by hand, sent as it is.'), group: 'advanced', icon: <CodeXml className="size-4" />, make: () => ({ type: 'html', html: '' }) },
];

/** Where a sample link points until a real address is written: the checklist reminds who forgets. */
const SAMPLE_URL = 'https://example.com';

/** Ready-made sections: a few blocks that go well together, with sample text to replace. */
const sections: Array<{ name: string; description: string; icon: ReactNode; blocks: () => BlockData[] }> = [
    {
        name: msg('Opening'),
        description: msg('A hero on a gradient, then a few words.'),
        icon: <Sparkles className="size-4" />,
        blocks: () => [
            { type: 'hero', kicker: t('This month'), title: t('The headline of this issue'), text: t('One or two sentences that make people want to read on.'), label: t('Read the story'), href: SAMPLE_URL, background: 'gradient', image: '', align: 'left' },
            { type: 'text', html: `<p>${t('Here is what is new this month, in a few minutes of reading.')}</p>` },
        ],
    },
    {
        name: msg('Product launch'),
        description: msg('A statement, a card with picture and price, a button.'),
        icon: <LayoutTemplate className="size-4" />,
        blocks: () => [
            { type: 'heading', text: t('Meet the new arrival'), level: 1, align: 'center' },
            { type: 'text', html: `<p style="text-align: center">${t('Designed with care, made to last. Here is why you will love it.')}</p>` },
            { type: 'card', image: '', alt: '', title: t('Product name'), text: t('What it is, what it does, why it is different — in two lines.'), meta: t('From €29'), label: t('Discover it'), href: SAMPLE_URL, layout: 'stacked' },
            { type: 'button', label: t('Order now'), href: SAMPLE_URL, align: 'center', style: 'filled', size: 'large', colour: 'primary', full: false },
        ],
    },
    {
        name: msg('Numbers of the month'),
        description: msg('A heading, three figures and a comment.'),
        icon: <ChartColumn className="size-4" />,
        blocks: () => [
            { type: 'heading', text: t('This month in numbers'), level: 2, align: 'left' },
            { type: 'stats', items: [{ value: '1,240', label: t('New readers') }, { value: '68%', label: t('Opened the last issue') }, { value: '12', label: t('Countries') }] },
            { type: 'text', html: `<p>${t('A short comment on what the numbers say, and what comes next.')}</p>` },
        ],
    },
    {
        name: msg('Event invitation'),
        description: msg('A card with date and place, and a note.'),
        icon: <IdCard className="size-4" />,
        blocks: () => [
            { type: 'card', image: '', alt: '', title: t('Name of the event'), text: t('Where it takes place, what happens, who is there.'), meta: t('Thursday 14 May · 6 pm'), label: t('Save my seat'), href: SAMPLE_URL, layout: 'stacked' },
            { type: 'quote', text: t('Places are limited: book yours before Friday.'), author: '', role: '', style: 'note' },
        ],
    },
    {
        name: msg('Testimonial'),
        description: msg('What a customer says, on colour.'),
        icon: <Quote className="size-4" />,
        blocks: () => [{ type: 'quote', text: t('It changed the way we work. We cannot imagine going back.'), author: t('Name Surname'), role: t('Role, Company'), style: 'highlight' }],
    },
    {
        name: msg('Special offer'),
        description: msg('A line, a coupon and a button.'),
        icon: <Ticket className="size-4" />,
        blocks: () => [
            { type: 'divider', style: 'accent' },
            { type: 'coupon', code: 'WELCOME20', title: t('20% off your next order'), text: t('Valid until the end of the month, on everything.'), label: t('Use it now'), href: SAMPLE_URL },
        ],
    },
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
        case 'hero':
        case 'card':
            return block.title;
        case 'quote':
            return block.text;
        case 'stats':
            return block.items.map((item) => [item.value, item.label].filter(Boolean).join(' ')).filter(Boolean).join(' · ');
        case 'coupon':
            return [block.code, block.title].filter(Boolean).join(' — ');
        case 'html':
            return plain(block.html) || block.html.slice(0, 80);
        default:
            return '';
    }
}

/** A small set of choices, side by side. */
function Choice<T extends string>({ value, options, onChange, label }: { value: T; options: Array<[T, string, ReactNode?]>; onChange: (value: T) => void; label: string }) {
    return (
        <div className="flex flex-wrap gap-1" role="group" aria-label={label}>
            {options.map(([option, text, icon]) => (
                <Toggle key={option} size="sm" variant="outline" pressed={value === option} onPressedChange={() => onChange(option)} className="h-9 gap-1.5 px-3 text-xs">
                    {icon}
                    {t(text)}
                </Toggle>
            ))}
        </div>
    );
}

/** A picture's address, typed or taken from the media library. */
function PictureField({ id, label, value, onChange, hint }: { id: string; label: string; value: string; onChange: (value: string) => void; hint?: string }) {
    const [picking, setPicking] = useState(false);

    return (
        <Field label={label} htmlFor={id} hint={hint}>
            <div className="flex gap-2">
                <Input id={id} type="url" value={value} placeholder="https://" onChange={(event) => onChange(event.target.value)} />
                <Button type="button" variant="outline" onClick={() => setPicking(true)}>
                    {t('Library')}
                </Button>
            </div>
            <MediaPicker open={picking} onOpenChange={setPicking} onSelect={onChange} />
        </Field>
    );
}

/** The text of a link and where it leads, used by heroes, cards and coupons. */
function ActionFields({ id, label, href, change, labelText }: { id: string; label: string; href: string; change: (patch: Record<string, unknown>) => void; labelText: string }) {
    return (
        <div className="grid items-start gap-3 sm:grid-cols-2">
            <Field label={labelText} htmlFor={`label-${id}`} hint={t('Leave it empty for none.')}>
                <Input id={`label-${id}`} value={label} maxLength={120} onChange={(event) => change({ label: event.target.value })} />
            </Field>
            <Field label={t('Where it leads')} htmlFor={`href-${id}`}>
                <Input id={`href-${id}`} type="text" value={href} placeholder="https://" onChange={(event) => change({ href: event.target.value })} />
            </Field>
        </div>
    );
}

const backgrounds: Array<['gradient' | 'primary' | 'secondary' | 'tint' | 'image', string]> = [
    ['gradient', msg('Gradient')],
    ['primary', msg('Primary')],
    ['secondary', msg('Secondary')],
    ['tint', msg('Tint')],
    ['image', msg('Picture')],
];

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
                    <PictureField id={`src-${block.id}`} label={t('Picture address')} value={block.src} onChange={(src) => change({ src })} />
                    <div className="grid items-start gap-3 sm:grid-cols-2">
                        <Field label={t('Description (alt text)')} htmlFor={`alt-${block.id}`} hint={t('Read aloud by screen readers and shown when pictures are blocked.')}>
                            <Input id={`alt-${block.id}`} value={block.alt} maxLength={300} onChange={(event) => change({ alt: event.target.value })} />
                        </Field>
                        <Field label={t('Link (optional)')} htmlFor={`href-${block.id}`}>
                            <Input id={`href-${block.id}`} type="url" value={block.href} placeholder="https://" onChange={(event) => change({ href: event.target.value })} />
                        </Field>
                    </div>
                    <Field label={t('Caption (optional)')} htmlFor={`caption-${block.id}`}>
                        <Input id={`caption-${block.id}`} value={block.caption ?? ''} maxLength={300} onChange={(event) => change({ caption: event.target.value })} />
                    </Field>
                    <div className="flex flex-wrap items-center gap-4">
                        <label className="flex items-center gap-2 text-sm">
                            {t('Width')}
                            <input type="range" min={10} max={100} step={5} value={block.width} onChange={(event) => change({ width: Number(event.target.value) })} className="w-36 accent-foreground" />
                            <span className="w-10 text-muted-foreground tabular-nums">{block.width}%</span>
                        </label>
                        <AlignPicker value={block.align} onChange={(align) => change({ align })} />
                        <label className="flex items-center gap-2 text-sm">
                            <Switch checked={block.rounded ?? false} onCheckedChange={(rounded) => change({ rounded })} />
                            {t('Rounded corners')}
                        </label>
                    </div>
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
                        <Choice label={t('Style')} value={block.style} onChange={(style) => change({ style })} options={[['filled', msg('Filled')], ['outline', msg('Outline')]]} />
                        <Choice label={t('Colour')} value={block.colour ?? 'primary'} onChange={(colour) => change({ colour })} options={[['primary', msg('Primary')], ['secondary', msg('Secondary')]]} />
                        <Choice label={t('Size')} value={block.size ?? 'medium'} onChange={(size) => change({ size })} options={[['small', msg('Small')], ['medium', msg('Medium')], ['large', msg('Large')]]} />
                    </div>
                    <div className="flex flex-wrap items-center gap-4">
                        {!block.full && <AlignPicker value={block.align} onChange={(align) => change({ align })} />}
                        <label className="flex items-center gap-2 text-sm">
                            <Switch checked={block.full ?? false} onCheckedChange={(full) => change({ full })} />
                            {t('As wide as the message')}
                        </label>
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
        case 'divider':
            return (
                <Choice
                    label={t('Style')}
                    value={block.style ?? 'line'}
                    onChange={(style) => change({ style })}
                    options={[
                        ['line', msg('Line')],
                        ['dashed', msg('Dashes')],
                        ['dots', msg('Dots')],
                        ['accent', msg('Stroke of colour')],
                    ]}
                />
            );
        case 'hero':
            return (
                <div className="grid gap-3">
                    <Field label={t('Background')}>
                        <Choice value={block.background} onChange={(background) => change({ background })} options={backgrounds} label={t('Background')} />
                    </Field>
                    {block.background === 'image' && <PictureField id={`hero-image-${block.id}`} label={t('Picture behind the text')} value={block.image} onChange={(image) => change({ image })} hint={t('Darkened a little so that white text reads on it. Mail programs that draw no background pictures (Outlook on Windows) show a dark colour instead.')} />}
                    <div className="grid items-start gap-3 sm:grid-cols-[1fr_2fr]">
                        <Field label={t('Above the title')} htmlFor={`kicker-${block.id}`}>
                            <Input id={`kicker-${block.id}`} value={block.kicker} maxLength={80} placeholder={t('New this month')} onChange={(event) => change({ kicker: event.target.value })} />
                        </Field>
                        <Field label={t('Title')} htmlFor={`title-${block.id}`}>
                            <Input id={`title-${block.id}`} autoFocus value={block.title} maxLength={200} onChange={(event) => change({ title: event.target.value })} />
                        </Field>
                    </div>
                    <Field label={t('Text')} htmlFor={`text-${block.id}`}>
                        <Textarea id={`text-${block.id}`} rows={2} value={block.text} maxLength={600} onChange={(event) => change({ text: event.target.value })} />
                    </Field>
                    <ActionFields id={block.id} label={block.label} href={block.href} change={change} labelText={t('Text on the button')} />
                    <Choice
                        label={t('Alignment')}
                        value={block.align}
                        onChange={(align) => change({ align })}
                        options={[
                            ['left', msg('Left'), <AlignLeft key="l" className="size-4" />],
                            ['center', msg('Centre'), <AlignCenter key="c" className="size-4" />],
                        ]}
                    />
                </div>
            );
        case 'card':
            return (
                <div className="grid gap-3">
                    <div className="grid items-start gap-3 sm:grid-cols-2">
                        <PictureField id={`card-image-${block.id}`} label={t('Picture (optional)')} value={block.image} onChange={(image) => change({ image })} />
                        <Field label={t('Description (alt text)')} htmlFor={`card-alt-${block.id}`}>
                            <Input id={`card-alt-${block.id}`} value={block.alt} maxLength={300} onChange={(event) => change({ alt: event.target.value })} />
                        </Field>
                    </div>
                    <div className="grid items-start gap-3 sm:grid-cols-[1fr_2fr]">
                        <Field label={t('Above the title')} htmlFor={`meta-${block.id}`} hint={t('A date, a price, a category.')}>
                            <Input id={`meta-${block.id}`} value={block.meta} maxLength={80} onChange={(event) => change({ meta: event.target.value })} />
                        </Field>
                        <Field label={t('Title')} htmlFor={`card-title-${block.id}`}>
                            <Input id={`card-title-${block.id}`} autoFocus value={block.title} maxLength={200} onChange={(event) => change({ title: event.target.value })} />
                        </Field>
                    </div>
                    <Field label={t('Text')} htmlFor={`card-text-${block.id}`}>
                        <Textarea id={`card-text-${block.id}`} rows={3} value={block.text} maxLength={1000} onChange={(event) => change({ text: event.target.value })} />
                    </Field>
                    <ActionFields id={block.id} label={block.label} href={block.href} change={change} labelText={t('Text of the link')} />
                    <Choice label={t('Picture')} value={block.layout} onChange={(layout) => change({ layout })} options={[['stacked', msg('Above the text')], ['side', msg('Beside the text')]]} />
                </div>
            );
        case 'quote':
            return (
                <div className="grid gap-3">
                    <Choice
                        label={t('Style')}
                        value={block.style}
                        onChange={(style) => change({ style })}
                        options={[
                            ['quote', msg('Quotation')],
                            ['note', msg('Note')],
                            ['highlight', msg('On colour')],
                        ]}
                    />
                    <Textarea autoFocus rows={3} value={block.text} maxLength={1000} aria-label={t('Text')} placeholder={t('What was said, or what must not be missed')} onChange={(event) => change({ text: event.target.value })} />
                    <div className="grid items-start gap-3 sm:grid-cols-2">
                        <Field label={t('Who says it')} htmlFor={`author-${block.id}`}>
                            <Input id={`author-${block.id}`} value={block.author} maxLength={120} onChange={(event) => change({ author: event.target.value })} />
                        </Field>
                        <Field label={t('Role or company')} htmlFor={`role-${block.id}`}>
                            <Input id={`role-${block.id}`} value={block.role} maxLength={120} onChange={(event) => change({ role: event.target.value })} />
                        </Field>
                    </div>
                </div>
            );
        case 'stats':
            return (
                <div className="grid gap-2">
                    {block.items.map((item, index) => (
                        <div key={index} className="grid grid-cols-[7rem_minmax(0,1fr)_auto] items-center gap-2">
                            <Input value={item.value} maxLength={20} placeholder="48%" aria-label={t('Figure :number', { number: index + 1 })} className="font-semibold" onChange={(event) => change({ items: block.items.map((other, position) => (position === index ? { ...other, value: event.target.value } : other)) })} />
                            <Input value={item.label} maxLength={60} placeholder={t('What it counts')} aria-label={t('Label of figure :number', { number: index + 1 })} onChange={(event) => change({ items: block.items.map((other, position) => (position === index ? { ...other, label: event.target.value } : other)) })} />
                            <Button type="button" variant="ghost" size="icon" className="size-8" disabled={block.items.length === 1} aria-label={t('Remove')} onClick={() => change({ items: block.items.filter((_, position) => position !== index) })}>
                                <X className="size-3.5" />
                            </Button>
                        </div>
                    ))}
                    {block.items.length < 4 && (
                        <Button type="button" variant="outline" size="sm" className="justify-self-start" onClick={() => change({ items: [...block.items, { value: '', label: '' }] })}>
                            <Plus className="size-4" />
                            {t('Add a figure')}
                        </Button>
                    )}
                </div>
            );
        case 'coupon':
            return (
                <div className="grid gap-3">
                    <div className="grid items-start gap-3 sm:grid-cols-[1fr_2fr]">
                        <Field label={t('Code')} htmlFor={`code-${block.id}`}>
                            <Input id={`code-${block.id}`} autoFocus value={block.code} maxLength={40} className="font-mono uppercase" onChange={(event) => change({ code: event.target.value })} />
                        </Field>
                        <Field label={t('What it gives')} htmlFor={`coupon-title-${block.id}`}>
                            <Input id={`coupon-title-${block.id}`} value={block.title} maxLength={120} placeholder={t('20% off your next order')} onChange={(event) => change({ title: event.target.value })} />
                        </Field>
                    </div>
                    <Field label={t('Conditions')} htmlFor={`coupon-text-${block.id}`}>
                        <Input id={`coupon-text-${block.id}`} value={block.text} maxLength={300} onChange={(event) => change({ text: event.target.value })} />
                    </Field>
                    <ActionFields id={block.id} label={block.label} href={block.href} change={change} labelText={t('Text on the button')} />
                </div>
            );
        case 'html':
            return (
                <div className="grid gap-2">
                    <div className="h-64 overflow-hidden rounded-md border">
                        <Suspense fallback={<Skeleton className="h-full w-full rounded-none" />}>
                            <CodeEditor value={block.html} onChange={(html) => change({ html })} />
                        </Suspense>
                    </div>
                    <p className="text-xs text-muted-foreground">{t('Sent exactly as it is written: use tables and inline styles, as mail programs expect. Merge tags such as {{name}} work here too.')}</p>
                </div>
            );
        default:
            return null;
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

/**
 * Everything that can be added: blocks by kind, ready-made sections, and the blocks saved for reuse.
 */
function AddBlockPalette({ onAdd, saved, onForget }: { onAdd: (blocks: BlockData[]) => void; saved: SavedBlock[]; onForget: (block: SavedBlock) => void }) {
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [tab, setTab] = useState('blocks');
    const query = search.trim().toLowerCase();
    const matches = (...texts: string[]) => query === '' || texts.some((text) => t(text).toLowerCase().includes(query));
    const pick = (blocks: BlockData[]) => {
        onAdd(blocks);
        setOpen(false);
        setSearch('');
    };

    const tile = 'flex items-start gap-3 rounded-lg border bg-card p-3 text-left transition-colors outline-none hover:border-foreground/30 hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50';

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button type="button" size="sm">
                    <Plus className="size-4" />
                    {t('Add block')}
                </Button>
            </PopoverTrigger>
            {/* Focus goes to the first field of the new block, not back to this button. */}
            <PopoverContent align="end" className="w-[min(40rem,calc(100vw-2rem))] p-0" onCloseAutoFocus={(event) => event.preventDefault()}>
                <div className="flex items-center gap-2 border-b p-3">
                    <Tabs value={tab} onValueChange={setTab}>
                        <TabsList>
                            <TabsTrigger value="blocks">{t('Blocks')}</TabsTrigger>
                            <TabsTrigger value="sections">{t('Sections')}</TabsTrigger>
                            {saved.length > 0 && <TabsTrigger value="saved">{t('Saved')}</TabsTrigger>}
                        </TabsList>
                    </Tabs>
                    <div className="relative ml-auto w-44">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                        <Input value={search} onChange={(event) => setSearch(event.target.value)} placeholder={t('Search')} aria-label={t('Search')} className="h-8 pl-8 text-sm" />
                    </div>
                </div>
                <div className="max-h-[60vh] overflow-y-auto p-3">
                    {tab === 'blocks' &&
                        groups.map(([group, title]) => {
                            const shown = kinds.filter((kind) => kind.group === group && matches(kind.label, kind.description));

                            return shown.length === 0 ? null : (
                                <div key={group} className="mb-4 last:mb-0">
                                    <p className="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase">{t(title)}</p>
                                    <div className="grid gap-2 sm:grid-cols-3">
                                        {shown.map((kind) => (
                                            <button key={kind.type} type="button" className={tile} onClick={() => pick([kind.make()])}>
                                                <span className="flex size-8 shrink-0 items-center justify-center rounded-md bg-muted text-foreground">{kind.icon}</span>
                                                <span className="min-w-0">
                                                    <span className="block text-sm font-medium">{t(kind.label)}</span>
                                                    <span className="block text-xs text-muted-foreground">{t(kind.description)}</span>
                                                </span>
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            );
                        })}
                    {tab === 'sections' && (
                        <div className="grid gap-2 sm:grid-cols-2">
                            {sections
                                .filter((section) => matches(section.name, section.description))
                                .map((section) => (
                                    <button key={section.name} type="button" className={tile} onClick={() => pick(section.blocks())}>
                                        <span className="flex size-8 shrink-0 items-center justify-center rounded-md bg-primary text-primary-foreground">{section.icon}</span>
                                        <span className="min-w-0">
                                            <span className="block text-sm font-medium">{t(section.name)}</span>
                                            <span className="block text-xs text-muted-foreground">{t(section.description)}</span>
                                        </span>
                                    </button>
                                ))}
                            <p className="text-xs text-muted-foreground sm:col-span-2">{t('Sections add several blocks at once, with sample text and links to example.com: replace them before sending.')}</p>
                        </div>
                    )}
                    {tab === 'saved' && (
                        <ul className="grid gap-1">
                            {saved
                                .filter((savedBlock) => query === '' || savedBlock.name.toLowerCase().includes(query))
                                .map((savedBlock) => (
                                    <li key={savedBlock.id} className="flex items-center gap-2 rounded-md hover:bg-accent">
                                        <button type="button" className="flex min-w-0 flex-1 items-center gap-2 px-2 py-2 text-left text-sm" onClick={() => pick([savedBlock.block])}>
                                            <Bookmark className="size-4 shrink-0 text-muted-foreground" />
                                            <span className="truncate">{savedBlock.name}</span>
                                            <span className="truncate text-xs text-muted-foreground">{t(kinds.find((kind) => kind.type === savedBlock.block.type)?.label ?? '')}</span>
                                        </button>
                                        <button type="button" aria-label={t('Delete the saved block :name', { name: savedBlock.name })} className="mr-1 rounded p-1 text-muted-foreground hover:text-destructive" onClick={() => onForget(savedBlock)}>
                                            <X className="size-3.5" />
                                        </button>
                                    </li>
                                ))}
                        </ul>
                    )}
                </div>
            </PopoverContent>
        </Popover>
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

    const add = (added: BlockData[]) => {
        const created = added.map((block) => ({ ...block, id: newId() }) as Block);
        const position = selected === null ? blocks.length : blocks.findIndex((existing) => existing.id === selected) + 1;
        onChange([...blocks.slice(0, position), ...created, ...blocks.slice(position)]);
        setSelected(created[0]?.id ?? null);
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
                    <AddBlockPalette onAdd={add} saved={library} onForget={forget} />
                </div>

                <ol className={cn('grid grid-cols-1 gap-2', error && 'rounded-md ring-1 ring-destructive')}>
                    {blocks.length === 0 && (
                        <li className="rounded-md border border-dashed px-4 py-10 text-center text-sm text-muted-foreground">{t('Start with a block or a ready-made section: "Add block" is up here on the right.')}</li>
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
                <p className="text-xs text-muted-foreground">{t('Colours, fonts and corners come from the template — or from the brand kit for a template written by hand. Merge tags such as {{name}} work in every block.')}</p>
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
