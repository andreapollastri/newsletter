import { Link, router } from '@inertiajs/react';
import { Filter, MoreHorizontal, Plus, Send, Tag } from 'lucide-react';
import { useState } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';

interface SegmentRow {
    id: number;
    name: string;
    description: string | null;
    conditions: number;
    subscribers: number;
    confirmed: number;
    messages_count: number;
    updated_at: string | null;
}

// What a segment is, next to the thing people already know (tags), and where it is used.
const explained: Array<[typeof Tag, string, string]> = [
    [Tag, msg('A tag is a label you put on people'), msg('"Customer", "Events", "Italian list". Somebody puts it there — you, an import, the API, an automation — and it stays until somebody takes it off.')],
    [Filter, msg('A segment is a question asked when you send'), msg('"Confirmed this year, in Milan, who opened one of the last three messages". Nobody is added or removed: who matches at that moment receives the message.')],
    [Send, msg('You choose both in the message'), msg('Under Audience, the segment narrows the list first; tags then include and exclude within it. Without a segment, the message goes by tags alone.')],
];

export default function SegmentsIndex({ segments, canManage, canWrite, canSeeSubscribers }: { segments: SegmentRow[]; canManage: boolean; canWrite: boolean; canSeeSubscribers: boolean }) {
    const viewer = useViewer();
    const [deleting, setDeleting] = useState<SegmentRow | null>(null);

    return (
        <Page
            title={t('Segments')}
            description={t('Groups of subscribers described by rules instead of chosen one by one. Write the rules once, then pick the segment as the audience of a message.')}
            actions={
                canManage && (
                    <Button asChild>
                        <Link href="/segments/create">
                            <Plus className="size-4" />
                            {t('New segment')}
                        </Link>
                    </Button>
                )
            }
        >
            <ul className="grid gap-x-8 gap-y-5 rounded-xl border bg-card p-5 md:grid-cols-3">
                {explained.map(([Icon, title, body]) => (
                    <li key={title} className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                        <Icon className="mt-0.5 size-4 text-muted-foreground" aria-hidden />
                        <p className="text-sm font-medium">{t(title)}</p>
                        <p className="col-start-2 text-sm text-pretty text-muted-foreground">{t(body)}</p>
                    </li>
                ))}
            </ul>

            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Segment')}</TableHead>
                            <TableHead className="text-right">{t('Matching now')}</TableHead>
                            <TableHead className="hidden text-right md:table-cell">{t('Can receive')}</TableHead>
                            <TableHead className="hidden text-right lg:table-cell">{t('Messages')}</TableHead>
                            <TableHead className="hidden lg:table-cell">{t('Changed')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {segments.length === 0 && <EmptyRow colSpan={6} title={t('No segments yet')} description={t('For example: customers who opened something in the last 90 days, or everyone in a city.')} />}
                        {segments.map((segment) => (
                            <TableRow key={segment.id}>
                                <TableCell>
                                    {canManage ? (
                                        <Link href={`/segments/${segment.id}/edit`} className="font-medium hover:underline">
                                            {segment.name}
                                        </Link>
                                    ) : (
                                        <span className="font-medium">{segment.name}</span>
                                    )}
                                    <p className="max-w-md truncate text-xs text-muted-foreground">{segment.description || t(':count conditions', { count: segment.conditions })}</p>
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {canSeeSubscribers ? (
                                        <Link href={`/subscribers?segment=${segment.id}`} className="hover:underline">
                                            {viewer.number(segment.subscribers)}
                                        </Link>
                                    ) : (
                                        viewer.number(segment.subscribers)
                                    )}
                                </TableCell>
                                <TableCell className="hidden text-right tabular-nums md:table-cell">{viewer.number(segment.confirmed)}</TableCell>
                                <TableCell className="hidden text-right tabular-nums lg:table-cell">{viewer.number(segment.messages_count)}</TableCell>
                                <TableCell className="hidden text-muted-foreground lg:table-cell">
                                    <DateTime value={segment.updated_at} relative />
                                </TableCell>
                                <TableCell>
                                    {(canManage || canWrite || canSeeSubscribers) && (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button variant="ghost" size="icon" className="size-8" aria-label={t('Actions')}>
                                                    <MoreHorizontal className="size-4" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                {canWrite && (
                                                    <DropdownMenuItem asChild>
                                                        <Link href={`/messages/create?segment=${segment.id}`}>{t('Write a message for this segment')}</Link>
                                                    </DropdownMenuItem>
                                                )}
                                                {canSeeSubscribers && (
                                                    <DropdownMenuItem asChild>
                                                        <Link href={`/subscribers?segment=${segment.id}`}>{t('See who matches')}</Link>
                                                    </DropdownMenuItem>
                                                )}
                                                {canManage && (
                                                    <>
                                                        {(canWrite || canSeeSubscribers) && <DropdownMenuSeparator />}
                                                        <DropdownMenuItem asChild>
                                                            <Link href={`/segments/${segment.id}/edit`}>{t('Edit')}</Link>
                                                        </DropdownMenuItem>
                                                        <DropdownMenuItem variant="destructive" onClick={() => setDeleting(segment)}>
                                                            {t('Delete')}
                                                        </DropdownMenuItem>
                                                    </>
                                                )}
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>

            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete :name?', { name: deleting?.name })}
                description={t('Draft messages that use this segment go back to all subscribers, within their tags.')}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/segments/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
