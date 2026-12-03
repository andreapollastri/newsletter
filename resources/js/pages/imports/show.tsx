import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Download, Play, Trash2, Undo2 } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { ToneBadge } from '@/components/status-badge';
import { TagsSelect } from '@/components/tags-select';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import type { TagOption } from '@/types';
import { importStatuses, type ImportSummary } from './index';

interface Report {
    sample?: string[][];
    trial?: boolean;
    created?: number;
    updated?: number;
    unchanged?: number;
    invalid?: number;
    duplicates?: number;
    suppressed?: number;
    not_resubscribed?: number;
    deleted?: number;
    invalid_values?: number;
    new_tags?: string[];
    left_out?: Array<{ line: number; email: string; reason: string }>;
    left_out_total?: number;
    undo?: { removed: number; kept: number };
}

interface Options {
    mapping: Record<string, string>;
    existing: string;
    status: string;
    basis: string;
    tag_ids: string[];
}

interface Props {
    import: ImportSummary & { columns: string[]; options: Options; report: Report; error: string | null; undoable: boolean };
    tags: TagOption[];
    fields: Array<{ key: string; label: string }>;
    earlier: string | null;
    reasons: Record<string, string>;
}

const outcomes: Array<[keyof Report, string]> = [
    ['created', msg('People added')],
    ['updated', msg('People already on the list, updated')],
    ['unchanged', msg('People already on the list, left as they are')],
    ['not_resubscribed', msg('Of those, unsubscribed or bounced: they stay so')],
    ['invalid', msg('Rows without a valid address')],
    ['duplicates', msg('Addresses repeated in the file')],
    ['suppressed', msg('On the suppression list')],
    ['deleted', msg('Deleted on purpose earlier')],
    ['invalid_values', msg('Values that did not fit their field (the rest of the row counts)')],
];

