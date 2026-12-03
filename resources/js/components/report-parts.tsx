import { router, useForm, usePage } from '@inertiajs/react';
import { ArrowDownRight, ArrowUpRight, Check, Copy, Download, Link2, Minus, Trash2 } from 'lucide-react';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { SharedProps } from '@/types';

export interface Share {
    id: number;
    days: number | null;
    created_by: string | null;
    created_at: string | null;
    expires_at: string;
    views: number;
    last_viewed_at: string | null;
}

export function useFormats() {
    const viewer = useViewer();

    return {
        number: (value: number | null | undefined) => (value === null || value === undefined ? '—' : viewer.number(value)),
        percent: (value: number | null | undefined) =>
            value === null || value === undefined ? '—' : `${new Intl.NumberFormat(viewer.locale, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(value)}%`,
    };
}

/**
 * One headline number. The change against the period before is told by an arrow, a sign and words —
 * never by colour alone — and is green only when the change is for the better.
 */
export function Kpi({
    label,
    value,
    detail,
    change,
    lowerIsBetter = false,
}: {
    label: string;
    value: string;
    detail?: ReactNode;
    change?: { now: number | null; before: number | null; points?: boolean };
    lowerIsBetter?: boolean;
}) {
    const viewer = useViewer();
    let delta: ReactNode = null;

    if (change && change.now !== null && change.before !== null) {
        const difference = change.now - change.before;
        const better = difference !== 0 && difference > 0 !== lowerIsBetter;
        const Icon = difference === 0 ? Minus : difference > 0 ? ArrowUpRight : ArrowDownRight;
        const format = new Intl.NumberFormat(viewer.locale, { maximumFractionDigits: change.points ? 1 : 0, signDisplay: 'exceptZero' });
        const text = change.points
            ? t(':value points', { value: format.format(difference) })
            : change.before > 0
              ? `${format.format((difference / change.before) * 100)}%`
              : format.format(difference);

        delta = (
            <span>
                <Icon className={cn('mr-1 inline size-3.5 align-text-bottom', difference === 0 ? 'text-muted-foreground' : better ? 'text-success' : 'text-destructive')} aria-hidden />
                <span className="font-medium text-foreground">{text}</span> {t('vs the period before')}
            </span>
        );
    }

    return (
        <Card className="gap-2 py-5">
            <CardHeader className="px-5">
                <CardDescription>{label}</CardDescription>
                <CardTitle className="text-3xl font-semibold tabular-nums">{value}</CardTitle>
            </CardHeader>
            {(detail || delta) && (
                <CardContent className="grid gap-1 px-5 text-xs text-muted-foreground">
                    {delta}
                    {detail && <span>{detail}</span>}
                </CardContent>
            )}
        </Card>
    );
}

/**
 * Rows of one measure as horizontal bars: the label on the left, the value written at the end of
 * each bar. One colour — the rows are the same thing measured for different names.
 */
export function BarList({ rows, colour = 'var(--chart-1)', empty }: { rows: Array<{ label: string; value: number; note?: string; href?: string }>; colour?: string; empty?: string }) {
    const { number } = useFormats();
    const max = Math.max(1, ...rows.map((row) => row.value));

    if (rows.length === 0) {
        return <p className="text-sm text-muted-foreground">{empty ?? t('Nothing to show yet.')}</p>;
    }

    return (
        <ul className="grid grid-cols-1 gap-2.5">
            {rows.map((row, index) => (
                <li key={`${row.label}-${index}`} className="grid grid-cols-1 gap-1 text-sm">
                    <div className="flex items-baseline justify-between gap-4">
                        {row.href ? (
                            <a href={row.href} target="_blank" rel="noreferrer noopener" className="min-w-0 truncate hover:underline" title={row.label}>
                                {row.label}
                            </a>
                        ) : (
                            <span className="min-w-0 truncate" title={row.label}>
                                {row.label}
                            </span>
                        )}
                        <span className="shrink-0 tabular-nums text-muted-foreground">{row.note ?? number(row.value)}</span>
                    </div>
                    <div className="h-2 overflow-hidden rounded-full bg-muted">
                        <div className="h-full rounded-full" style={{ width: `${(row.value / max) * 100}%`, backgroundColor: colour }} />
                    </div>
                </li>
            ))}
        </ul>
    );
}

/**
 * Opens by weekday and hour: one hue, darker where there is more. Each cell says its number on hover
 * and to screen readers.
 */
