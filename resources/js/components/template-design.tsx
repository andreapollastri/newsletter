import { Check, ImageIcon, Monitor, Moon, RotateCcw, Smartphone, Sun, SunMoon, Upload } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { EmailFrame } from '@/components/email-preview';
import { Field } from '@/components/field';
import { MediaPicker } from '@/components/media-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { request } from '@/lib/http';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type Mode = 'light' | 'dark' | 'auto';
type LightColour = 'primary' | 'secondary' | 'background' | 'surface' | 'text';
type DarkColour = 'background' | 'surface' | 'text';

/** The design of a gallery template: app/Support/TemplateDesign.php says what each part does. */
export interface Design {
    layout: string;
    mode: Mode;
    colours: Record<LightColour, string>;
    dark: Record<DarkColour, string>;
    font: string;
    heading_font: string;
    radius: number;
    logo_url: string;
    logo_height: number;
    tagline: string;
    show_web_link: boolean;
    social: Record<string, string>;
    footer_note: string;
}

export interface DesignOptions {
    layouts: Array<{ key: string; name: string; description: string }>;
    fonts: Array<{ key: string; stack: string }>;
    social: string[];
    modes: Mode[];
    brand: { colours: Record<LightColour, string>; dark: Record<DarkColour, string> };
}

export interface RenderedDesign {
    design: Design;
    html: string;
    sample: string;
    preview: string;
}

export const isColour = (value: string) => /^#[0-9a-f]{6}$/i.test(value);

/** An empty list of links arrives from PHP as [] rather than {}. */
export function withSocial(design: Design): Design {
    return { ...design, social: Array.isArray(design.social) ? {} : (design.social ?? {}) };
}

export function isComplete(design: Design): boolean {
    return Object.values(design.colours).every(isColour) && Object.values(design.dark).every(isColour);
}

/** `colour` let through at `weight` over `base`, as BrandKit::mix() does on the server. */
export function mix(colour: string, base: string, weight: number): string {
    const channels = (hex: string) => [1, 3, 5].map((start) => parseInt(hex.slice(start, start + 2), 16));
    const [over, under] = [channels(colour), channels(base)];

    return `#${over.map((value, index) => Math.round(value * weight + under[index] * (1 - weight)).toString(16).padStart(2, '0')).join('')}`;
}

/** The dark colours that go with a primary colour, as EmailTheme::darkFrom() works them out. */
export function darkFrom(primary: string): Design['dark'] {
    return { background: mix(primary, '#05070c', 0.1), surface: mix(primary, '#10131a', 0.1), text: '#e7eaf0' };
}

const modes: Array<[Mode, string, string, ReactNode]> = [
    ['light', msg('Light'), msg('Light colours, everywhere.'), <Sun key="light" className="size-4" />],
    ['dark', msg('Dark'), msg('Dark colours, everywhere.'), <Moon key="dark" className="size-4" />],
    ['auto', msg('Automatic'), msg('Light, and dark where the reader uses dark mode and the mail program allows it (Apple Mail, Outlook for Mac and iOS…). Elsewhere it stays light.'), <SunMoon key="auto" className="size-4" />],
];

const palettes: Array<{ name: string; primary: string; secondary: string }> = [
    { name: msg('Ocean'), primary: '#0284c7', secondary: '#0c4a6e' },
    { name: msg('Sunset'), primary: '#ea580c', secondary: '#7c2d12' },
    { name: msg('Forest'), primary: '#15803d', secondary: '#14532d' },
    { name: msg('Berry'), primary: '#db2777', secondary: '#500724' },
    { name: msg('Violet'), primary: '#7c3aed', secondary: '#2e1065' },
    { name: msg('Mint'), primary: '#0d9488', secondary: '#134e4a' },
    { name: msg('Gold'), primary: '#b45309', secondary: '#1c1917' },
    { name: msg('Graphite'), primary: '#18181b', secondary: '#71717a' },
];

const lightFields: Array<[DarkColour, string, string]> = [
    ['background', msg('Background'), msg('Around the message.')],
    ['surface', msg('Surface'), msg('Behind the content.')],
    ['text', msg('Text'), msg('Headings and paragraphs.')],
];

const fontNames: Record<string, string> = { system: msg('The reader\'s system font'), arial: 'Arial', georgia: 'Georgia', verdana: 'Verdana', trebuchet: 'Trebuchet MS', courier: 'Courier New' };