export default function ImportShow({ import: transfer, tags, fields, earlier, reasons }: Props) {
    const viewer = useViewer();
    const editable = transfer.status === 'uploaded' || transfer.status === 'checked';
    const busy = transfer.status === 'queued' || transfer.status === 'running';
    const form = useForm({
        mapping: Object.fromEntries(transfer.columns.map((_, index) => [String(index), transfer.options.mapping?.[String(index)] ?? ''])) as Record<string, string>,
        existing: transfer.options.existing ?? 'update',
        status: transfer.options.status ?? 'pending',
        basis: transfer.options.basis ?? '',
        tag_ids: transfer.options.tag_ids ?? [],
    });
    const [undoing, setUndoing] = useState(false);
    const [removing, setRemoving] = useState(false);
    const errors = form.errors as Record<string, string | undefined>;
    const { report } = transfer;
    const [label, tone] = importStatuses[transfer.status] ?? [transfer.status, 'neutral'];

    // While the import runs in the background, the page asks how far it has got.
    useEffect(() => {
        if (!busy) {
            return;
        }
        const timer = window.setInterval(() => router.reload({ only: ['import'] }), 2000);

        return () => window.clearInterval(timer);
    }, [busy]);

    const check = (event: FormEvent) => {
        event.preventDefault();
        form.put(`/imports/${transfer.id}`, { preserveScroll: true });
    };

    const targets: Array<[string, string]> = [
        ['email', t('Email')],
        ['name', t('Name')],
        ['tags', t('Tags (names, separated by commas)')],
        ['locale', t('Language')],
        ...fields.map((field): [string, string] => [`field:${field.key}`, field.label]),
    ];

    return (
        <Page
            title={transfer.file}
            description={
                <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <ToneBadge tone={tone}>{t(label)}</ToneBadge>
                    <span>{t(':count rows', { count: viewer.number(transfer.total) })}</span>
                    {transfer.created_by && <span>{transfer.created_by}</span>}
                    <DateTime value={transfer.created_at} />
                </span>
            }
            actions={
                <>
                    <Button variant="outline" asChild>
                        <Link href="/imports">
                            <ArrowLeft className="size-4" />
                            {t('Imports')}
                        </Link>
                    </Button>
                    {transfer.undoable && (
                        <Button variant="outline" className="text-destructive" onClick={() => setUndoing(true)}>
                            <Undo2 className="size-4" />
                            {t('Undo')}
                        </Button>
                    )}
                    {!busy && (
                        <Button variant="outline" className="text-destructive" onClick={() => setRemoving(true)}>
                            <Trash2 className="size-4" />
                            {t('Remove')}
                        </Button>
                    )}
                </>
            }
        >
            {earlier && editable && (
                <div className="rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm">
                    {t('This very file was already imported on')} <DateTime value={earlier} />. {t('Importing it again adds nobody twice, but it updates people again.')}
                </div>
            )}

            {editable && (
                <form onSubmit={check} className="grid gap-6">
                    <Card className="overflow-hidden">
                        <CardHeader>
                            <CardTitle>{t('1. What each column is')}</CardTitle>
                            <CardDescription>{t('Columns left as "not imported" are ignored.')}</CardDescription>
                        </CardHeader>
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Column in the file')}</TableHead>
                                        <TableHead className="w-72">{t('Read it as')}</TableHead>
                                        <TableHead>{t('First rows')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {transfer.columns.map((column, index) => (
                                        <TableRow key={index}>
                                            <TableCell className="font-medium">{column || t('(no name)')}</TableCell>
                                            <TableCell>
                                                <Select value={form.data.mapping[String(index)] || 'none'} onValueChange={(value) => form.setData('mapping', { ...form.data.mapping, [String(index)]: value === 'none' ? '' : value })}>
                                                    <SelectTrigger className="w-full" aria-label={t('Read ":column" as', { column })}>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="none">{t('Not imported')}</SelectItem>
                                                        {targets.map(([value, name]) => (
                                                            <SelectItem key={value} value={value}>
                                                                {name}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </TableCell>
                                            <TableCell className="max-w-xs truncate text-muted-foreground">
                                                {(report.sample ?? [])
                                                    .map((row) => row[index])
                                                    .filter(Boolean)
                                                    .slice(0, 3)
                                                    .join(' · ')}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                        {errors.mapping && <p className="px-6 pb-2 text-sm text-destructive">{errors.mapping}</p>}
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>{t('2. How people come in')}</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-5">
                            <Field label={t('New people are added as')} error={errors.status}>
                                <RadioGroup value={form.data.status} onValueChange={(value) => form.setData('status', value)} className="grid gap-2">
                                    <label htmlFor="status-pending" className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-[[data-state=checked]]:border-primary">
                                        <RadioGroupItem id="status-pending" value="pending" className="mt-0.5" />
                                        <span className="grid gap-0.5">
                                            <span className="text-sm font-medium">{t('Pending: they receive an email and confirm themselves')}</span>
                                            <span className="text-sm text-muted-foreground">{t('The safe choice when you cannot show how each person agreed. Who does not confirm receives nothing else.')}</span>
                                        </span>
                                    </label>
                                    <label htmlFor="status-confirmed" className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-[[data-state=checked]]:border-primary">
                                        <RadioGroupItem id="status-confirmed" value="confirmed" className="mt-0.5" />
                                        <span className="grid gap-0.5">
                                            <span className="text-sm font-medium">{t('Confirmed: they already agreed, and I can show it')}</span>
                                            <span className="text-sm text-muted-foreground">{t('No email is sent. What you write below is kept with each person as the record of their consent.')}</span>
                                        </span>
                                    </label>
                                </RadioGroup>
                            </Field>
                            {form.data.status === 'confirmed' && (
                                <Field label={t('How these people agreed')} htmlFor="import-basis" error={errors.basis} hint={t('For example: "Paper form at the 2026 fair, kept in the office" or "Customers who ticked the newsletter box at checkout".')}>
                                    <Textarea id="import-basis" rows={2} maxLength={500} value={form.data.basis} onChange={(event) => form.setData('basis', event.target.value)} />
                                </Field>
                            )}
                            <Field label={t('People already on the list')} htmlFor="import-existing" error={errors.existing} hint={t('Their status never changes: who unsubscribed or bounced stays so.')}>
                                <Select value={form.data.existing} onValueChange={(value) => form.setData('existing', value)}>
                                    <SelectTrigger id="import-existing" className="w-full sm:w-96">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="update">{t('Update name, language, tags and fields from the file')}</SelectItem>
                                        <SelectItem value="skip">{t('Leave them as they are')}</SelectItem>
                                    </SelectContent>
                                </Select>
                            </Field>
                            <Field label={t('Add these tags to everyone in the file')} htmlFor="import-tags" error={errors.tag_ids}>
                                <TagsSelect id="import-tags" options={tags} value={form.data.tag_ids} onChange={(value) => form.setData('tag_ids', value)} placeholder={t('No tag')} />
                            </Field>
                        </CardContent>
                    </Card>

                    <div className="flex flex-wrap items-center gap-3">
                        <Button type="submit" variant={transfer.status === 'checked' && !form.isDirty ? 'outline' : 'default'} disabled={form.processing}>
                            {transfer.status === 'checked' ? t('Check again') : t('Check the file')}
                        </Button>
                        <span className="text-sm text-muted-foreground">{t('A trial run: nothing is added and nobody is emailed.')}</span>
                    </div>
                </form>
            )}

            {busy && (
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Importing…')}</CardTitle>
                        <CardDescription>{t('It runs in the background: you can leave this page and come back.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-2">
                        <Progress value={transfer.total > 0 ? (transfer.processed / transfer.total) * 100 : 0} />
                        <span className="text-sm tabular-nums text-muted-foreground">
                            {viewer.number(transfer.processed)} / {viewer.number(transfer.total)}
                        </span>
                    </CardContent>
                </Card>
            )}

            {transfer.status === 'failed' && (
                <div className="rounded-lg border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm">
                    <p className="font-medium">{t('The import stopped: what was added before the error stays.')}</p>
                    {transfer.error && <p className="mt-1 break-words text-muted-foreground">{transfer.error}</p>}
                </div>
            )}

            {report.created !== undefined && (
                <Card>
                    <CardHeader>
                        <CardTitle>{report.trial ? t('3. What the file would do') : t('What the import did')}</CardTitle>
                        {report.trial && <CardDescription>{form.isDirty ? t('You changed something: check again before importing.') : t('Nothing has been added yet.')}</CardDescription>}
                    </CardHeader>
                    <CardContent className="grid gap-5">
                        <dl className="grid gap-2 text-sm sm:max-w-xl">
                            {outcomes.map(([key, name]) => {
                                const value = Number(report[key] ?? 0);

                                return value > 0 || key === 'created' || key === 'updated' ? (
                                    <div key={key} className="flex items-baseline justify-between gap-4">
                                        <dt className="text-muted-foreground">{t(name)}</dt>
                                        <dd className="font-medium tabular-nums">{viewer.number(value)}</dd>
                                    </div>
                                ) : null;
                            })}
                        </dl>

                        {(report.new_tags ?? []).length > 0 && (
                            <p className="text-sm text-muted-foreground">
                                {report.trial ? t('Tags that would be created:') : t('Tags created:')} {(report.new_tags ?? []).join(', ')}
                            </p>
                        )}

                        {report.undo && <p className="text-sm">{t(':removed people removed. :kept had already received a message and stay.', report.undo)}</p>}

                        {(report.left_out ?? []).length > 0 && (
                            <div className="grid gap-2">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <span className="text-sm font-medium">{t('Rows left out')}</span>
                                    {!report.trial && (
                                        <Button variant="outline" size="sm" asChild>
                                            <a href={`/imports/${transfer.id}/left-out`}>
                                                <Download className="size-4" />
                                                {t('Download them all')}
                                            </a>
                                        </Button>
                                    )}
                                </div>
                                <div className="max-h-72 overflow-auto rounded-lg border">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead className="w-20">{t('Row')}</TableHead>
                                                <TableHead>{t('Email')}</TableHead>
                                                <TableHead>{t('Reason')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {(report.left_out ?? []).map((row) => (
                                                <TableRow key={row.line}>
                                                    <TableCell className="tabular-nums">{row.line}</TableCell>
                                                    <TableCell className="break-all">{row.email || '—'}</TableCell>
                                                    <TableCell className="text-muted-foreground">{reasons[row.reason] ?? row.reason}</TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                                {(report.left_out_total ?? 0) > (report.left_out ?? []).length && (
                                    <span className="text-xs text-muted-foreground">{t('The first :shown of :total.', { shown: (report.left_out ?? []).length, total: viewer.number(report.left_out_total ?? 0) })}</span>
                                )}
                            </div>
                        )}

                        {transfer.status === 'checked' && (
                            <div>
                                <Button onClick={() => router.post(`/imports/${transfer.id}/start`, {}, { preserveScroll: true })} disabled={form.isDirty || (report.created ?? 0) + (report.updated ?? 0) === 0}>
                                    <Play className="size-4" />
                                    {form.data.status === 'pending' && (report.created ?? 0) > 0
                                        ? t('Import and send :count confirmation emails', { count: viewer.number(report.created ?? 0) })
                                        : t('Import :count people', { count: viewer.number((report.created ?? 0) + (report.updated ?? 0)) })}
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}

            <Confirm
                open={undoing}
                onOpenChange={setUndoing}
                title={t('Undo this import')}
                description={t('The people this import added are removed, unless a message has been sent to them since. People it only updated stay as they are now.')}
                confirmLabel={t('Undo')}
                destructive
                onConfirm={() => router.post(`/imports/${transfer.id}/undo`, {}, { preserveScroll: true })}
            />
            <Confirm
                open={removing}
                onOpenChange={setRemoving}
                title={t('Remove from the list')}
                description={t('The uploaded file and this report are deleted. The people the import added stay.')}
                confirmLabel={t('Remove')}
                destructive
                onConfirm={() => router.delete(`/imports/${transfer.id}`)}
            />
        </Page>
    );
}
