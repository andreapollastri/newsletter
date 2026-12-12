import { router, useForm } from '@inertiajs/react';
import { Plus, Search, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow, TablePagination } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { ToneBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { msg, t } from '@/lib/i18n';
import type { Paginated } from '@/types';

interface Entry {
    id: number;
    fingerprint: string;
    reason: string;
    note: string | null;
    added_by: string | null;
    created_at: string | null;
}

const reasons: Record<string, string> = {
    erased: msg('Asked to be erased'),
    complaint: msg('Complained'),
    manual: msg('Added by hand'),
};

const comingBackHints: Record<string, string> = {
    erased: msg('They asked to be forgotten; a new subscription of theirs is a new choice.'),
    complaint: msg('They marked an email as spam; subscribing again shows they changed their mind.'),
    manual: msg('You put the address here: leave it out to keep it blocked until you remove it.'),
};

function ComingBack({ reasons: allowed }: { reasons: string[] }) {
    const form = useForm({ reasons: allowed });

    const toggle = (reason: string, checked: boolean) => form.setData('reasons', checked ? [...form.data.reasons, reason] : form.data.reasons.filter((current) => current !== reason));

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                form.put('/suppression/coming-back', { preserveScroll: true });
            }}
        >
            <Card>
                <CardHeader>
                    <CardTitle>{t('Coming back')}</CardTitle>
                    <CardDescription>
                        {t('Somebody on the list who fills in the sign-up form again receives the confirmation email; following its link takes the address off the list. Choose for which reasons that works. For the others no email is sent — the form answers as usual, without telling anything — and only you can remove the address.')}
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-3">
                    {Object.entries(reasons).map(([reason, label]) => (
                        <label key={reason} htmlFor={`coming-back-${reason}`} className="flex cursor-pointer items-start gap-3">
                            <Checkbox id={`coming-back-${reason}`} className="mt-0.5" checked={form.data.reasons.includes(reason)} onCheckedChange={(checked) => toggle(reason, checked === true)} />
                            <span className="grid gap-0.5">
                                <span className="text-sm font-medium">{t(label)}</span>
                                <span className="text-sm text-muted-foreground">{t(comingBackHints[reason])}</span>
                            </span>
                        </label>
                    ))}
                </CardContent>
                <CardFooter className="justify-end">
                    <Button type="submit" variant="outline" disabled={form.processing || !form.isDirty}>
                        {t('Save')}
                    </Button>
                </CardFooter>
            </Card>
        </form>
    );
}

