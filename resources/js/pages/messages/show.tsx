import { Link, router } from '@inertiajs/react';
import { ArrowLeft, CircleStop, Copy, Eye, History, Pause, Pencil, Play } from 'lucide-react';
import { useState } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow, SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { EmailPreviewDialog } from '@/components/email-preview';
import { Audience, type MessageRow } from '@/components/messages-table';
import { Page } from '@/components/page';
import { MessageStatus, ToneBadge } from '@/components/status-badge';
import { VersionHistory } from '@/components/version-history';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import type { Paginated } from '@/types';

interface Stats {
    recipients: number;
    sent: number;
    failed: number;
    pending: number;
    unique_opens: number;
    total_opens: number;
    unique_clicks: number;
    total_clicks: number;
    bounces: number;
    unsubscribes: number;
}

interface SendRow {
    id: string;
    subscriber_id: string;
    email: string | null;
    name: string | null;
    sent_at: string | null;
    failed_at: string | null;
    error: string | null;
    opens: number;
    clicks: number;
}

function Step({ label, value, of, detail }: { label: string; value: number; of: number; detail?: string }) {
    const viewer = useViewer();
    const percent = of > 0 ? (value / of) * 100 : 0;

    return (
        <div className="grid gap-2">
            <div className="flex items-baseline justify-between gap-4">
                <span className="text-sm text-muted-foreground">{label}</span>
                <span className="text-sm tabular-nums">
                    <span className="text-lg font-semibold">{viewer.number(value)}</span>
                    {of > 0 && <span className="ml-2 text-muted-foreground">{new Intl.NumberFormat(viewer.locale, { maximumFractionDigits: 1 }).format(percent)}%</span>}
                </span>
            </div>
            <Progress value={percent} />
            {detail && <p className="text-xs text-muted-foreground">{detail}</p>}
        </div>
    );
}

