import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Palette } from 'lucide-react';
import { useState } from 'react';
import { EmailPreviewDialog } from '@/components/email-preview';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

interface Starter {
    key: string;
    name: string;
    description: string;
}

export default function TemplateStarters({ starters, canEditBrand }: { starters: Starter[]; canEditBrand: boolean }) {
    const [viewing, setViewing] = useState<Starter | null>(null);
    const [adding, setAdding] = useState<string | null>(null);

    return (
        <Page
            title={t('Start from a template')}
            description={t('Six templates drawn with your brand kit, built to look right in Gmail, Outlook and Apple Mail. Once added, a template is yours to change.')}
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
                                <Button type="button" className="flex-1" disabled={adding !== null} onClick={() => router.post(`/templates/starters/${starter.key}`, {}, { onStart: () => setAdding(starter.key), onFinish: () => setAdding(null) })}>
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
        </Page>
    );
}