function AddDialog({ open, onOpenChange, comingBack }: { open: boolean; onOpenChange: (open: boolean) => void; comingBack: string[] }) {
    const form = useForm({ email: '', reason: 'manual', note: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/suppression', { preserveScroll: true, onSuccess: () => onOpenChange(false) });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{t('Add an address')}</DialogTitle>
                        <DialogDescription>
                            {comingBack.includes(form.data.reason)
                                ? t('It can no longer be added or imported. If it is a subscriber, they are unsubscribed. Only the person can come back, by subscribing and confirming again.')
                                : t('It can no longer be added or imported. If it is a subscriber, they are unsubscribed. Not even the person can come back by subscribing again: only you can remove it.')}
                        </DialogDescription>
                    </DialogHeader>
                    <Field label={t('Email')} htmlFor="suppress-email" error={form.errors.email}>
                        <Input id="suppress-email" type="email" required autoFocus maxLength={255} value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} />
                    </Field>
                    <Field label={t('Reason')} htmlFor="suppress-reason" error={form.errors.reason}>
                        <Select value={form.data.reason} onValueChange={(value) => form.setData('reason', value)}>
                            <SelectTrigger id="suppress-reason" className="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="manual">{t(reasons.manual)}</SelectItem>
                                <SelectItem value="complaint">{t(reasons.complaint)}</SelectItem>
                            </SelectContent>
                        </Select>
                    </Field>
                    <Field label={t('Note')} htmlFor="suppress-note" error={form.errors.note} hint={t('Optional. Do not write the address here: the list does not keep it.')}>
                        <Input id="suppress-note" maxLength={255} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function SuppressionIndex({
    entries,
    check,
    comingBack,
}: {
    entries: Paginated<Entry>;
    check: { email: string; suppressed: boolean; can_come_back: boolean; fingerprint: string } | null;
    comingBack: string[];
}) {
    const [adding, setAdding] = useState(false);
    const [removing, setRemoving] = useState<Entry | null>(null);
    const [query, setQuery] = useState(check?.email ?? '');

    return (
        <Page
            title={t('Suppression list')}
            description={t('Addresses that must never be added or imported again: people who asked to be erased, who complained, or that you put here. Only a fingerprint of each address is kept, so the list can be checked but not read.')}
            actions={
                <Button onClick={() => setAdding(true)}>
                    <Plus className="size-4" />
                    {t('Add an address')}
                </Button>
            }
        >
            <Card>
                <CardHeader>
                    <CardTitle>{t('Is an address on the list?')}</CardTitle>
                    <CardDescription>{t('Type it to check: the list itself cannot show addresses.')}</CardDescription>
                </CardHeader>
                <CardContent className="grid gap-3">
                    <form
                        className="flex max-w-md gap-2"
                        onSubmit={(event) => {
                            event.preventDefault();
                            router.get('/suppression', query.trim() === '' ? {} : { check: query.trim() }, { preserveScroll: true, preserveState: true });
                        }}
                    >
                        <Input type="email" aria-label={t('Email')} placeholder="name@example.com" value={query} onChange={(event) => setQuery(event.target.value)} />
                        <Button type="submit" variant="outline">
                            <Search className="size-4" />
                            {t('Check')}
                        </Button>
                    </form>
                    {check && (
                        <p className="flex flex-wrap items-center gap-2 text-sm">
                            {check.suppressed ? <ToneBadge tone="danger">{t('on the list')}</ToneBadge> : <ToneBadge tone="success">{t('not on the list')}</ToneBadge>}
                            <span className="font-medium">{check.email}</span>
                            <span className="font-mono text-xs text-muted-foreground">{check.fingerprint}</span>
                            {check.suppressed && <span className="text-muted-foreground">{check.can_come_back ? t('The person can come back by subscribing and confirming.') : t('Blocked until you remove it.')}</span>}
                        </p>
                    )}
                </CardContent>
            </Card>

            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Fingerprint')}</TableHead>
                            <TableHead>{t('Reason')}</TableHead>
                            <TableHead className="hidden md:table-cell">{t('Note')}</TableHead>
                            <TableHead className="hidden lg:table-cell">{t('Added')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {entries.data.length === 0 && <EmptyRow colSpan={5} title={t('The list is empty')} description={t('It fills by itself when someone is erased or complains.')} />}
                        {entries.data.map((entry) => (
                            <TableRow key={entry.id} className={check?.fingerprint === entry.fingerprint ? 'bg-muted/60' : undefined}>
                                <TableCell className="font-mono text-xs">{entry.fingerprint}</TableCell>
                                <TableCell>{t(reasons[entry.reason] ?? entry.reason)}</TableCell>
                                <TableCell className="hidden max-w-xs truncate text-muted-foreground md:table-cell">{entry.note ?? '—'}</TableCell>
                                <TableCell className="hidden text-muted-foreground lg:table-cell">
                                    <DateTime value={entry.created_at} /> {entry.added_by && <>· {entry.added_by}</>}
                                </TableCell>
                                <TableCell>
                                    <Button variant="ghost" size="icon" className="size-8 text-destructive" aria-label={t('Remove')} onClick={() => setRemoving(entry)}>
                                        <Trash2 className="size-4" />
                                    </Button>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>
            <TablePagination page={entries} />

            <ComingBack reasons={comingBack} />

            {adding && <AddDialog open onOpenChange={setAdding} comingBack={comingBack} />}
            <Confirm
                open={removing !== null}
                onOpenChange={(open) => !open && setRemoving(null)}
                title={t('Remove from the suppression list?')}
                description={t('The address can be added and imported again. Do this only if the person asked for it.')}
                confirmLabel={t('Remove')}
                destructive
                onConfirm={() => removing && router.delete(`/suppression/${removing.id}`, { preserveScroll: true, onFinish: () => setRemoving(null) })}
            />
        </Page>
    );
}
