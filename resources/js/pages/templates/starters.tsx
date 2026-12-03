import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Palette, RotateCcw } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { EmailFrame, EmailPreviewDialog } from '@/components/email-preview';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { msg, t } from '@/lib/i18n';

type Colours = Record<'primary' | 'secondary' | 'background' | 'surface' | 'text', string>;

interface Starter {
    key: string;
    name: string;
    description: string;
    colours: Colours;
}

// The five colours a gallery template is drawn with (app/Support/StarterTemplates.php explains each).
const colourFields: Array<[keyof Colours, string, string]> = [
    ['primary', msg('Primary'), msg('Buttons, links and coloured bands.')],
    ['secondary', msg('Secondary'), msg('Second bands, footers, small marks.')],
    ['background', msg('Background'), msg('Around the message.')],
    ['surface', msg('Surface'), msg('Behind the content.')],
    ['text', msg('Text'), msg('Headings and paragraphs.')],
];

const isColour = (value: string) => /^#[0-9a-f]{6}$/i.test(value);

/** Colours for one template before it is added: they start from the brand kit and change only this template. */
function Customise({ starter, onClose }: { starter: Starter; onClose: () => void }) {
    const [colours, setColours] = useState<Colours>(starter.colours);
    const [adding, setAdding] = useState(false);
    const valid = useMemo(() => Object.values(colours).every(isColour), [colours]);
    const changed = useMemo(() => (Object.keys(colours) as Array<keyof Colours>).some((key) => colours[key].toLowerCase() !== starter.colours[key].toLowerCase()), [colours, starter]);
    const address = (values: Colours) => `/templates/starters/${starter.key}/preview?${new URLSearchParams(values)}`;
    const [preview, setPreview] = useState(() => address(starter.colours));

    // The sample follows the colours a moment behind; one half typed leaves it as it was.
    useEffect(() => {
        if (!valid) {
            return;
        }
        const timer = setTimeout(() => setPreview(address(colours)), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [colours, valid]);

    const add = () => router.post(`/templates/starters/${starter.key}`, changed ? { colours } : {}, { onStart: () => setAdding(true), onFinish: () => setAdding(false) });

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-5xl">
                <DialogHeader>
                    <DialogTitle>{starter.name}</DialogTitle>
                    <DialogDescription>{t('The colours start from your brand kit. Change them here for this template only; they are listed again, with what each one does, in a comment at the top of its HTML.')}</DialogDescription>
                </DialogHeader>
                <div className="grid items-start gap-6 md:grid-cols-[17rem_minmax(0,1fr)]">
                    <div className="grid gap-4">
                        {colourFields.map(([key, label, hint]) => (
                            <Field key={key} label={t(label)} htmlFor={`starter-${key}`} hint={t(hint)} error={isColour(colours[key]) ? undefined : t('Six hexadecimal digits after #, like #2563eb.')}>
                                <div className="flex gap-2">
                                    <input
                                        type="color"
                                        aria-label={t(label)}
                                        value={isColour(colours[key]) ? colours[key] : '#000000'}
                                        onChange={(event) => setColours({ ...colours, [key]: event.target.value })}
                                        className="h-9 w-12 shrink-0 cursor-pointer rounded-md border bg-transparent p-1"
                                    />
                                    <Input id={`starter-${key}`} value={colours[key]} maxLength={7} spellCheck={false} className="font-mono" onChange={(event) => setColours({ ...colours, [key]: event.target.value })} />
                                </div>
                            </Field>
                        ))}
                        <Button type="button" variant="ghost" size="sm" className="justify-start" disabled={!changed} onClick={() => setColours(starter.colours)}>
                            <RotateCcw className="size-4" />
                            {t('Back to the colours it came with')}
                        </Button>
                    </div>
                    <div className="h-[60vh] min-h-80 overflow-hidden rounded-xl border bg-muted/40">
                        <EmailFrame src={preview} />
                    </div>
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('Cancel')}
                    </Button>
                    <Button type="button" disabled={!valid || adding} onClick={add}>
                        {t('Add to my templates')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function TemplateStarters({ starters, canEditBrand }: { starters: Starter[]; canEditBrand: boolean }) {
    const [viewing, setViewing] = useState<Starter | null>(null);
    const [customising, setCustomising] = useState<Starter | null>(null);

    return (
        <Page
            title={t('Start from a template')}
            description={t('Twelve templates drawn with your brand kit, built to look right in Gmail, Outlook and Apple Mail. Pick one, adjust its colours if you like, and it is yours to change.')}
            actions={
                <>
                    <Button variant="outline" asChild>
                        <Link href="/templates">
                            <ArrowLeft className="size-4" />
                            {t('Templates')}
                        </Link>
                    </Button>
                    {canEditBrand && (
                        <Button variant="outline" asChild>
                            <Link href="/brand">
                                <Palette className="size-4" />
                                {t('Brand kit')}
                            </Link>
                        </Button>
                    )}
                </>
            }
        >
            <ul className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                {starters.map((starter) => (
                    <li key={starter.key} className="overflow-hidden rounded-xl border bg-card shadow-xs">
                        <button type="button" onClick={() => setViewing(starter)} aria-label={t('Preview :name', { name: starter.name })} className="relative block h-72 w-full overflow-hidden border-b bg-muted/40 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50">
                            {/* The email at its real width, shown at half size; the frame cannot be clicked into. */}
                            <iframe title={starter.name} src={`/templates/starters/${starter.key}/preview`} sandbox="" loading="lazy" tabIndex={-1} className="pointer-events-none absolute top-0 left-1/2 h-[576px] w-[640px] origin-top -translate-x-1/2 scale-50 bg-white" />
                        </button>
                        <div className="grid gap-3 p-4">
                            <div>
                                <p className="font-medium">{starter.name}</p>
                                <p className="text-sm text-muted-foreground">{starter.description}</p>
                            </div>
                            <div className="flex gap-2">
                                <Button type="button" className="flex-1" onClick={() => setCustomising(starter)}>
                                    {t('Use this template')}
                                </Button>
                                <Button type="button" variant="outline" onClick={() => setViewing(starter)}>
                                    {t('Preview')}
                                </Button>
                            </div>
                        </div>
                    </li>
                ))}
            </ul>
            {viewing && <EmailPreviewDialog open onOpenChange={(open) => !open && setViewing(null)} src={`/templates/starters/${viewing.key}/preview`} title={viewing.name} />}
            {customising && <Customise key={customising.key} starter={customising} onClose={() => setCustomising(null)} />}
        </Page>
    );
}
