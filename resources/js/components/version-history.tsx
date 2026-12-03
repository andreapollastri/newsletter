import { router } from '@inertiajs/react';
import { Copy, History, RotateCcw, Send } from 'lucide-react';
import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import { Confirm } from '@/components/confirm';
import { DateTime } from '@/components/date-time';
import { EmailFrame } from '@/components/email-preview';
import { ToneBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { diffLines, splitMarkup, withContext } from '@/lib/diff';
import { request } from '@/lib/http';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Content {
    name?: string;
    subject?: string;
    template?: string;
    segment?: string;
    tags?: string[];
    excluded_tags?: string[];
    html_content: string;
}

interface Version {
    number: number;
    name: string | null;
    author: string | null;
    saved_at: string | null;
    is_sent: boolean;
    restored_from: number | null;
    content: Content;
}

interface History {
    current: Content;
    versions: Version[];
    canRestore: boolean;
}

const fields: Array<{ key: Exclude<keyof Content, 'html_content'>; label: string }> = [
    { key: 'name', label: msg('Name') },
    { key: 'subject', label: msg('Subject') },
    { key: 'template', label: msg('Template') },
    { key: 'segment', label: msg('Segment') },
    { key: 'tags', label: msg('Recipients') },
    { key: 'excluded_tags', label: msg('Excluded') },
];

const show = (value: string | string[] | undefined): string => (Array.isArray(value) ? value.join(', ') : (value ?? '')) || '—';

function Changes({ version, current }: { version: Content; current: Content }) {
    const changedFields = fields.filter(({ key }) => key in version && show(version[key]) !== show(current[key]));
    const lines = useMemo(() => withContext(diffLines(splitMarkup(version.html_content), splitMarkup(current.html_content))), [version.html_content, current.html_content]);

    if (changedFields.length === 0 && lines.length === 0) {
        return <p className="p-6 text-sm text-muted-foreground">{t('This version is the same as the current content.')}</p>;
    }

    return (
        <div className="grid content-start gap-5 overflow-y-auto p-4 text-sm">
            {changedFields.length > 0 && (
                <div className="overflow-hidden rounded-md border">
                    <table className="w-full text-xs">
                        <thead className="bg-muted/50 text-left text-muted-foreground">
                            <tr>
                                <th className="px-3 py-2 font-medium">{t('Field')}</th>
                                <th className="px-3 py-2 font-medium">{t('This version')}</th>
                                <th className="px-3 py-2 font-medium">{t('Now')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {changedFields.map(({ key, label }) => (
                                <tr key={key}>
                                    <td className="px-3 py-2 font-medium">{t(label)}</td>
                                    <td className="px-3 py-2 break-words">{show(version[key])}</td>
                                    <td className="px-3 py-2 break-words text-muted-foreground">{show(current[key])}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {lines.length > 0 && (
                <div className="grid gap-2">
                    <p className="text-xs text-muted-foreground">
                        <span className="rounded bg-destructive/10 px-1.5 py-0.5 text-destructive">−</span> {t('only in this version')}
                        <span className="ml-3 rounded bg-success/10 px-1.5 py-0.5 text-success">+</span> {t('only in the current content')}
                    </p>
                    <pre className="overflow-x-auto rounded-md border bg-muted/30 py-2 font-mono text-[11px] leading-5">
                        {lines.map((line, index) =>
                            line === null ? (
                                <div key={index} className="px-3 text-muted-foreground select-none">
                                    ⋯
                                </div>
                            ) : (
                                <div key={index} className={cn('px-3 whitespace-pre-wrap', line.kind === 'removed' && 'bg-destructive/10 text-destructive', line.kind === 'added' && 'bg-success/10 text-success')}>
                                    {{ same: ' ', added: '+', removed: '−' }[line.kind]} {line.text}
                                </div>
                            ),
                        )}
                    </pre>
                </div>
            )}
        </div>
    );
}

/**
 * The saved versions of a draft message or of a template: look at one, see what changed since,
 * name it, bring it back. Restoring never overwrites: it adds a version.
 */
export function VersionHistory({ basePath, open, onOpenChange, canDuplicate = false }: { basePath: string; open: boolean; onOpenChange: (open: boolean) => void; canDuplicate?: boolean }) {
    const [history, setHistory] = useState<History | null>(null);
    const [selected, setSelected] = useState<number | null>(null);
    const [view, setView] = useState('preview');
    const [name, setName] = useState('');
    const [restoring, setRestoring] = useState(false);

    useEffect(() => {
        if (!open) {
            return;
        }
        let cancelled = false;
        setHistory(null);
        request<History>(basePath)
            .then((data) => {
                if (!cancelled) {
                    setHistory(data);
                    setSelected(data.versions[0]?.number ?? null);
                }
            })
            .catch((error: Error) => toast.error(error.message || t('Something went wrong.')));

        return () => {
            cancelled = true;
        };
    }, [open, basePath]);

    const version = history?.versions.find((candidate) => candidate.number === selected) ?? null;
    const newest = history?.versions[0]?.number;

    useEffect(() => setName(version?.name ?? ''), [version?.number, version?.name]);

    const saveName = (event: FormEvent) => {
        event.preventDefault();
        if (!version || !history) {
            return;
        }
        request(`${basePath}/${version.number}`, { method: 'PUT', body: { name } })
            .then(() => {
                setHistory({ ...history, versions: history.versions.map((candidate) => (candidate.number === version.number ? { ...candidate, name: name.trim() || null } : candidate)) });
                toast.success(t('Version saved.'));
            })
            .catch((error: Error) => toast.error(error.message || t('Something went wrong.')));
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="flex w-full flex-col gap-0 sm:max-w-5xl">
                <SheetHeader className="border-b">
                    <SheetTitle className="flex items-center gap-2">
                        <History className="size-4" />
                        {t('Version history')}
                    </SheetTitle>
                    <SheetDescription>{t('Every save that changes the content is kept. Bringing a version back adds a new one: nothing is overwritten.')}</SheetDescription>
                </SheetHeader>

                <div className="grid min-h-0 flex-1 md:grid-cols-[18rem_1fr]">
                    <div className="max-h-48 overflow-y-auto border-b md:max-h-none md:border-r md:border-b-0">
                        {history === null && (
                            <div className="grid gap-2 p-3">
                                <Skeleton className="h-14" />
                                <Skeleton className="h-14" />
                                <Skeleton className="h-14" />
                            </div>
                        )}
                        {history?.versions.map((candidate) => (
                            <button
                                key={candidate.number}
                                type="button"
                                onClick={() => setSelected(candidate.number)}
                                className={cn('grid w-full gap-1 border-b px-4 py-3 text-left text-sm transition-colors hover:bg-muted/60', candidate.number === selected && 'bg-muted')}
                            >
                                <span className="flex flex-wrap items-center gap-1.5 font-medium">
                                    {candidate.name ?? t('Version :number', { number: candidate.number })}
                                    {candidate.number === newest && <ToneBadge tone="neutral">{t('latest')}</ToneBadge>}
                                    {candidate.is_sent && (
                                        <ToneBadge tone="success">
                                            <Send className="size-3" />
                                            {t('sent')}
                                        </ToneBadge>
                                    )}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {candidate.name && <>{t('Version :number', { number: candidate.number })} · </>}
                                    <DateTime value={candidate.saved_at} /> · {candidate.author ?? t('author not recorded')}
                                </span>
                                {candidate.restored_from && <span className="text-xs text-muted-foreground">{t('brought back from version :number', { number: candidate.restored_from })}</span>}
                            </button>
                        ))}
                    </div>

                    <div className="flex min-h-0 flex-col">
                        {version && history && (
                            <>
                                <div className="grid gap-3 border-b p-3">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <Tabs value={view} onValueChange={setView}>
                                            <TabsList>
                                                <TabsTrigger value="preview">{t('Preview')}</TabsTrigger>
                                                <TabsTrigger value="compare">{t('Side by side')}</TabsTrigger>
                                                <TabsTrigger value="changes">{t('Changes')}</TabsTrigger>
                                            </TabsList>
                                        </Tabs>
                                        <div className="flex flex-wrap items-center gap-2">
                                            {canDuplicate && (
                                                <Button type="button" variant="outline" size="sm" onClick={() => router.post(`${basePath}/${version.number}/duplicate`)}>
                                                    <Copy className="size-4" />
                                                    {t('New message from it')}
                                                </Button>
                                            )}
                                            <Button type="button" size="sm" disabled={!history.canRestore} title={history.canRestore ? undefined : t('Only a draft can be brought back to an earlier version.')} onClick={() => setRestoring(true)}>
                                                <RotateCcw className="size-4" />
                                                {t('Restore')}
                                            </Button>
                                        </div>
                                    </div>
                                    <form onSubmit={saveName} className="flex items-center gap-2">
                                        <Input aria-label={t('Name of the version')} placeholder={t('Give this version a name…')} maxLength={120} className="h-8 max-w-72" value={name} onChange={(event) => setName(event.target.value)} />
                                        <Button type="submit" variant="outline" size="sm" disabled={name.trim() === (version.name ?? '')}>
                                            {t('Save')}
                                        </Button>
                                    </form>
                                </div>

                                {view === 'preview' && (
                                    <div className="min-h-0 flex-1 bg-muted/40">
                                        <EmailFrame src={`${basePath}/${version.number}/preview`} />
                                    </div>
                                )}
                                {view === 'compare' && (
                                    <div className="grid min-h-0 flex-1 grid-cols-2 divide-x bg-muted/40">
                                        <div className="flex min-h-0 flex-col">
                                            <p className="border-b bg-background px-3 py-1.5 text-xs font-medium">{version.name ?? t('Version :number', { number: version.number })}</p>
                                            <EmailFrame src={`${basePath}/${version.number}/preview`} />
                                        </div>
                                        <div className="flex min-h-0 flex-col">
                                            <p className="border-b bg-background px-3 py-1.5 text-xs font-medium">{t('Latest saved')}</p>
                                            {newest !== undefined && <EmailFrame src={`${basePath}/${newest}/preview`} />}
                                        </div>
                                    </div>
                                )}
                                {view === 'changes' && <Changes version={version.content} current={history.current} />}
                            </>
                        )}
                    </div>
                </div>

                <Confirm
                    open={restoring}
                    onOpenChange={setRestoring}
                    title={t('Bring back version :number?', { number: version?.number })}
                    description={t('The content goes back to this version. What is there now stays in the history.')}
                    confirmLabel={t('Restore')}
                    onConfirm={() =>
                        version &&
                        router.post(
                            `${basePath}/${version.number}/restore`,
                            {},
                            {
                                // The editors keep what was typed: a full load shows the restored content.
                                onSuccess: () => window.location.reload(),
                            },
                        )
                    }
                />
            </SheetContent>
        </Sheet>
    );
}