const networks: Record<string, string> = { website: msg('Website'), instagram: 'Instagram', facebook: 'Facebook', linkedin: 'LinkedIn', x: 'X', youtube: 'YouTube', tiktok: 'TikTok' };

function Section({ title, description, children }: { title: string; description?: string; children: ReactNode }) {
    return (
        <section className="grid gap-3 border-b pb-6 last:border-b-0 last:pb-0">
            <div>
                <h3 className="text-sm font-semibold">{title}</h3>
                {description && <p className="text-xs text-muted-foreground">{description}</p>}
            </div>
            {children}
        </section>
    );
}

export function ColourInput({ id, label, value, onChange, error }: { id: string; label: string; value: string; onChange: (value: string) => void; error?: string }) {
    return (
        <Field label={label} htmlFor={id} error={error ?? (isColour(value) ? undefined : t('Six hexadecimal digits after #, like #2563eb.'))}>
            <div className="relative">
                <input
                    type="color"
                    aria-label={label}
                    value={isColour(value) ? value : '#000000'}
                    onChange={(event) => onChange(event.target.value)}
                    className="absolute top-1/2 left-1.5 size-6 -translate-y-1/2 cursor-pointer rounded border-0 bg-transparent p-0 [&::-moz-color-swatch]:rounded-sm [&::-moz-color-swatch]:border [&::-moz-color-swatch]:border-black/15 [&::-webkit-color-swatch]:rounded-sm [&::-webkit-color-swatch]:border [&::-webkit-color-swatch]:border-black/15 [&::-webkit-color-swatch-wrapper]:p-0"
                />
                <Input id={id} value={value} maxLength={7} spellCheck={false} className="pr-1.5 pl-9 font-mono" onChange={(event) => onChange(event.target.value.trim())} />
            </div>
        </Field>
    );
}

/**
 * Everything a gallery template can change without touching its HTML. Used by the gallery before a
 * template is added, and by the Design tab of the template editor afterwards.
 */
