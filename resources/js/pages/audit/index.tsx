import { Download } from 'lucide-react';
import { useState } from 'react';
import { applyFilters, EmptyRow, SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { ToneBadge, type Tone } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import type { Paginated } from '@/types';

interface Entry {
    id: number;
    log: string | null;
    event: string | null;
    actor: string | null;
    subject: string | null;
    subject_type: string | null;
    ip: string | null;
    user_agent: string | null;
    changes: { attributes?: Record<string, unknown>; old?: Record<string, unknown> } | null;
    properties: Record<string, unknown> | null;
    at: string | null;
}

interface Filters {
    search: string;
    event: string | null;
    log: string | null;
    user: number | null;
    ip: string | null;
    from: string | null;
    to: string | null;
}

const logs: Array<[string, string]> = [
    ['users', msg('Users')],
    ['subscribers', msg('Subscribers')],
    ['tags', msg('Tags')],
    ['templates', msg('Templates')],
    ['campaigns', msg('Campaigns')],
    ['messages', msg('Messages')],
];

function tone(event: string | null): Tone {
    if (!event) {
        return 'neutral';
    }
    if (/failed|lockout|deleted|suspended|revoked|removed|disabled/.test(event)) {
        return 'danger';
    }
    if (/created|login|enabled|added|invited|accepted|resumed/.test(event)) {
        return 'success';
    }
    if (/sent|exported|imported|requested/.test(event)) {
        return 'info';
    }

    return 'neutral';
}

function show(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

export default function AuditIndex({ entries, filters, people, events, canExport }: { entries: Paginated<Entry>; filters: Filters; people: Array<{ id: number; name: string; email: string }>; events: string[]; canExport: boolean }) {
    const viewer = useViewer();
    const [open, setOpen] = useState<Entry | null>(null);
    const changed = open?.changes?.attributes ? Object.keys(open.changes.attributes) : [];

    return (
        <Page
            title={t('Audit log')}
            description={t('Who signed in and who did what. Times are shown in :zone.', { zone: viewer.zoneName })}
            actions={
                canExport && (
                    <Button variant="outline" asChild>
                        <a href={`/audit-log/export${window.location.search}`}>
                            <Download className="size-4" />
                            {t('Export CSV')}
                        </a>
                    </Button>
                )
            }
        >
            <Toolbar>
                <SearchInput value={filters.search} />
                <Select value={filters.log ?? 'all'} onValueChange={(value) => applyFilters({ log: value === 'all' ? null : value })}>
                    <SelectTrigger className="w-40" aria-label={t('Kind')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('Everything')}</SelectItem>
                        <SelectItem value="access">{t('Access')}</SelectItem>
                        <SelectItem value="actions">{t('Actions')}</SelectItem>
                        {logs.map(([log, label]) => (
                            <SelectItem key={log} value={log}>
                                {t(label)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <Select value={filters.event ?? 'all'} onValueChange={(value) => applyFilters({ event: value === 'all' ? null : value })}>
                    <SelectTrigger className="w-52" aria-label={t('Event')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('All events')}</SelectItem>
                        {events.map((event) => (
                            <SelectItem key={event} value={event}>
                                {event}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <Select value={filters.user ? String(filters.user) : 'all'} onValueChange={(value) => applyFilters({ user: value === 'all' ? null : value })}>
                    <SelectTrigger className="w-48" aria-label={t('Person')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('Everyone')}</SelectItem>
                        {people.map((person) => (
                            <SelectItem key={person.id} value={String(person.id)}>
                                {person.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <Input type="date" className="w-40" value={filters.from ?? ''} onChange={(event) => applyFilters({ from: event.target.value })} aria-label={t('From')} />
                <Input type="date" className="w-40" value={filters.to ?? ''} onChange={(event) => applyFilters({ to: event.target.value })} aria-label={t('To')} />
            </Toolbar>

            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('When')}</TableHead>
                            <TableHead>{t('Event')}</TableHead>
                            <TableHead>{t('Person')}</TableHead>
                            <TableHead className="hidden md:table-cell">{t('On')}</TableHead>
                            <TableHead className="hidden lg:table-cell">{t('IP address')}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {entries.data.length === 0 && <EmptyRow colSpan={5} title={t('Nothing recorded for these filters.')} />}
                        {entries.data.map((entry) => (
                            <TableRow key={entry.id} className="cursor-pointer" onClick={() => setOpen(entry)}>
                                <TableCell className="whitespace-nowrap text-muted-foreground">
                                    <DateTime value={entry.at} />
                                </TableCell>
                                <TableCell>
                                    <ToneBadge tone={tone(entry.event)} className="font-mono text-[11px]">
                                        {entry.event}
                                    </ToneBadge>
                                </TableCell>
                                <TableCell>{entry.actor ?? <span className="text-muted-foreground">{t('nobody signed in')}</span>}</TableCell>
                                <TableCell className="hidden max-w-xs truncate md:table-cell">
                                    {entry.subject ? (
                                        <>
                                            {entry.subject_type && <span className="mr-1.5 text-xs text-muted-foreground">{entry.subject_type}</span>}
                                            {entry.subject}
                                        </>
                                    ) : (
                                        <span className="text-muted-foreground">—</span>
                                    )}
                                </TableCell>
                                <TableCell className="hidden font-mono text-xs text-muted-foreground lg:table-cell">{entry.ip ?? '—'}</TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>
            <TablePagination page={entries} />

            <Sheet open={open !== null} onOpenChange={(value) => !value && setOpen(null)}>
                <SheetContent className="w-full overflow-y-auto sm:max-w-lg">
                    {open && (
                        <>
                            <SheetHeader>
                                <SheetTitle className="font-mono text-base">{open.event}</SheetTitle>
                                <SheetDescription>
                                    <DateTime value={open.at} /> · {open.actor ?? t('nobody signed in')}
                                </SheetDescription>
                            </SheetHeader>
                            <div className="grid gap-6 px-4 pb-6 text-sm">
                                <dl className="grid grid-cols-[7rem_1fr] gap-x-3 gap-y-2">
                                    <dt className="text-muted-foreground">{t('On')}</dt>
                                    <dd className="break-words">{open.subject ? `${open.subject_type ?? ''} ${open.subject}`.trim() : '—'}</dd>
                                    <dt className="text-muted-foreground">{t('IP address')}</dt>
                                    <dd className="font-mono text-xs">{open.ip ?? '—'}</dd>
                                    <dt className="text-muted-foreground">{t('Browser')}</dt>
                                    <dd className="text-xs break-words">{open.user_agent ?? '—'}</dd>
                                </dl>
                                {changed.length > 0 && (
                                    <div className="grid gap-2">
                                        <h3 className="font-medium">{t('What changed')}</h3>
                                        <div className="overflow-hidden rounded-md border">
                                            <table className="w-full text-xs">
                                                <thead className="bg-muted/50 text-left text-muted-foreground">
                                                    <tr>
                                                        <th className="px-3 py-2 font-medium">{t('Field')}</th>
                                                        <th className="px-3 py-2 font-medium">{t('Before')}</th>
                                                        <th className="px-3 py-2 font-medium">{t('After')}</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y">
                                                    {changed.map((field) => (
                                                        <tr key={field}>
                                                            <td className="px-3 py-2 font-mono">{field}</td>
                                                            <td className="px-3 py-2 break-all text-muted-foreground">{show(open.changes?.old?.[field])}</td>
                                                            <td className="px-3 py-2 break-all">{show(open.changes?.attributes?.[field])}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                )}
                                {open.properties && Object.keys(open.properties).length > 0 && (
                                    <div className="grid gap-2">
                                        <h3 className="font-medium">{t('Details')}</h3>
                                        <pre className="overflow-x-auto rounded-md border bg-muted/40 p-3 text-xs">{JSON.stringify(open.properties, null, 2)}</pre>
                                    </div>
                                )}
                            </div>
                        </>
                    )}
                </SheetContent>
            </Sheet>
        </Page>
    );
}
