import { Link, router, useForm } from '@inertiajs/react';
import { CalendarClock, Share2, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { CartesianGrid, Line, LineChart, XAxis, YAxis } from 'recharts';
import { applyFilters } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { BarList, DownloadMenu, Heatmap, Kpi, ShareDialog, useFormats, type Share } from '@/components/report-parts';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import type { Option } from '@/types';

interface KpiValue {
    value: number | null;
    previous: number | null;
}

interface Report {
    period: { days: number; from: string; to: string; zone: string; campaign: string | null };
    kpis: Record<'messages_sent' | 'emails_sent' | 'open_rate' | 'click_rate' | 'bounce_rate' | 'unsubscribe_rate' | 'new_subscribers' | 'unsubscribes', KpiValue>;
    series: Array<{ date: string; sent: number; opens: number; clicks: number }>;
    growth: Array<{ date: string; gained: number; lost: number; total: number }>;
    sources: Array<{ source: string; count: number }>;
    cohorts: Record<string, number>;
    heatmap: number[][];
    messages: Array<{ id: string; subject: string; campaign: string | null; sent_at: string | null; sent: number; open_rate: number | null; click_rate: number | null; bounces: number }>;
    campaigns: Array<{ id: string; name: string; messages_sent: number; emails_sent: number; open_rate: number | null; click_rate: number | null; bounce_rate: number | null; unsubscribe_rate: number | null }>;
}

interface Schedule {
    id: number;
    frequency: string;
    recipients: string[];
    locale: string;
    created_by: string | null;
    last_sent_at: string | null;
}

interface Props {
    report: Report;
    filters: { days: number; campaign: string | null };
    periods: number[];
    campaigns: Option[];
    labels: { cohorts: Record<string, string>; weekdays: string[] };
    shares: Share[];
    schedules: Schedule[];
    can: { export: boolean };
}

const sources: Record<string, string> = {
    form: msg('Public form'),
    admin: msg('Added by the organisation'),
    import: msg('Import'),
    api: msg('API'),
    legacy: msg('Before version 3'),
};

const languages: Record<string, string> = { it: 'Italiano', en: 'English', fr: 'Français', de: 'Deutsch', es: 'Español', pt: 'Português' };

function ScheduleDialog({ open, onOpenChange, schedules }: { open: boolean; onOpenChange: (open: boolean) => void; schedules: Schedule[] }) {
    const viewer = useViewer();
    const form = useForm({ frequency: 'weekly', recipients: viewer.user?.email ?? '', locale: viewer.locale });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, recipients: data.recipients.split(/[\s,;]+/).filter(Boolean) }));
        form.post('/reports/schedules', { preserveScroll: true, onSuccess: () => form.reset('recipients') });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{t('Send this report by email')}</DialogTitle>
                        <DialogDescription>{t('The report of all campaigns as a PDF: every Monday for the week before, or on the first of the month for the month before.')}</DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field label={t('How often')} htmlFor="schedule-frequency" error={errors.frequency}>
                            <Select value={form.data.frequency} onValueChange={(value) => form.setData('frequency', value)}>
                                <SelectTrigger id="schedule-frequency" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="weekly">{t('Every week')}</SelectItem>
                                    <SelectItem value="monthly">{t('Every month')}</SelectItem>
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field label={t('Language')} htmlFor="schedule-locale" error={errors.locale}>
                            <Select value={form.data.locale} onValueChange={(value) => form.setData('locale', value)}>
                                <SelectTrigger id="schedule-locale" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(languages).map(([code, label]) => (
                                        <SelectItem key={code} value={code}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    </div>
                    <Field label={t('Send to')} htmlFor="schedule-recipients" error={errors.recipients ?? Object.entries(errors).find(([key]) => key.startsWith('recipients.'))?.[1]} hint={t('One or more addresses, separated by commas.')}>
                        <Input id="schedule-recipients" required value={form.data.recipients} onChange={(event) => form.setData('recipients', event.target.value)} />
                    </Field>

                    {schedules.length > 0 && (
                        <ul className="grid gap-2">
                            {schedules.map((schedule) => (
                                <li key={schedule.id} className="flex items-center justify-between gap-3 rounded-lg border px-3 py-2 text-sm">
                                    <div className="min-w-0">
                                        <div>
                                            {schedule.frequency === 'weekly' ? t('Every week') : t('Every month')} · {languages[schedule.locale] ?? schedule.locale}
                                        </div>
                                        <div className="truncate text-xs text-muted-foreground" title={schedule.recipients.join(', ')}>
                                            {schedule.recipients.join(', ')}
                                        </div>
                                        {schedule.last_sent_at && (
                                            <div className="text-xs text-muted-foreground">
                                                {t('Last sent')} <DateTime value={schedule.last_sent_at} />
                                            </div>
                                        )}
                                    </div>
                                    <Button type="button" variant="ghost" size="sm" className="text-destructive" onClick={() => router.delete(`/reports/schedules/${schedule.id}`, { preserveScroll: true })}>
                                        <Trash2 className="size-4" />
                                        {t('Stop')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Close')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Schedule')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function Reports({ report, filters, periods, campaigns, labels, shares, schedules, can }: Props) {
    const viewer = useViewer();
    const { number, percent } = useFormats();
    const [sharing, setSharing] = useState(false);
    const [scheduling, setScheduling] = useState(false);
    const { kpis } = report;

    const day = (date: string) => new Intl.DateTimeFormat(viewer.locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`));
    const weekly = report.period.days > 90;
    const change = (key: keyof Report['kpis'], points = false) => ({ now: kpis[key].value, before: kpis[key].previous, points });

    const activity = {
        sent: { label: t('Emails sent'), color: 'var(--chart-1)' },
        opens: { label: t('Opens'), color: 'var(--chart-2)' },
        clicks: { label: t('Clicks'), color: 'var(--chart-3)' },
    } satisfies ChartConfig;
    const audience = { total: { label: t('Subscribers'), color: 'var(--chart-1)' } } satisfies ChartConfig;

    const query = new URLSearchParams({ days: String(filters.days), ...(filters.campaign ? { campaign: filters.campaign } : {}) });
    const gained = report.growth.reduce((sum, row) => sum + row.gained, 0);
    const lost = report.growth.reduce((sum, row) => sum + row.lost, 0);
    const cohortTotal = Object.values(report.cohorts).reduce((sum, count) => sum + count, 0);
    const anyOpens = report.heatmap.flat().some((value) => value > 0);

    return (
        <Page
            title={t('Reports')}
            description={t('How the newsletter is doing, against the period before. Times in :zone.', { zone: report.period.zone })}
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
                    <Tabs value={String(filters.days)} onValueChange={(value) => applyFilters({ days: value })}>
                        <TabsList>
                            {periods.map((days) => (
                                <TabsTrigger key={days} value={String(days)} title={t('Last :days days', { days })}>
                                    {days === 365 ? t('1 year') : t(':count days', { count: days })}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </Tabs>
                    {can.export && (
                        <>
                            <Button variant="outline" onClick={() => setScheduling(true)}>
                                <CalendarClock className="size-4" />
                                {t('By email')}
                            </Button>
                            <Button variant="outline" onClick={() => setSharing(true)}>
                                <Share2 className="size-4" />
                                {t('Share')}
                            </Button>
                            <DownloadMenu href={(format) => `/reports/download?${query.toString()}&format=${format}`} />
                        </>
                    )}
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <Kpi label={t('Emails sent')} value={number(kpis.emails_sent.value)} change={change('emails_sent')} detail={t(':count messages', { count: number(kpis.messages_sent.value) })} />
                <Kpi label={t('Open rate')} value={percent(kpis.open_rate.value)} change={change('open_rate', true)} />
                <Kpi label={t('Click rate')} value={percent(kpis.click_rate.value)} change={change('click_rate', true)} />
                <Kpi label={t('Bounce rate')} value={percent(kpis.bounce_rate.value)} change={change('bounce_rate', true)} lowerIsBetter />
                <Kpi label={t('New subscribers')} value={number(kpis.new_subscribers.value)} change={change('new_subscribers')} />
                <Kpi label={t('Unsubscribes')} value={number(kpis.unsubscribes.value)} change={change('unsubscribes')} lowerIsBetter />
                <Kpi label={t('Unsubscribe rate')} value={percent(kpis.unsubscribe_rate.value)} change={change('unsubscribe_rate', true)} lowerIsBetter />
                <Kpi label={t('Subscribers')} value={number(report.growth.at(-1)?.total ?? 0)} detail={t(':gained gained, :lost lost in the period.', { gained: number(gained), lost: number(lost) })} />
            </div>

            <Card>
                <CardHeader>
                    <CardTitle>{t('Over time')}</CardTitle>
                    <CardDescription>{weekly ? t('Emails sent, first opens and first clicks per week.') : t('Emails sent, first opens and first clicks per day.')}</CardDescription>
                </CardHeader>
                <CardContent>
                    <ChartContainer config={activity} className="aspect-auto h-72 w-full">
                        <LineChart data={report.series} accessibilityLayer margin={{ left: 4, right: 12, top: 8 }}>
                            <CartesianGrid vertical={false} />
                            <XAxis dataKey="date" tickLine={false} axisLine={false} tickMargin={8} minTickGap={28} tickFormatter={day} />
                            <YAxis tickLine={false} axisLine={false} width={40} allowDecimals={false} />
                            <ChartTooltip content={<ChartTooltipContent labelFormatter={(value) => day(String(value))} />} />
                            <ChartLegend content={<ChartLegendContent />} />
                            <Line dataKey="sent" type="linear" stroke="var(--color-sent)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} isAnimationActive={false} />
                            <Line dataKey="opens" type="linear" stroke="var(--color-opens)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} isAnimationActive={false} />
                            <Line dataKey="clicks" type="linear" stroke="var(--color-clicks)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} isAnimationActive={false} />
                        </LineChart>
                    </ChartContainer>
                </CardContent>
            </Card>

            <div className="grid items-start gap-6 lg:grid-cols-3">
                <Card className="lg:col-span-2">
                    <CardHeader>
                        <CardTitle>{t('List growth')}</CardTitle>
                        <CardDescription>{t('Confirmed subscribers at the end of each day or week.')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <ChartContainer config={audience} className="aspect-auto h-60 w-full">
                            <LineChart data={report.growth} accessibilityLayer margin={{ left: 4, right: 12, top: 8 }}>
                                <CartesianGrid vertical={false} />
                                <XAxis dataKey="date" tickLine={false} axisLine={false} tickMargin={8} minTickGap={28} tickFormatter={day} />
                                <YAxis tickLine={false} axisLine={false} width={48} allowDecimals={false} domain={['auto', 'auto']} />
                                <ChartTooltip content={<ChartTooltipContent labelFormatter={(value) => day(String(value))} />} />
                                <Line dataKey="total" type="linear" stroke="var(--color-total)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} isAnimationActive={false} />
                            </LineChart>
                        </ChartContainer>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Where new people came from')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <BarList rows={report.sources.map((row) => ({ label: sources[row.source] ? t(sources[row.source]) : row.source, value: row.count }))} empty={t('Nobody joined in the period.')} />
                    </CardContent>
                </Card>
            </div>

            <div className="grid items-start gap-6 lg:grid-cols-3">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Who is still reading')}</CardTitle>
                        <CardDescription>{t('Confirmed subscribers by when they last opened or clicked.')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <BarList
                            rows={Object.entries(report.cohorts).map(([key, count]) => ({
                                label: labels.cohorts[key] ?? key,
                                value: count,
                                note: `${number(count)} · ${percent(cohortTotal > 0 ? (count / cohortTotal) * 100 : null)}`,
                            }))}
                        />
                    </CardContent>
                </Card>

                <Card className="lg:col-span-2">
                    <CardHeader>
                        <CardTitle>{t('Best time')}</CardTitle>
                        <CardDescription>{t('When people opened, by weekday and hour (:zone). Darker means more.', { zone: report.period.zone })}</CardDescription>
                    </CardHeader>
                    <CardContent>{anyOpens ? <Heatmap grid={report.heatmap} weekdays={labels.weekdays} /> : <p className="text-sm text-muted-foreground">{t('Nothing to show yet.')}</p>}</CardContent>
                </Card>
            </div>

            <Card className="overflow-hidden">
                <CardHeader>
                    <CardTitle>{t('Messages')}</CardTitle>
                    <CardDescription>{t('Sent in the period, newest first.')}</CardDescription>
                </CardHeader>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Subject')}</TableHead>
                            <TableHead>{t('Sent')}</TableHead>
                            <TableHead className="text-right">{t('Emails')}</TableHead>
                            <TableHead className="text-right">{t('Open rate')}</TableHead>
                            <TableHead className="text-right">{t('Click rate')}</TableHead>
                            <TableHead className="text-right">{t('Bounces')}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {report.messages.length === 0 && (
                            <TableRow>
                                <TableCell colSpan={6} className="py-10 text-center text-sm text-muted-foreground">
                                    {t('No message was sent in the period.')}
                                </TableCell>
                            </TableRow>
                        )}
                        {report.messages.map((message) => (
                            <TableRow key={message.id}>
                                <TableCell className="max-w-md">
                                    <Link href={`/messages/${message.id}`} className="font-medium hover:underline">
                                        {message.subject}
                                    </Link>
                                    {message.campaign && <div className="text-xs text-muted-foreground">{message.campaign}</div>}
                                </TableCell>
                                <TableCell className="text-muted-foreground">
                                    <DateTime value={message.sent_at} />
                                </TableCell>
                                <TableCell className="text-right tabular-nums">{number(message.sent)}</TableCell>
                                <TableCell className="text-right tabular-nums">{percent(message.open_rate)}</TableCell>
                                <TableCell className="text-right tabular-nums">{percent(message.click_rate)}</TableCell>
                                <TableCell className="text-right tabular-nums">{number(message.bounces)}</TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>

            {report.campaigns.length > 1 && (
                <Card className="overflow-hidden">
                    <CardHeader>
                        <CardTitle>{t('Campaigns side by side')}</CardTitle>
                    </CardHeader>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Campaign')}</TableHead>
                                <TableHead className="text-right">{t('Messages')}</TableHead>
                                <TableHead className="text-right">{t('Emails')}</TableHead>
                                <TableHead className="text-right">{t('Open rate')}</TableHead>
                                <TableHead className="text-right">{t('Click rate')}</TableHead>
                                <TableHead className="text-right">{t('Bounce rate')}</TableHead>
                                <TableHead className="text-right">{t('Unsubscribe rate')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {report.campaigns.map((campaign) => (
                                <TableRow key={campaign.id}>
                                    <TableCell className="font-medium">{campaign.name}</TableCell>
                                    <TableCell className="text-right tabular-nums">{number(campaign.messages_sent)}</TableCell>
                                    <TableCell className="text-right tabular-nums">{number(campaign.emails_sent)}</TableCell>
                                    <TableCell className="text-right tabular-nums">{percent(campaign.open_rate)}</TableCell>
                                    <TableCell className="text-right tabular-nums">{percent(campaign.click_rate)}</TableCell>
                                    <TableCell className="text-right tabular-nums">{percent(campaign.bounce_rate)}</TableCell>
                                    <TableCell className="text-right tabular-nums">{percent(campaign.unsubscribe_rate)}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
            )}

            <p className="text-xs text-muted-foreground">
                {t('Opens are counted when images are loaded: mail programs that load them on their own (or never) make the open rate an estimate; clicks are the firmer figure. Opens and clicks by machines are left out, and so are messages sent only to testing tags.')}
            </p>

            {can.export && <ShareDialog open={sharing} onOpenChange={setSharing} shares={shares} payload={{ kind: 'overview', days: filters.days, campaign_id: filters.campaign }} />}
            {can.export && <ScheduleDialog open={scheduling} onOpenChange={setScheduling} schedules={schedules} />}
        </Page>
    );
}