export function DesignPanel({
    design,
    onChange,
    options,
    showLayout = false,
    errors = {},
}: {
    design: Design;
    onChange: (design: Design) => void;
    options: DesignOptions;
    showLayout?: boolean;
    errors?: Record<string, string | undefined>;
}) {
    const [picking, setPicking] = useState(false);
    const set = <K extends keyof Design>(key: K, value: Design[K]) => onChange({ ...design, [key]: value });
    const error = (path: string) => errors[`design.${path}`];

    const applyPalette = (primary: string, secondary: string) =>
        onChange({ ...design, colours: { ...design.colours, primary, secondary, background: mix(primary, '#f6f7f9', 0.07), surface: '#ffffff' }, dark: darkFrom(primary) });
    const brandPalette = () => onChange({ ...design, colours: options.brand.colours, dark: options.brand.dark });
    const isCurrent = (primary: string, secondary: string) => design.colours.primary.toLowerCase() === primary && design.colours.secondary.toLowerCase() === secondary;

    return (
        <div className="grid gap-6">
            {showLayout && (
                <Section title={t('Layout')} description={t('The frame around the message. Colours, fonts and links stay as they are.')}>
                    <div className="grid grid-cols-2 gap-2">
                        {options.layouts.map((layout) => (
                            <button
                                key={layout.key}
                                type="button"
                                onClick={() => set('layout', layout.key)}
                                aria-pressed={design.layout === layout.key}
                                title={layout.description}
                                className={cn(
                                    'flex items-center justify-between gap-2 rounded-md border px-3 py-2 text-left text-sm transition-colors outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50',
                                    design.layout === layout.key && 'border-foreground bg-accent font-medium',
                                )}
                            >
                                <span className="truncate">{layout.name}</span>
                                {design.layout === layout.key && <Check className="size-4 shrink-0" />}
                            </button>
                        ))}
                    </div>
                </Section>
            )}

            <Section title={t('Appearance')}>
                <div className="grid grid-cols-3 gap-2" role="radiogroup" aria-label={t('Appearance')}>
                    {modes.map(([mode, label, , icon]) => (
                        <button
                            key={mode}
                            type="button"
                            role="radio"
                            aria-checked={design.mode === mode}
                            onClick={() => set('mode', mode)}
                            className={cn(
                                'flex flex-col items-center gap-1.5 rounded-md border px-2 py-3 text-xs transition-colors outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50',
                                design.mode === mode && 'border-foreground bg-accent font-medium',
                            )}
                        >
                            {icon}
                            {t(label)}
                        </button>
                    ))}
                </div>
                <p className="text-xs text-muted-foreground">{t(modes.find(([mode]) => mode === design.mode)?.[2] ?? '')}</p>
            </Section>

            <Section title={t('Colours')} description={t('A palette sets the two colours of the brand and the tones that go with them; every colour can then be changed one by one.')}>
                <div className="flex flex-wrap gap-2">
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <button type="button" onClick={brandPalette} aria-label={t('Brand kit')} className="flex h-8 items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium hover:bg-accent">
                                <RotateCcw className="size-3.5" />
                                {t('Brand kit')}
                            </button>
                        </TooltipTrigger>
                        <TooltipContent>{t('Back to the colours of the brand kit')}</TooltipContent>
                    </Tooltip>
                    {palettes.map((palette) => (
                        <Tooltip key={palette.name}>
                            <TooltipTrigger asChild>
                                <button
                                    type="button"
                                    onClick={() => applyPalette(palette.primary, palette.secondary)}
                                    aria-label={t(palette.name)}
                                    aria-pressed={isCurrent(palette.primary, palette.secondary)}
                                    className={cn('relative flex size-8 overflow-hidden rounded-full border-2 border-background shadow-sm ring-1 ring-border transition-transform hover:scale-110', isCurrent(palette.primary, palette.secondary) && 'ring-2 ring-foreground')}
                                >
                                    <span className="h-full w-1/2" style={{ backgroundColor: palette.primary }} />
                                    <span className="h-full w-1/2" style={{ backgroundColor: palette.secondary }} />
                                </button>
                            </TooltipTrigger>
                            <TooltipContent>{t(palette.name)}</TooltipContent>
                        </Tooltip>
                    ))}
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <ColourInput id="design-primary" label={t('Primary')} value={design.colours.primary} error={error('colours.primary')} onChange={(value) => set('colours', { ...design.colours, primary: value })} />
                    <ColourInput id="design-secondary" label={t('Secondary')} value={design.colours.secondary} error={error('colours.secondary')} onChange={(value) => set('colours', { ...design.colours, secondary: value })} />
                </div>
                {design.mode !== 'dark' && (
                    <div className="grid gap-3 rounded-lg border bg-muted/30 p-3">
                        <p className="flex items-center gap-1.5 text-xs font-medium">
                            <Sun className="size-3.5" />
                            {t('Light colours')}
                        </p>
                        <div className="grid gap-3 sm:grid-cols-3">
                            {lightFields.map(([key, label]) => (
                                <ColourInput key={key} id={`design-light-${key}`} label={t(label)} value={design.colours[key]} error={error(`colours.${key}`)} onChange={(value) => set('colours', { ...design.colours, [key]: value })} />
                            ))}
                        </div>
                    </div>
                )}
                {design.mode !== 'light' && (
                    <div className="grid gap-3 rounded-lg border bg-muted/30 p-3">
                        <div className="flex items-center justify-between gap-2">
                            <p className="flex items-center gap-1.5 text-xs font-medium">
                                <Moon className="size-3.5" />
                                {t('Dark colours')}
                            </p>
                            <Button type="button" variant="ghost" size="sm" className="h-7 text-xs" disabled={!isColour(design.colours.primary)} onClick={() => set('dark', darkFrom(design.colours.primary))}>
                                {t('Match the primary colour')}
                            </Button>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            {lightFields.map(([key, label]) => (
                                <ColourInput key={key} id={`design-dark-${key}`} label={t(label)} value={design.dark[key]} error={error(`dark.${key}`)} onChange={(value) => set('dark', { ...design.dark, [key]: value })} />
                            ))}
                        </div>
                    </div>
                )}
                <p className="text-xs text-muted-foreground">{t('Text on buttons and bands turns black or white by itself, and links get lighter or darker until they read well.')}</p>
            </Section>

            <Section title={t('Type and shapes')} description={t('Only fonts every mail program has: a web font would not arrive.')}>
                <div className="grid gap-3 sm:grid-cols-2">
                    {(['heading_font', 'font'] as const).map((key) => (
                        <Field key={key} label={key === 'font' ? t('Text font') : t('Heading font')} htmlFor={`design-${key}`} error={error(key)}>
                            <Select value={design[key]} onValueChange={(value) => set(key, value)}>
                                <SelectTrigger id={`design-${key}`} className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {options.fonts.map((font) => (
                                        <SelectItem key={font.key} value={font.key}>
                                            <span style={{ fontFamily: font.stack }}>{t(fontNames[font.key] ?? font.key)}</span>
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    ))}
                </div>
                <Field label={t('Rounded corners')} htmlFor="design-radius" error={error('radius')}>
                    <div className="flex items-center gap-3">
                        <input id="design-radius" type="range" min={0} max={32} value={design.radius} onChange={(event) => set('radius', Number(event.target.value))} className="flex-1 accent-foreground" />
                        <span className="w-12 text-right text-sm text-muted-foreground tabular-nums">{design.radius} px</span>
                    </div>
                </Field>
            </Section>

            <Section title={t('Header')}>
                <div className="flex items-center gap-4">
                    <div className="flex h-16 w-32 shrink-0 items-center justify-center overflow-hidden rounded-md border p-2" style={{ backgroundColor: isColour(design.colours.surface) ? design.colours.surface : undefined }}>
                        {design.logo_url ? <img src={design.logo_url} alt="" className="max-h-full max-w-full object-contain" /> : <ImageIcon className="size-5 text-muted-foreground/60" aria-hidden />}
                    </div>
                    <div className="grid gap-1.5">
                        <Button type="button" variant="outline" size="sm" onClick={() => setPicking(true)}>
                            <Upload className="size-4" />
                            {design.logo_url ? t('Change the logo') : t('Upload or choose a logo')}
                        </Button>
                        {design.logo_url && (
                            <Button type="button" variant="ghost" size="sm" className="justify-start text-destructive" onClick={() => set('logo_url', '')}>
                                {t('Remove the logo')}
                            </Button>
                        )}
                    </div>
                </div>
                <Field label={t('Address of the image')} htmlFor="design-logo" error={error('logo_url')} hint={t('Without a logo, the name of the organisation is written in the heading font.')}>
                    <Input id="design-logo" type="url" value={design.logo_url} placeholder="https://" onChange={(event) => set('logo_url', event.target.value)} />
                </Field>
                {design.logo_url && (
                    <Field label={t('Height of the logo')} htmlFor="design-logo-height">
                        <div className="flex items-center gap-3">
                            <input id="design-logo-height" type="range" min={20} max={96} step={2} value={design.logo_height} onChange={(event) => set('logo_height', Number(event.target.value))} className="flex-1 accent-foreground" />
                            <span className="w-12 text-right text-sm text-muted-foreground tabular-nums">{design.logo_height} px</span>
                        </div>
                    </Field>
                )}
                <Field label={t('Tagline')} htmlFor="design-tagline" error={error('tagline')} hint={t('A few words next to the name: "Weekly notes on coffee", "Issue of the month". Some layouts write it large.')}>
                    <Input id="design-tagline" value={design.tagline} maxLength={140} onChange={(event) => set('tagline', event.target.value)} />
                </Field>
                <label className="flex items-center justify-between gap-3 text-sm">
                    <span>
                        {t('"View in browser" above the message')}
                        <span className="block text-xs text-muted-foreground">{t('The link is in the footer anyway.')}</span>
                    </span>
                    <Switch checked={design.show_web_link} onCheckedChange={(checked) => set('show_web_link', checked)} />
                </label>
            </Section>

            <Section title={t('Footer')} description={t('Name, address, unsubscribe and preferences are always there.')}>
                <Field label={t('A note above the address')} htmlFor="design-note" error={error('footer_note')} hint={t('Why the reader gets this email, for instance.')}>
                    <Textarea id="design-note" rows={2} maxLength={400} value={design.footer_note} onChange={(event) => set('footer_note', event.target.value)} />
                </Field>
                <div className="grid gap-3 sm:grid-cols-2">
                    {options.social.map((network) => (
                        <Field key={network} label={t(networks[network] ?? network)} htmlFor={`design-social-${network}`} error={error(`social.${network}`)}>
                            <Input
                                id={`design-social-${network}`}
                                type="url"
                                placeholder="https://"
                                value={design.social[network] ?? ''}
                                onChange={(event) => {
                                    const social = { ...design.social, [network]: event.target.value };
                                    if (event.target.value === '') {
                                        delete social[network];
                                    }
                                    set('social', social);
                                }}
                            />
                        </Field>
                    ))}
                </div>
            </Section>

            <MediaPicker open={picking} onOpenChange={setPicking} onSelect={(url) => set('logo_url', url)} />
        </div>
    );
}

/**
 * The design drawn by the server a moment behind the panel: the HTML of the template, a sample message
 * in its colours, and the two together. A colour half typed leaves the last drawing as it was.
 */
export function useRenderedDesign(design: Design | null, initial: RenderedDesign | null = null) {
    const [rendered, setRendered] = useState<RenderedDesign | null>(initial);
    const [problem, setProblem] = useState<{ message: string; errors: Record<string, string | undefined> } | null>(null);
    const [busy, setBusy] = useState(false);
    const serialised = design && isComplete(design) ? JSON.stringify(design) : null;
    const last = useRef<string | null>(initial ? JSON.stringify(initial.design) : null);

    useEffect(() => {
        if (serialised === null || serialised === last.current) {
            return;
        }
        let cancelled = false;
        const timer = setTimeout(() => {
            setBusy(true);
            request<RenderedDesign>('/templates/design', { method: 'POST', body: { design: JSON.parse(serialised) } })
                .then((result) => {
                    if (!cancelled) {
                        last.current = serialised;
                        setRendered({ ...result, design: withSocial(result.design) });
                        setProblem(null);
                    }
                })
                .catch((failure: Error & { data?: { errors?: Record<string, string[]> } }) => {
                    if (!cancelled) {
                        const errors = Object.fromEntries(Object.entries(failure.data?.errors ?? {}).map(([key, messages]) => [key, messages[0]]));
                        setProblem({ message: failure.message, errors });
                    }
                })
                .finally(() => !cancelled && setBusy(false));
        }, 350);

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [serialised]);

    return { rendered, problem, busy };
}

/**
 * The email as a mail program in dark mode shows it: the rules an automatic template keeps for dark mode
 * apply whatever the browser's own setting.
 */
export function inDarkMode(html: string): string {
    return html.replace(/@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)/gi, '@media all');
}

/**
 * How the email will look, a moment behind the panel: at desktop or phone width, and — for an automatic
 * template — in the reader's light or dark mode.
 */
export function DesignPreview({ srcDoc, src, mode, busy, className }: { srcDoc?: string; src?: string; mode: Design['mode']; busy?: boolean; className?: string }) {
    const [device, setDevice] = useState('desktop');
    const [scheme, setScheme] = useState<'light' | 'dark'>('light');

    return (
        <div className={cn('grid min-h-0 grid-rows-[auto_minmax(0,1fr)] gap-2', className)}>
            <div className="flex h-9 items-center justify-between gap-2">
                <span className="flex items-center gap-2 text-sm font-medium">
                    {t('Preview')}
                    {busy && <span className="size-1.5 animate-pulse rounded-full bg-foreground/60" aria-hidden />}
                </span>
                <div className="flex items-center gap-2">
                    {mode === 'auto' && (
                        <Tabs value={scheme} onValueChange={(value) => setScheme(value as 'light' | 'dark')}>
                            <TabsList>
                                <TabsTrigger value="light" aria-label={t('As in light mode')} title={t('As in light mode')}>
                                    <Sun className="size-4" />
                                </TabsTrigger>
                                <TabsTrigger value="dark" aria-label={t('As in dark mode')} title={t('As in dark mode')}>
                                    <Moon className="size-4" />
                                </TabsTrigger>
                            </TabsList>
                        </Tabs>
                    )}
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
            </div>
            <div className="flex min-h-80 justify-center overflow-hidden rounded-xl border bg-muted/40">
                <EmailFrame srcDoc={srcDoc && mode === 'auto' && scheme === 'dark' ? inDarkMode(srcDoc) : srcDoc} src={srcDoc ? undefined : src} className={device === 'mobile' ? 'max-w-[390px] border-x' : undefined} />
            </div>
        </div>
    );
}
