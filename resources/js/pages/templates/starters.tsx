import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Eye, Moon, Palette, Sparkles, Sun, SunMoon } from 'lucide-react';
import { useState } from 'react';
import { EmailPreviewDialog } from '@/components/email-preview';
import { Page } from '@/components/page';
import { DesignPanel, DesignPreview, isComplete, useRenderedDesign, withSocial, type Design, type DesignOptions } from '@/components/template-design';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Starter {
    key: string;
    name: string;
    description: string;
    design: Design;
}

type Showing = 'designed' | 'light' | 'dark';

const previewUrl = (key: string, showing: Showing) => `/templates/starters/${key}/preview${showing === 'designed' ? '' : `?mode=${showing}`}`;

/** The whole design of one template before it is added: it starts from the brand kit and changes only this template. */
function Customise({ starter, options, onClose }: { starter: Starter; options: DesignOptions; onClose: () => void }) {
    const [design, setDesign] = useState<Design>(() => withSocial(starter.design));
    const [adding, setAdding] = useState(false);
    const { rendered, problem, busy } = useRenderedDesign(design);

    const add = () => router.post(`/templates/starters/${starter.key}`, { design: JSON.parse(JSON.stringify(design)) }, { onStart: () => setAdding(true), onFinish: () => setAdding(false) });

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="flex h-[92vh] flex-col gap-4 sm:max-w-6xl">
                <DialogHeader>
                    <DialogTitle>{starter.name}</DialogTitle>
                    <DialogDescription>{t('It starts from your brand kit. Everything you set here stays with the template: change it again at any time from its Design tab, without touching any HTML.')}</DialogDescription>
                </DialogHeader>
                <div className="grid min-h-0 flex-1 gap-6 md:grid-cols-[23rem_minmax(0,1fr)]">
                    <div className="min-h-0 overflow-y-auto pr-2">
                        <DesignPanel design={design} onChange={setDesign} options={options} errors={problem?.errors} />
                    </div>
                    <DesignPreview srcDoc={rendered?.preview} src={previewUrl(starter.key, 'designed')} mode={design.mode} busy={busy} />
                </div>
                <DialogFooter className="items-center">
                    {problem && <p className="mr-auto text-xs text-destructive">{problem.message}</p>}
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('Cancel')}
                    </Button>
                    <Button type="button" disabled={!isComplete(design) || adding || problem !== null} onClick={add}>
                        <Sparkles className="size-4" />
                        {t('Add to my templates')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function TemplateStarters({ starters, options, canEditBrand }: { starters: Starter[]; options: DesignOptions; canEditBrand: boolean }) {
    const [viewing, setViewing] = useState<Starter | null>(null);
    const [customising, setCustomising] = useState<Starter | null>(null);
    const [showing, setShowing] = useState<Showing>('designed');

    return (
        <Page
            title={t('Start from a template')}
            description={t('Ten layouts drawn with your brand kit, light, dark or automatic, built to look right in Gmail, Outlook and Apple Mail. Pick one, make it yours in a click — and restyle it later without touching any code.')}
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
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">{t('Every template has a light, a dark and an automatic appearance: see them all one way or the other.')}</p>
                <Tabs value={showing} onValueChange={(value) => setShowing(value as Showing)}>
                    <TabsList>
                        <TabsTrigger value="designed">
                            <SunMoon className="size-4" />
                            {t('As designed')}
                        </TabsTrigger>
                        <TabsTrigger value="light">
                            <Sun className="size-4" />
                            {t('Light')}
                        </TabsTrigger>
                        <TabsTrigger value="dark">
                            <Moon className="size-4" />
                            {t('Dark')}
                        </TabsTrigger>
                    </TabsList>
                </Tabs>
            </div>
            <ul className="grid gap-6 sm:grid-cols-2 xl:grid-cols-3">
                {starters.map((starter) => {
                    const { colours } = starter.design;

                    return (
                        <li key={starter.key} className="group flex flex-col overflow-hidden rounded-2xl border bg-card shadow-xs transition-shadow hover:shadow-lg">
                            <button type="button" onClick={() => setViewing(starter)} aria-label={t('Preview :name', { name: starter.name })} className="relative block h-80 w-full shrink-0 overflow-hidden border-b bg-muted/40 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50">
                                {/* The email at its real width, shown at half size; the frame cannot be clicked into. */}
                                <iframe
                                    key={showing}
                                    title={starter.name}
                                    src={previewUrl(starter.key, showing)}
                                    sandbox=""
                                    loading="lazy"
                                    tabIndex={-1}
                                    className="pointer-events-none absolute top-0 left-1/2 h-[640px] w-[640px] origin-top -translate-x-1/2 scale-50 bg-white transition-transform duration-500 group-hover:scale-[0.53]"
                                />
                                <span className="absolute right-3 bottom-3 flex items-center gap-1 rounded-full bg-background/90 px-2.5 py-1 text-xs font-medium opacity-0 shadow-sm backdrop-blur transition-opacity group-hover:opacity-100">
                                    <Eye className="size-3.5" />
                                    {t('Preview')}
                                </span>
                            </button>
                            <div className="flex flex-1 flex-col gap-3 p-4">
                                <div className="flex flex-1 items-start justify-between gap-3">
                                    <div>
                                        <p className="flex items-center gap-2 font-medium">
                                            {starter.name}
                                            {starter.design.mode === 'dark' && (
                                                <Badge variant="secondary" className="gap-1">
                                                    <Moon className="size-3" />
                                                    {t('Dark')}
                                                </Badge>
                                            )}
                                        </p>
                                        <p className="text-sm text-muted-foreground">{starter.description}</p>
                                    </div>
                                    <div className="flex shrink-0 -space-x-1.5 pt-1" aria-hidden>
                                        {[colours.primary, colours.secondary, starter.design.mode === 'dark' ? starter.design.dark.surface : colours.surface].map((colour, index) => (
                                            <span key={index} className={cn('size-5 rounded-full border-2 border-card shadow-sm')} style={{ backgroundColor: colour }} />
                                        ))}
                                    </div>
                                </div>
                                <div className="flex gap-2">
                                    <Button type="button" className="flex-1" onClick={() => setCustomising(starter)}>
                                        <Sparkles className="size-4" />
                                        {t('Use this template')}
                                    </Button>
                                    <Button type="button" variant="outline" onClick={() => setViewing(starter)}>
                                        {t('Preview')}
                                    </Button>
                                </div>
                            </div>
                        </li>
                    );
                })}
            </ul>
            {viewing && <EmailPreviewDialog open onOpenChange={(open) => !open && setViewing(null)} src={previewUrl(viewing.key, showing)} title={viewing.name} />}
            {customising && <Customise key={customising.key} starter={customising} options={options} onClose={() => setCustomising(null)} />}
        </Page>
    );
}