export function Heatmap({ grid, weekdays }: { grid: number[][]; weekdays: string[] }) {
    const { number } = useFormats();
    const max = Math.max(1, ...grid.flat());

    return (
        <div className="overflow-x-auto">
            <table className="w-full min-w-[36rem] border-separate border-spacing-0.5 text-xs">
                <thead>
                    <tr>
                        <th className="w-10" />
                        {Array.from({ length: 24 }, (_, hour) => (
                            <th key={hour} scope="col" className="font-normal text-muted-foreground">
                                {hour % 3 === 0 ? String(hour).padStart(2, '0') : ''}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {grid.map((hours, day) => (
                        <tr key={day}>
                            <th scope="row" className="pr-2 text-left font-normal text-muted-foreground">
                                {weekdays[day]}
                            </th>
                            {hours.map((value, hour) => (
                                <td key={hour} className="p-0">
                                    <Tooltip>
                                        <TooltipTrigger asChild>
                                            <div
                                                className="h-6 rounded-sm bg-chart-1"
                                                style={{ opacity: value === 0 ? 0.06 : 0.18 + 0.82 * (value / max) }}
                                                aria-label={`${weekdays[day]} ${String(hour).padStart(2, '0')}:00 — ${number(value)}`}
                                            />
                                        </TooltipTrigger>
                                        <TooltipContent>
                                            {weekdays[day]} {String(hour).padStart(2, '0')}:00–{String(hour).padStart(2, '0')}:59 · {t(':count opens', { count: number(value) })}
                                        </TooltipContent>
                                    </Tooltip>
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

const formats: Array<[string, string, string]> = [
    ['pdf', 'PDF', msg('To read and forward, with the charts')],
    ['xlsx', 'Excel', msg('One sheet per table')],
    ['csv', 'CSV', msg('Every table in one text file')],
    ['json', 'JSON', msg('The numbers, for another program')],
];

export function DownloadMenu({ href }: { href: (format: string) => string }) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline">
                    <Download className="size-4" />
                    {t('Download')}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-64">
                {formats.map(([format, label, description]) => (
                    <DropdownMenuItem key={format} asChild>
                        <a href={href(format)} className="flex flex-col items-start gap-0.5">
                            <span className="font-medium">{label}</span>
                            <span className="text-xs text-muted-foreground">{t(description)}</span>
                        </a>
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * Read-only links to a report, for people without an account. A new link is shown once.
 */
export function ShareDialog({ open, onOpenChange, shares, payload }: { open: boolean; onOpenChange: (open: boolean) => void; shares: Share[]; payload: Record<string, string | number | null> }) {
    const { flash } = usePage<SharedProps>().props;
    const form = useForm({ ...payload, expires_in_days: 7 });
    const [link, setLink] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (flash.shared_link) {
            setLink(flash.shared_link);
            setCopied(false);
        }
    }, [flash.shared_link]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, ...payload }));
        form.post('/reports/shares', { preserveScroll: true });
    };

    const copy = () => {
        if (link) {
            void navigator.clipboard?.writeText(link).then(() => setCopied(true));
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{t('Share this report')}</DialogTitle>
                        <DialogDescription>{t('Anyone with the link reads the totals, without signing in. It never shows who received, opened or clicked, and stops working when it expires or you revoke it.')}</DialogDescription>
                    </DialogHeader>

                    {link && (
                        <div className="grid gap-2 rounded-lg border bg-muted/40 p-3">
                            <span className="text-sm font-medium">{t('Copy the link now: it is not shown again.')}</span>
                            <div className="flex gap-2">
                                <Input readOnly value={link} onFocus={(event) => event.target.select()} className="font-mono text-xs" aria-label={t('Link')} />
                                <Button type="button" variant="outline" onClick={copy}>
                                    {copied ? <Check className="size-4" /> : <Copy className="size-4" />}
                                    {copied ? t('Copied') : t('Copy')}
                                </Button>
                            </div>
                        </div>
                    )}

                    <Field label={t('The link works for')} htmlFor="share-expiry" error={form.errors.expires_in_days}>
                        <Select value={String(form.data.expires_in_days)} onValueChange={(value) => form.setData('expires_in_days', Number(value))}>
                            <SelectTrigger id="share-expiry" className="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="1">{t('1 day')}</SelectItem>
                                <SelectItem value="7">{t(':count days', { count: 7 })}</SelectItem>
                                <SelectItem value="30">{t(':count days', { count: 30 })}</SelectItem>
                                <SelectItem value="90">{t(':count days', { count: 90 })}</SelectItem>
                            </SelectContent>
                        </Select>
                    </Field>

                    {shares.length > 0 && (
                        <div className="grid gap-2">
                            <span className="text-sm font-medium">{t('Links that work now')}</span>
                            <ul className="grid gap-2">
                                {shares.map((share) => (
                                    <li key={share.id} className="flex items-center justify-between gap-3 rounded-lg border px-3 py-2 text-sm">
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-x-2">
                                                <Link2 className="size-3.5 text-muted-foreground" aria-hidden />
                                                <span>{share.days ? t('Last :days days', { days: share.days }) : t('This message')}</span>
                                                <span className="text-muted-foreground">
                                                    · {t('until')} <DateTime value={share.expires_at} />
                                                </span>
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {share.created_by ? t('By :name', { name: share.created_by }) : ''} · {t('opened :count times', { count: share.views })}
                                            </div>
                                        </div>
                                        <Button type="button" variant="ghost" size="sm" className="text-destructive" onClick={() => router.delete(`/reports/shares/${share.id}`, { preserveScroll: true })}>
                                            <Trash2 className="size-4" />
                                            {t('Revoke')}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Close')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Create a link')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
