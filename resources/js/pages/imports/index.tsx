import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Upload } from 'lucide-react';
import type { FormEvent } from 'react';
import { EmptyRow, TablePagination } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { ToneBadge, type Tone } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import type { Paginated } from '@/types';

export interface ImportSummary {
    id: number;
    status: string;
    file: string;
    total: number;
    processed: number;
    created: number | null;
    updated: number | null;
    left_out: number | null;
    trial: boolean;
    created_by: string | null;
    created_at: string | null;
    finished_at: string | null;
}

export const importStatuses: Record<string, [string, Tone]> = {
    uploaded: [msg('to set up'), 'neutral'],
    checked: [msg('checked, not started'), 'warning'],
    queued: [msg('waiting to start'), 'info'],
    running: [msg('running'), 'info'],
    done: [msg('finished'), 'success'],
    failed: [msg('stopped by an error'), 'danger'],
    undone: [msg('undone'), 'neutral'],
};

export default function Imports({ imports }: { imports: Paginated<ImportSummary> }) {
    const viewer = useViewer();
    const form = useForm<{ file: File | null }>({ file: null });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/imports', { forceFormData: true });
    };

    return (
        <Page
            title={t('Import subscribers')}
            description={t('From a CSV or Excel file. Nothing is added until you have seen what the file would do.')}
            actions={
                <Button variant="outline" asChild>
                    <Link href="/subscribers">
                        <ArrowLeft className="size-4" />
                        {t('Subscribers')}
                    </Link>
                </Button>
            }
        >
            <Card>
                <CardHeader>
                    <CardTitle>{t('A new import')}</CardTitle>
                    <CardDescription>
                        {t('The first row holds the names of the columns; one of them is the email address. Up to 10 MB and 200,000 rows. People who unsubscribed, bounced, were deleted or are on the suppression list are never brought back.')}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form onSubmit={submit} className="flex flex-wrap items-end gap-3">
                        <Field label={t('File')} htmlFor="import-file" error={form.errors.file} className="min-w-64 flex-1">
                            <Input id="import-file" type="file" accept=".csv,.txt,.xlsx" required onChange={(event) => form.setData('file', event.target.files?.[0] ?? null)} />
                        </Field>
                        <Button type="submit" disabled={form.processing || form.data.file === null}>
                            <Upload className="size-4" />
                            {t('Upload and continue')}
                        </Button>
                    </form>
                </CardContent>
            </Card>

            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('File')}</TableHead>
                            <TableHead>{t('Status')}</TableHead>
                            <TableHead className="text-right">{t('Rows')}</TableHead>
                            <TableHead className="text-right">{t('Added')}</TableHead>
                            <TableHead className="text-right">{t('Updated')}</TableHead>
                            <TableHead className="text-right">{t('Left out')}</TableHead>
                            <TableHead>{t('When')}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {imports.data.length === 0 && <EmptyRow colSpan={7} title={t('No imports yet.')} />}
                        {imports.data.map((row) => {
                            const [label, tone] = importStatuses[row.status] ?? [row.status, 'neutral'];
                            const final = row.status === 'done' || row.status === 'undone';

                            return (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        <Link href={`/imports/${row.id}`} className="font-medium hover:underline">
                                            {row.file}
                                        </Link>
                                        {row.created_by && <div className="text-xs text-muted-foreground">{row.created_by}</div>}
                                    </TableCell>
                                    <TableCell>
                                        <ToneBadge tone={tone}>{t(label)}</ToneBadge>
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">{viewer.number(row.total)}</TableCell>
                                    <TableCell className="text-right tabular-nums">{final && row.created !== null ? viewer.number(row.created) : '—'}</TableCell>
                                    <TableCell className="text-right tabular-nums">{final && row.updated !== null ? viewer.number(row.updated) : '—'}</TableCell>
                                    <TableCell className="text-right tabular-nums">{final && row.left_out !== null ? viewer.number(row.left_out) : '—'}</TableCell>
                                    <TableCell className="text-muted-foreground">
                                        <DateTime value={row.finished_at ?? row.created_at} />
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </Card>
            <TablePagination page={imports} />
        </Page>
    );
}
