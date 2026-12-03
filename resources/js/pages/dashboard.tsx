import { Link } from '@inertiajs/react';
import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import { applyFilters } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import type { Option } from '@/types';

interface Stats {
    new_subscribers: number;
    total_subscribers: number;
    unsubscribes: number;
    emails_sent: number;
    messages_sent: number;
    unique_opens: number;
    unique_clicks: number;
    sends_with_links: number;
    open_rate: number | null;
    click_rate: number | null;
    bounces: number;
}

interface Props {
    filters: { period: string; campaign: string | null };
    campaigns: Option[];
    stats: Stats;
    chart: Array<{ bucket: string; sends: number; opens: number }>;
    latest: Array<{ id: string; subject: string; campaign: string | null; sent_at: string | null; sent: number; opened: number; clicked: number }>;
    zone: string;
}

const periods: Array<[string, string]> = [
    ['24h', msg('Last 24 hours')],
    ['7d', msg('Last 7 days')],
    ['1m', msg('Last month')],
    ['6m', msg('Last 6 months')],
    ['1y', msg('Last year')],
];

function Stat({ label, value, detail }: { label: string; value: string; detail?: string }) {
    return (
        <Card className="gap-2 py-5">
            <CardHeader className="px-5">
                <CardDescription>{label}</CardDescription>
                <CardTitle className="text-3xl font-semibold tabular-nums">{value}</CardTitle>
            </CardHeader>
            {detail && <CardContent className="px-5 text-xs text-muted-foreground">{detail}</CardContent>}
        </Card>
    );
}

export default function Dashboard({ filters, campaigns, stats, chart, latest, zone }: Props) {
    const viewer = useViewer();
    const hourly = filters.period === '24h';
    const rate = (value: number | null) => (value === null ? '—' : `${new Intl.NumberFormat(viewer.locale, { maximumFractionDigits: 1 }).format(value)}%`);

    const config = {
        sends: { label: t('Emails sent'), color: 'var(--chart-1)' },
        opens: { label: t('Opens'), color: 'var(--chart-2)' },
    } satisfies ChartConfig;

    const tick = (bucket: string) =>
        hourly
            ? new Intl.DateTimeFormat(viewer.locale, { hour: '2-digit', minute: '2-digit', timeZone: viewer.zone }).format(new Date(bucket))
            : new Intl.DateTimeFormat(viewer.locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${bucket}T00:00:00Z`));

    return (
        <Page
            title={t('Dashboard')}
            description={t('How your newsletters are doing.')}
            actions={
                <>
                    <Select value={filters.campaign ?? 'all'} onValueChange={(value) => applyFilters({ campaign: value === 'all' ? null : value })}>
                        <SelectTrigger className="w-52" aria-label={t('Campaign')}>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">{t('All campaigns')}</SelectItem>
                            {campaigns.map((campaign) => (
                                <SelectItem key={campaign.id} value={campaign.id}>
                                    {campaign.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Tabs value={filters.period} onValueChange={(value) => applyFilters({ period: value })}>
                        <TabsList>
                            {periods.map(([value, label]) => (
                                <TabsTrigger key={value} value={value} title={t(label)}>
                                    {value}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </Tabs>
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <Stat label={t('New Subscribers')} value={viewer.number(stats.new_subscribers)} detail={t('Total subscribers: :count', { count: viewer.number(stats.total_subscribers) })} />
                <Stat label={t('Total Emails Sent')} value={viewer.number(stats.emails_sent)} detail={t('Total messages: :count', { count: viewer.number(stats.messages_sent) })} />
                <Stat label={t('Open Rate')} value={rate(stats.open_rate)} detail={`${t('Opens')}: ${viewer.number(stats.unique_opens)}`} />
                <Stat label={t('Click Rate')} value={rate(stats.click_rate)} detail={`${t('Clicks')}: ${viewer.number(stats.unique_clicks)} / ${t('Emails with links')}: ${viewer.number(stats.sends_with_links)}`} />
                <Stat label={t('Total Unsubscribes')} value={viewer.number(stats.unsubscribes)} />
                <Stat label={t('Bounces')} value={viewer.number(stats.bounces)} />
            </div>

            <Card>
                <CardHeader>
                    <CardTitle>{t('Sends')}</CardTitle>
                    <CardDescription>{hourly ? t('Per hour, in :zone', { zone: viewer.zoneName }) : t('Per day, in :zone', { zone: zone })}</CardDescription>
                </CardHeader>
                <CardContent>
                    <ChartContainer config={config} className="aspect-auto h-72 w-full">
                        <BarChart data={chart} accessibilityLayer>
                            <CartesianGrid vertical={false} />
                            <XAxis dataKey="bucket" tickLine={false} axisLine={false} tickMargin={8} minTickGap={24} tickFormatter={tick} />
                            <YAxis tickLine={false} axisLine={false} width={36} allowDecimals={false} />
                            <ChartTooltip content={<ChartTooltipContent labelFormatter={(value) => tick(String(value))} />} />
                            <ChartLegend content={<ChartLegendContent />} />
                            <Bar dataKey="sends" fill="var(--color-sends)" radius={3} />
                            <Bar dataKey="opens" fill="var(--color-opens)" radius={3} />
                        </BarChart>
                    </ChartContainer>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{t('Latest messages')}</CardTitle>
                </CardHeader>
                <CardContent className="grid gap-1">
                    {latest.length === 0 && <p className="py-6 text-center text-sm text-muted-foreground">{t('No message has been sent yet.')}</p>}
                    {latest.map((message) => (
                        <Link key={message.id} href={`/messages/${message.id}`} className="-mx-2 flex flex-wrap items-center justify-between gap-x-6 gap-y-1 rounded-md px-2 py-2.5 hover:bg-accent/60">
                            <div className="min-w-0">
                                <p className="truncate text-sm font-medium">{message.subject}</p>
                                <p className="text-xs text-muted-foreground">
                                    {message.campaign} · <DateTime value={message.sent_at} />
                                </p>
                            </div>
                            <div className="flex gap-6 text-right text-sm tabular-nums">
                                <span>
                                    {viewer.number(message.sent)} <span className="text-xs text-muted-foreground">{t('sent')}</span>
                                </span>
                                <span>
                                    {message.sent > 0 ? Math.round((message.opened / message.sent) * 100) : 0}% <span className="text-xs text-muted-foreground">{t('opened')}</span>
                                </span>
                                <span>
                                    {message.sent > 0 ? Math.round((message.clicked / message.sent) * 100) : 0}% <span className="text-xs text-muted-foreground">{t('clicked')}</span>
                                </span>
                            </div>
                        </Link>
                    ))}
                </CardContent>
            </Card>
        </Page>
    );
}
