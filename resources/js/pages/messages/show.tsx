import { Link, router } from '@inertiajs/react';
import { ArrowLeft, CircleStop, Copy, Eye, History, Pause, Pencil, Play, Share2 } from 'lucide-react';
import { useState } from 'react';
import { CartesianGrid, Line, LineChart, XAxis, YAxis } from 'recharts';
import { Confirm } from '@/components/confirm';
import { applyFilters, EmptyRow, SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { EmailPreviewDialog } from '@/components/email-preview';
import { Audience, type MessageRow } from '@/components/messages-table';
import { Page } from '@/components/page';
import { BarList, DownloadMenu, Kpi, ShareDialog, useFormats, type Share } from '@/components/report-parts';
import { MessageStatus, ToneBadge } from '@/components/status-badge';
import { VersionHistory } from '@/components/version-history';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import type { Paginated } from '@/types';

interface Summary {
    recipients: number;
    sent: number;
    failed: number;
    pending: number;
    delivered: number;
    delivery_reported: boolean;
    unique_opens: number;
    total_opens: number;
    machine_opens: number;
    unique_clicks: number;
    total_clicks: number;
    bounces: number;
    hard_bounces: number;
    soft_bounces: number;
    complaints: number;
    unsubscribes: number;
    open_rate: number | null;
    click_rate: number | null;
    click_to_open_rate: number | null;
    bounce_rate: number | null;
    unsubscribe_rate: number | null;
}

interface Report {
    message: { sender: string; preheader: string | null; started_at: string | null };
    summary: Summary;
    funnel: Array<{ key: string; value: number }>;
    timeline: Array<{ hour: number; opens: number; clicks: number }>;
    links: Array<{ url: string; unique: number; total: number }>;
    clients: Array<{ name: string | null; count: number }>;
    devices: Array<{ name: string | null; count: number }>;
    domains: Array<{ domain: string; sent: number; opened: number; clicked: number; bounced: number }>;
    unsubscribe_reasons: Array<{ reason: string | null; count: number }>;
}

interface Variant {
    key: string;
    subject: string;
    sent: number;
    opened: number;
    clicked: number;
    rate: number | null;
    winner: boolean;
    leading: boolean;
}

interface Test {
    metric: string;
    hours: number;
    sample_percent: number;
    automatic: boolean;
    winner: string | null;
    started_at: string | null;
    decided_at: string | null;
    decided_by?: string;
}

interface SendRow {
    id: string;
    subscriber_id: string | null;
    email: string | null;
    name: string | null;
    sent_at: string | null;
    delivered_at: string | null;
    failed_at: string | null;
    error: string | null;
    bounce: string | null;
    complained: boolean;
    opens: number;
    clicks: number;
}

const steps: Record<string, string> = {
    sent: msg('Sent'),
    delivered: msg('Delivered'),
    opened: msg('People who opened'),
    clicked: msg('People who clicked'),
};

const devices: Record<string, string> = { desktop: msg('Computer'), mobile: msg('Phone'), tablet: msg('Tablet') };

const recipientFilters: Array<[string, string]> = [
    ['all', msg('Everyone')],
    ['opened', msg('Opened')],
    ['clicked', msg('Clicked')],
    ['not_opened', msg('Did not open')],
    ['bounced', msg('Bounced')],
    ['failed', msg('Not sent')],
];

function Facts({ rows }: { rows: Array<[string, string]> }) {
    return (
        <dl className="grid grid-cols-1 gap-3 text-sm wrap-anywhere">
            {rows.map(([label, value]) => (
                <div key={label} className="flex items-baseline justify-between gap-4">
                    <dt className="text-muted-foreground">{label}</dt>
                    <dd className="tabular-nums">{value}</dd>
                </div>
            ))}
        </dl>
    );
}

export default function MessageShow({
    message,
    report,
    sends,
    filters,
    shares,
    reasons,
    can,
    variants,
    test,
    providers,
}: {
    variants: Variant[];
    test: Test | null;
    providers: Array<{ name: string; sent: number }>;
    message: MessageRow & { template: string | null; created_at: string | null };
    report: Report;
    sends: Paginated<SendRow>;
    filters: { search: string; show: string };
    shares: Share[];
    reasons: Record<string, string>;
    can: { export: boolean };
}) {
    const viewer = useViewer();
    const { number, percent } = useFormats();
    const [preview, setPreview] = useState(false);
    const [history, setHistory] = useState(false);
    const [stopping, setStopping] = useState(false);
    const [sharing, setSharing] = useState(false);
    const { summary } = report;
    const out = ['sending', 'paused', 'sent'].includes(message.status);
    const busy = report.timeline.some((row) => row.opens > 0 || row.clicks > 0);

    const timeline = {
        opens: { label: t('Opens'), color: 'var(--chart-2)' },
        clicks: { label: t('Clicks'), color: 'var(--chart-3)' },
    } satisfies ChartConfig;

    const share = (part: number, whole: number) => (whole > 0 ? percent((part / whole) * 100) : '—');

    return (
        <Page
            title={message.subject}
            description={
                <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <MessageStatus status={message.status} />
                    {message.cancelled_at && <ToneBadge tone="warning">{t('Stopped before the end')}</ToneBadge>}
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
                    {message.can.update && (
                        <Button variant="outline" asChild>
                            <Link href={`/messages/${message.id}/edit`}>
                                <Pencil className="size-4" />
                                {t('Edit')}
                            </Link>
                        </Button>
                    )}
                    {viewer.can('messages.create') && (
                        <Button variant="outline" onClick={() => router.post(`/messages/${message.id}/duplicate`)}>
                            <Copy className="size-4" />
                            {t('Duplicate')}
                        </Button>
                    )}
                    {can.export && out && (
                        <>
                            <Button variant="outline" onClick={() => setSharing(true)}>
                                <Share2 className="size-4" />
                                {t('Share')}
                            </Button>
                            <DownloadMenu href={(format) => `/messages/${message.id}/report?format=${format}`} />
                        </>
                    )}
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <Kpi
                    label={t('Sent')}
                    value={number(summary.sent)}
                    detail={summary.pending > 0 ? t(':count still to send', { count: number(summary.pending) }) : t(':count recipients', { count: number(summary.recipients) })}
                />
                <Kpi label={t('Open rate')} value={percent(summary.open_rate)} detail={t(':count people', { count: number(summary.unique_opens) })} />
                <Kpi label={t('Click rate')} value={percent(summary.click_rate)} detail={t(':count people', { count: number(summary.unique_clicks) })} />
                <Kpi label={t('Bounce rate')} value={percent(summary.bounce_rate)} detail={t(':count bounces', { count: number(summary.bounces) })} />
            </div>

            <div className="grid items-start gap-6 lg:grid-cols-3">
                <Card className="lg:col-span-2">
                    <CardHeader>
                        <CardTitle>{t('From sent to clicked')}</CardTitle>
                        <CardDescription>
                            {summary.delivery_reported ? t('Each step as a share of the emails sent.') : t('Each step as a share of the emails sent. The mail provider does not report deliveries here: delivered is sent minus bounced.')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <BarList rows={report.funnel.map((step) => ({ label: t(steps[step.key]), value: step.value, note: `${number(step.value)} · ${share(step.value, summary.sent)}` }))} />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Details')}</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <dl className="grid grid-cols-1 gap-3 text-sm wrap-anywhere">
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">{t('From')}</dt>
                                <dd className="break-words">{report.message.sender}</dd>
                            </div>
                            {report.message.preheader && (
                                <div className="grid gap-1">
                                    <dt className="text-muted-foreground">{t('Preheader')}</dt>
                                    <dd>{report.message.preheader}</dd>
                                </div>
                            )}
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">{t('Audience')}</dt>
                                <dd>
                                    <Audience audience={message.audience} excluded={message.excluded} />
                                </dd>
                            </div>
                            {message.template && (
                                <div className="grid gap-1">
                                    <dt className="text-muted-foreground">{t('Template')}</dt>
                                    <dd>{message.template}</dd>
                                </div>
                            )}
                            <div className="grid gap-1">
                                <dt className="text-muted-foreground">{t('Created')}</dt>
                                <dd>
                                    <DateTime value={message.created_at} />
                                </dd>
                            </div>
                        </dl>
                    </CardContent>
                </Card>
            </div>

            {test && variants.length > 0 && (
                <Card className="overflow-hidden">
                    <CardHeader>
                        <CardTitle>{t('A/B test of the subject')}</CardTitle>
                        <CardDescription>
                            {test.decided_by === 'too_small'
                                ? t('The audience was too small for a test: subject A went to everyone.')
                                : test.winner
                                  ? t('Subject :variant won and went to the rest of the audience.', { variant: test.winner })
                                  : test.started_at
                                    ? test.automatic
                                        ? t(':percent% of the audience is testing; the subject with more :metric goes to the rest :hours hours after the start.', { percent: test.sample_percent, metric: test.metric === 'clicks' ? t('clicks') : t('opens'), hours: test.hours })
                                        : t(':percent% of the audience is testing; the rest waits until you pick the winner.', { percent: test.sample_percent })
                                    : t('The test starts when the message is sent.')}
                        </CardDescription>
                    </CardHeader>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="w-10" />
                                <TableHead>{t('Subject')}</TableHead>
                                <TableHead className="text-right">{t('Sent')}</TableHead>
                                <TableHead className="text-right">{t('Opened')}</TableHead>
                                <TableHead className="text-right">{t('Clicked')}</TableHead>
                                <TableHead className="w-44" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {variants.map((variant) => (
                                <TableRow key={variant.key}>
                                    <TableCell className="font-semibold">{variant.key}</TableCell>
                                    <TableCell className="max-w-md">
                                        <span className="break-words">{variant.subject}</span>
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">{number(variant.sent)}</TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {number(variant.opened)} <span className="text-muted-foreground">· {share(variant.opened, variant.sent)}</span>
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {number(variant.clicked)} <span className="text-muted-foreground">· {share(variant.clicked, variant.sent)}</span>
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {variant.winner ? (
                                            <ToneBadge tone="success">{t('winner')}</ToneBadge>
                                        ) : !test.winner && test.started_at && message.can.control ? (
                                            <Button variant="outline" size="sm" onClick={() => router.post(`/messages/${message.id}/ab-winner`, { variant: variant.key }, { preserveScroll: true })}>
                                                {t('Send this one to the rest')}
                                            </Button>
                                        ) : !test.winner && variant.leading && variant.rate !== null ? (
                                            <ToneBadge tone="info">{t('ahead')}</ToneBadge>
                                        ) : null}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
            )}

            <div className="grid items-start gap-6 lg:grid-cols-2">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Numbers')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Facts
                            rows={[
                                [t('People who opened'), number(summary.unique_opens)],
                                [t('Opens in total'), number(summary.total_opens)],
                                [t('Opens by machines (not counted)'), number(summary.machine_opens)],
                                [t('People who clicked'), number(summary.unique_clicks)],
                                [t('Clicks in total'), number(summary.total_clicks)],
                                [t('Clicks among those who opened'), percent(summary.click_to_open_rate)],
                            ]}
                        />
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Problems')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Facts
                            rows={[
                                [t('Permanent bounces'), number(summary.hard_bounces)],
                                [t('Temporary bounces'), number(summary.soft_bounces)],
                                [t('Spam complaints'), number(summary.complaints)],
                                [t('Unsubscribes'), `${number(summary.unsubscribes)} · ${percent(summary.unsubscribe_rate)}`],
                                [t('Not sent'), number(summary.failed)],
                                [t('Still to send'), number(summary.pending)],
                            ]}
                        />
                    </CardContent>
                </Card>
            </div>

            {busy && (
                <Card>
                    <CardHeader>
                        <CardTitle>{t('First 48 hours')}</CardTitle>
                        <CardDescription>{t('First opens and first clicks, hour by hour after the first email left.')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <ChartContainer config={timeline} className="aspect-auto h-64 w-full">
                            <LineChart data={report.timeline} accessibilityLayer margin={{ left: 4, right: 12, top: 8 }}>
                                <CartesianGrid vertical={false} />
                                <XAxis dataKey="hour" tickLine={false} axisLine={false} tickMargin={8} minTickGap={24} tickFormatter={(hour: number) => `${hour + 1}h`} />
                                <YAxis tickLine={false} axisLine={false} width={36} allowDecimals={false} />
                                <ChartTooltip content={<ChartTooltipContent labelFormatter={(_, payload) => t('Hour :hour', { hour: Number(payload?.[0]?.payload?.hour ?? 0) + 1 })} />} />
                                <ChartLegend content={<ChartLegendContent />} />
                                <Line dataKey="opens" type="linear" stroke="var(--color-opens)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} isAnimationActive={false} />
                                <Line dataKey="clicks" type="linear" stroke="var(--color-clicks)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} isAnimationActive={false} />
                            </LineChart>
                        </ChartContainer>
                    </CardContent>
                </Card>
            )}

            {report.links.length > 0 && (
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Links')}</CardTitle>
                        <CardDescription>{t('People who clicked each link, most clicked first.')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <BarList
                            colour="var(--chart-3)"
                            rows={report.links.slice(0, 15).map((link) => ({
                                label: link.url,
                                href: link.url,
                                value: link.unique,
                                note: `${number(link.unique)} · ${t(':count clicks', { count: number(link.total) })}`,
                            }))}
                        />
                    </CardContent>
                </Card>
            )}

            {(report.clients.length > 0 || report.devices.length > 0 || report.unsubscribe_reasons.length > 0) && (
                <div className="grid items-start gap-6 lg:grid-cols-3">
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Mail programs')}</CardTitle>
                            <CardDescription>{t('Where the message was opened.')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <BarList colour="var(--chart-2)" rows={report.clients.slice(0, 8).map((row) => ({ label: row.name ?? t('Not known'), value: row.count }))} />
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Devices')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <BarList colour="var(--chart-2)" rows={report.devices.map((row) => ({ label: row.name && devices[row.name] ? t(devices[row.name]) : t('Not known'), value: row.count }))} />
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Unsubscribe reasons')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <BarList
                                colour="var(--chart-5)"
                                rows={report.unsubscribe_reasons.map((row) => ({
                                    label: row.reason === null ? t('No reason given') : row.reason === 'complaint' ? t('Marked as spam') : row.reason === 'inactive' ? t('Inactive for too long') : (reasons[row.reason] ?? row.reason),
                                    value: row.count,
                                }))}
                                empty={t('Nobody unsubscribed from this message.')}
                            />
                        </CardContent>
                    </Card>
                </div>
            )}

            {providers.length > 0 && (
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Sent through')}</CardTitle>
                        <CardDescription>{t('The mail providers that carried this message. Only who manages the providers sees this.')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <BarList colour="var(--chart-1)" rows={providers.map((provider) => ({ label: provider.name, value: provider.sent }))} />
                    </CardContent>
                </Card>
            )}

            {report.domains.length > 0 && (
                <Card className="overflow-hidden">
                    <CardHeader>
                        <CardTitle>{t('Domains')}</CardTitle>
                        <CardDescription>{t('The mail providers people read at. A domain that bounces or opens far less than the others deserves a look.')}</CardDescription>
                    </CardHeader>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Domain')}</TableHead>
                                <TableHead className="text-right">{t('Sent')}</TableHead>
                                <TableHead className="text-right">{t('Opened')}</TableHead>
                                <TableHead className="text-right">{t('Clicked')}</TableHead>
                                <TableHead className="text-right">{t('Bounced')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {report.domains.map((domain) => (
                                <TableRow key={domain.domain || 'others'}>
                                    <TableCell className="font-medium">{domain.domain || t('Others')}</TableCell>
                                    <TableCell className="text-right tabular-nums">{number(domain.sent)}</TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {number(domain.opened)} <span className="text-muted-foreground">· {share(domain.opened, domain.sent)}</span>
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {number(domain.clicked)} <span className="text-muted-foreground">· {share(domain.clicked, domain.sent)}</span>
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {number(domain.bounced)} <span className="text-muted-foreground">· {share(domain.bounced, domain.sent)}</span>
                                    </TableCell>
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
                        <Tabs value={filters.show} onValueChange={(value) => applyFilters({ show: value === 'all' ? null : value })}>
                            <TabsList>
                                {recipientFilters.map(([value, label]) => (
                                    <TabsTrigger key={value} value={value}>
                                        {t(label)}
                                    </TabsTrigger>
                                ))}
                            </TabsList>
                        </Tabs>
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
                            {sends.data.length === 0 && (
                                <EmptyRow colSpan={4} title={filters.search || filters.show !== 'all' ? t('Nothing found.') : t('This message has not been sent to anyone yet.')} />
                            )}
                            {sends.data.map((send) => (
                                <TableRow key={send.id}>
                                    <TableCell>
                                        {viewer.can('subscribers.view') && send.subscriber_id ? (
                                            <Link href={`/subscribers/${send.subscriber_id}`} className="font-medium hover:underline">
                                                {send.email}
                                            </Link>
                                        ) : (
                                            <span className="font-medium">{send.email ?? '—'}</span>
                                        )}
                                        {send.name && <p className="text-xs text-muted-foreground">{send.name}</p>}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        <span className="flex flex-wrap items-center gap-2">
                                            {send.sent_at ? (
                                                <DateTime value={send.sent_at} />
                                            ) : send.failed_at ? (
                                                <span title={send.error ?? undefined}>
                                                    <ToneBadge tone="danger">{t('failed')}</ToneBadge>
                                                </span>
                                            ) : (
                                                <ToneBadge>{t('waiting')}</ToneBadge>
                                            )}
                                            {send.delivered_at && <ToneBadge tone="success">{t('delivered')}</ToneBadge>}
                                            {send.bounce && <ToneBadge tone="danger">{send.bounce === 'hard' ? t('bounced for good') : t('bounced for now')}</ToneBadge>}
                                            {send.complained && <ToneBadge tone="danger">{t('marked as spam')}</ToneBadge>}
                                        </span>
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
                description={t('Who has not received the message yet never will: :count emails are still to go. This cannot be undone.', { count: summary.pending })}
                confirmLabel={t('Stop')}
                destructive
                onConfirm={() => router.post(`/messages/${message.id}/cancel`)}
            />
            <EmailPreviewDialog src={`/messages/${message.id}/preview`} open={preview} onOpenChange={setPreview} title={message.subject} />
            {viewer.can('messages.update') && <VersionHistory basePath={`/messages/${message.id}/versions`} open={history} onOpenChange={setHistory} canDuplicate={viewer.can('messages.create')} />}
            {can.export && <ShareDialog open={sharing} onOpenChange={setSharing} shares={shares} payload={{ kind: 'message', message_id: message.id }} />}
        </Page>
    );
}