export default function MessageShow({
    message,
    stats,
    links,
    sends,
    filters,
}: {
    message: MessageRow & { template: string | null; created_at: string | null };
    stats: Stats;
    links: Array<{ url: string; clicks: number }>;
    sends: Paginated<SendRow>;
    filters: { search: string };
}) {
    const viewer = useViewer();
    const [preview, setPreview] = useState(false);
    const [history, setHistory] = useState(false);
    const [stopping, setStopping] = useState(false);

    return (
        <Page
            title={message.subject}
            description={
                <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <MessageStatus status={message.status} />
                    {message.campaign && (
                        <Link href={`/campaigns/${message.campaign.id}`} className="hover:underline">
                            {message.campaign.name}
                        </Link>
                    )}
                    {message.sent_at && (
                        <span>
                            {t('Sent')} <DateTime value={message.sent_at} />
                        </span>
                    )}
                    {message.cancelled_at && <ToneBadge tone="warning">{t('Stopped before the end')}</ToneBadge>}
                    {message.status === 'paused' && message.paused_at && (
                        <span>
                            {t('Paused')} <DateTime value={message.paused_at} />
                        </span>
                    )}
                    {!message.sent_at && message.scheduled_at && (
                        <span>
                            {t('Scheduled')} <DateTime value={message.scheduled_at} />
                        </span>
                    )}
                </span>
            }
            actions={
                <>
                    <Button variant="outline" asChild>
                        <Link href="/messages">
                            <ArrowLeft className="size-4" />
                            {t('Messages')}
                        </Link>
                    </Button>
                    {message.can.control && message.status === 'sending' && (
                        <Button variant="outline" onClick={() => router.post(`/messages/${message.id}/pause`, {}, { preserveScroll: true })}>
                            <Pause className="size-4" />
                            {t('Pause')}
                        </Button>
                    )}
                    {message.can.control && message.status === 'paused' && (
                        <Button onClick={() => router.post(`/messages/${message.id}/resume`, {}, { preserveScroll: true })}>
                            <Play className="size-4" />
                            {t('Resume')}
                        </Button>
                    )}
                    {message.can.control && (
                        <Button variant="outline" className="text-destructive" onClick={() => setStopping(true)}>
                            <CircleStop className="size-4" />
                            {t('Stop')}
                        </Button>
                    )}
                    <Button variant="outline" onClick={() => setPreview(true)}>
                        <Eye className="size-4" />
                        {t('Preview')}
                    </Button>
                    {viewer.can('messages.update') && (
                        <Button variant="outline" onClick={() => setHistory(true)}>
                            <History className="size-4" />
                            {t('History')}
                        </Button>
                    )}
                    {viewer.can('messages.create') && (
                        <Button variant="outline" onClick={() => router.post(`/messages/${message.id}/duplicate`)}>
                            <Copy className="size-4" />
                            {t('Duplicate')}
                        </Button>
                    )}
                    {message.can.update && (
                        <Button asChild>
                            <Link href={`/messages/${message.id}/edit`}>
                                <Pencil className="size-4" />
                                {t('Edit')}
                            </Link>
                        </Button>
                    )}
                </>
            }
        >
            <div className="grid gap-4 lg:grid-cols-3">
                <Card className="lg:col-span-2">
                    <CardHeader>
                        <CardTitle>{t('Delivery and engagement')}</CardTitle>
                        <CardDescription>{t('Opens are counted when images load: mail privacy features inflate them. Clicks are the more reliable signal.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-5 sm:grid-cols-2">
                        <Step label={t('Sent')} value={stats.sent} of={stats.recipients} detail={stats.pending > 0 ? t(':count still queued', { count: viewer.number(stats.pending) }) : undefined} />
                        <Step label={t('Opened')} value={stats.unique_opens} of={stats.sent} detail={t(':count opens in total', { count: viewer.number(stats.total_opens) })} />
                        <Step label={t('Clicked')} value={stats.unique_clicks} of={stats.sent} detail={t(':count clicks in total', { count: viewer.number(stats.total_clicks) })} />
                        <Step label={t('Failed')} value={stats.failed} of={stats.recipients} />
                        <Step label={t('Bounces')} value={stats.bounces} of={stats.sent} />
                        <Step label={t('Unsubscribed')} value={stats.unsubscribes} of={stats.sent} />
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Details')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid gap-3 text-sm">
                            <div className="grid gap-1.5">
                                <dt className="text-muted-foreground">{t('Audience')}</dt>
                                <dd>
                                    <Audience audience={message.audience} excluded={message.excluded} />
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Template')}</dt>
                                <dd>{message.template ?? '—'}</dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Created')}</dt>
                                <dd>
                                    <DateTime value={message.created_at} />
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Recipients')}</dt>
                                <dd className="tabular-nums">{viewer.number(stats.recipients)}</dd>
                            </div>
                        </dl>
                    </CardContent>
                </Card>
            </div>

            {links.length > 0 && (
                <Card className="overflow-hidden">
                    <CardHeader>
                        <CardTitle>{t('Links clicked')}</CardTitle>
                    </CardHeader>
                    <Table>
                        <TableBody>
                            {links.map((link) => (
                                <TableRow key={link.url}>
                                    <TableCell className="max-w-0 truncate font-mono text-xs">{link.url}</TableCell>
                                    <TableCell className="w-24 text-right tabular-nums">{viewer.number(Number(link.clicks))}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
            )}

            <div className="grid gap-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-lg font-semibold">{t('Recipients')}</h2>
                    <Toolbar>
                        <SearchInput value={filters.search} placeholder={t('Search by email or name…')} />
                    </Toolbar>
                </div>
                <Card className="overflow-hidden py-0">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Email')}</TableHead>
                                <TableHead>{t('Sent')}</TableHead>
                                <TableHead className="text-right">{t('Opens')}</TableHead>
                                <TableHead className="text-right">{t('Clicks')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {sends.data.length === 0 && <EmptyRow colSpan={4} title={filters.search ? t('Nothing found.') : t('This message has not been sent to anyone yet.')} />}
                            {sends.data.map((send) => (
                                <TableRow key={send.id}>
                                    <TableCell>
                                        {viewer.can('subscribers.view') ? (
                                            <Link href={`/subscribers/${send.subscriber_id}`} className="font-medium hover:underline">
                                                {send.email}
                                            </Link>
                                        ) : (
                                            <span className="font-medium">{send.email}</span>
                                        )}
                                        {send.name && <p className="text-xs text-muted-foreground">{send.name}</p>}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {send.failed_at ? (
                                            <span title={send.error ?? undefined}>
                                                <ToneBadge tone="danger">{t('failed')}</ToneBadge>
                                            </span>
                                        ) : send.sent_at ? (
                                            <DateTime value={send.sent_at} />
                                        ) : (
                                            <ToneBadge tone="warning">{t('queued')}</ToneBadge>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">{send.opens}</TableCell>
                                    <TableCell className="text-right tabular-nums">{send.clicks}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
                <TablePagination page={sends} />
            </div>

            <Confirm
                open={stopping}
                onOpenChange={setStopping}
                title={t('Stop sending')}
                description={t('Who has not received the message yet never will: :count emails are still to go. This cannot be undone.', { count: stats.pending })}
                confirmLabel={t('Stop')}
                destructive
                onConfirm={() => router.post(`/messages/${message.id}/cancel`)}
            />
            <EmailPreviewDialog src={`/messages/${message.id}/preview`} open={preview} onOpenChange={setPreview} title={message.subject} />
            {viewer.can('messages.update') && <VersionHistory basePath={`/messages/${message.id}/versions`} open={history} onOpenChange={setHistory} canDuplicate={viewer.can('messages.create')} />}
        </Page>
    );
}
