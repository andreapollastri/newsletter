import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Download, Upload } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { msg, t } from '@/lib/i18n';

interface Plan {
    file: string;
    application: string | null;
    created_at: string | null;
    parts: Record<string, { total: number; new: number; existing: number }>;
}

type Result = Record<string, { created: number; updated: number; skipped: number }>;

const names: Record<string, string> = {
    tags: msg('Tags'),
    fields: msg('Custom fields'),
    segments: msg('Segments'),
    templates: msg('Templates'),
    campaigns: msg('Campaigns and their messages'),
};

export default function Transfer({ parts, pending, result }: { parts: string[]; pending: Plan | null; result: Result | null }) {
    const [chosen, setChosen] = useState<string[]>(parts);
    const upload = useForm<{ file: File | null }>({ file: null });
    const apply = useForm({ existing: 'skip' });

    const send = (event: FormEvent) => {
        event.preventDefault();
        upload.post('/settings/transfer', { forceFormData: true, preserveScroll: true });
    };

    const toggle = (part: string, on: boolean) => setChosen(on ? [...chosen, part] : chosen.filter((item) => item !== part));

    return (
        <Page
            width="narrow"
            title={t('Move the set-up')}
            description={t('Take tags, fields, segments, templates and campaigns from one installation to another, as one file.')}
            actions={
                <Button variant="outline" asChild>
                    <Link href="/settings">
                        <ArrowLeft className="size-4" />
                        {t('Settings')}
                    </Link>
                </Button>
            }
        >
            <Card>
                <CardHeader>
                    <CardTitle>{t('Export')}</CardTitle>
                    <CardDescription>
                        {t('A ZIP file with a manifest. People are not in it: export subscribers from their page, and import them where the rules about consent apply. Passwords, tokens and other secrets are never exported.')}
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-3">
                    {parts.map((part) => (
                        <label key={part} htmlFor={`part-${part}`} className="flex items-center gap-3 text-sm">
                            <Checkbox id={`part-${part}`} checked={chosen.includes(part)} onCheckedChange={(checked) => toggle(part, checked === true)} />
                            {t(names[part] ?? part)}
                        </label>
                    ))}
                </CardContent>
                <CardFooter>
                    <Button asChild={chosen.length > 0} disabled={chosen.length === 0}>
                        {chosen.length > 0 ? (
                            <a href={`/settings/transfer/export?${chosen.map((part) => `parts[]=${part}`).join('&')}`}>
                                <Download className="size-4" />
                                {t('Download the bundle')}
                            </a>
                        ) : (
                            <span>{t('Download the bundle')}</span>
                        )}
                    </Button>
                </CardFooter>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>{t('Bring a bundle in')}</CardTitle>
                    <CardDescription>
                        {t('Things are matched by name (fields by key), never by id. Messages arrive as drafts, so nothing can be sent by bringing a bundle in. Nothing that exists is deleted.')}
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-5">
                    {!pending && (
                        <form onSubmit={send} className="flex flex-wrap items-end gap-3">
                            <Field label={t('Bundle')} htmlFor="bundle-file" error={upload.errors.file} className="min-w-64 flex-1">
                                <Input id="bundle-file" type="file" accept=".zip" required onChange={(event) => upload.setData('file', event.target.files?.[0] ?? null)} />
                            </Field>
                            <Button type="submit" variant="outline" disabled={upload.processing || upload.data.file === null}>
                                <Upload className="size-4" />
                                {t('Look inside')}
                            </Button>
                        </form>
                    )}

                    {pending && (
                        <div className="grid gap-4">
                            <p className="text-sm">
                                <span className="font-medium">{pending.file}</span>
                                <span className="text-muted-foreground">
                                    {pending.application && <> · {t('made by version :version', { version: pending.application })}</>}
                                    {pending.created_at && (
                                        <>
                                            {' '}
                                            · <DateTime value={pending.created_at} />
                                        </>
                                    )}
                                </span>
                            </p>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('In the bundle')}</TableHead>
                                        <TableHead className="text-right">{t('New here')}</TableHead>
                                        <TableHead className="text-right">{t('Already here')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {Object.entries(pending.parts).map(([part, counts]) => (
                                        <TableRow key={part}>
                                            <TableCell className="font-medium">{t(names[part] ?? part)}</TableCell>
                                            <TableCell className="text-right tabular-nums">{counts.new}</TableCell>
                                            <TableCell className="text-right tabular-nums">{counts.existing}</TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                            <Field label={t('What is already here')} error={apply.errors.existing}>
                                <RadioGroup value={apply.data.existing} onValueChange={(value) => apply.setData('existing', value)} className="grid gap-2">
                                    <label htmlFor="existing-skip" className="flex items-center gap-3 text-sm">
                                        <RadioGroupItem id="existing-skip" value="skip" />
                                        {t('Stays as it is: only what is new is added')}
                                    </label>
                                    <label htmlFor="existing-update" className="flex items-center gap-3 text-sm">
                                        <RadioGroupItem id="existing-update" value="update" />
                                        {t('Is overwritten with what the bundle says')}
                                    </label>
                                </RadioGroup>
                            </Field>
                            <div className="flex flex-wrap gap-2">
                                <Button onClick={() => apply.post('/settings/transfer/apply', { preserveScroll: true })} disabled={apply.processing}>
                                    {t('Bring it in')}
                                </Button>
                                <Button variant="outline" onClick={() => router.delete('/settings/transfer', { preserveScroll: true })}>
                                    {t('Cancel')}
                                </Button>
                            </div>
                        </div>
                    )}

                    {result && (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Brought in')}</TableHead>
                                    <TableHead className="text-right">{t('Added')}</TableHead>
                                    <TableHead className="text-right">{t('Updated')}</TableHead>
                                    <TableHead className="text-right">{t('Left out')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {Object.entries(result).map(([part, counts]) => (
                                    <TableRow key={part}>
                                        <TableCell className="font-medium">{t(names[part] ?? part)}</TableCell>
                                        <TableCell className="text-right tabular-nums">{counts.created}</TableCell>
                                        <TableCell className="text-right tabular-nums">{counts.updated}</TableCell>
                                        <TableCell className="text-right tabular-nums">{counts.skipped}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>
        </Page>
    );
}
