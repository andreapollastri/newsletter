import { Link, router, useForm } from '@inertiajs/react';
import { Download, MoreHorizontal, Plus, Upload } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { applyFilters, EmptyRow, SearchInput, SortHeader, TablePagination, Toolbar } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { CustomFieldInput, type CustomFieldDefinition, type CustomFieldValue } from '@/components/custom-field-input';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { SubscriberStatus, subscriberStatuses } from '@/components/status-badge';
import { TagsSelect } from '@/components/tags-select';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import type { Paginated, TagOption } from '@/types';

export interface Subscriber {
    id: string;
    email: string;
    name: string | null;
    status: string;
    tags: Array<{ id: string; name: string }>;
    fields: Record<string, CustomFieldValue>;
    confirmed_at: string | null;
    created_at: string | null;
    locale: string | null;
    do_not_track: boolean;
}

export const languages: Record<string, string> = { it: 'Italiano', en: 'English', fr: 'Français', de: 'Deutsch', es: 'Español', pt: 'Português' };

interface Filters {
    search: string;
    status: string | null;
    tag: string | null;
    sort: string;
    direction: string;
}

export function SubscriberDialog({ subscriber, tags, fields, open, onOpenChange }: { subscriber: Subscriber | null; tags: TagOption[]; fields: CustomFieldDefinition[]; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({
        email: subscriber?.email ?? '',
        name: subscriber?.name ?? '',
        status: subscriber?.status ?? 'pending',
        tags: subscriber?.tags.map((tag) => tag.id) ?? [],
        // Every field is sent, so that emptying one clears it.
        fields: Object.fromEntries(fields.map((field) => [field.key, subscriber?.fields[field.key] ?? null])) as Record<string, CustomFieldValue>,
        locale: subscriber?.locale ?? null,
        do_not_track: subscriber?.do_not_track ?? false,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (subscriber) {
            form.put(`/subscribers/${subscriber.id}`, options);
        } else {
            form.post('/subscribers', options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{subscriber ? t('Edit subscriber') : t('New subscriber')}</DialogTitle>
                        <DialogDescription>{t('Only confirmed subscribers receive messages.')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('Email')} htmlFor="subscriber-email" error={form.errors.email}>
                        <Input id="subscriber-email" type="email" autoFocus required maxLength={255} value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} />
                    </Field>
                    <Field label={t('Name')} htmlFor="subscriber-name" error={form.errors.name}>
                        <Input id="subscriber-name" maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                    </Field>
                    <Field label={t('Status')} htmlFor="subscriber-status" error={form.errors.status}>
                        <Select value={form.data.status} onValueChange={(value) => form.setData('status', value)}>
                            <SelectTrigger id="subscriber-status" className="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {subscriberStatuses.map((status) => (
                                    <SelectItem key={status.value} value={status.value}>
                                        {t(status.label)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <Field label={t('Tags')} htmlFor="subscriber-tags" error={form.errors.tags}>
                        <TagsSelect id="subscriber-tags" options={tags} value={form.data.tags} onChange={(value) => form.setData('tags', value)} />
                    </Field>
                    <Field label={t('Language')} htmlFor="subscriber-locale" error={errors.locale} hint={t('For the pages and the emails this person gets about their subscription.')}>
                        <Select value={form.data.locale ?? 'none'} onValueChange={(value) => form.setData('locale', value === 'none' ? null : value)}>
                            <SelectTrigger id="subscriber-locale" className="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">{t('Not known')}</SelectItem>
                                {Object.entries(languages).map(([code, label]) => (
                                    <SelectItem key={code} value={code}>
                                        {label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <div className="flex items-start justify-between gap-4 rounded-lg border p-3">
                        <div className="space-y-1">
                            <label htmlFor="subscriber-dnt" className="text-sm font-medium">
                                {t('Do not track')}
                            </label>
                            <p className="text-xs text-muted-foreground">{t('Emails to this person carry no pixel and untouched links: their opens and clicks are not recorded.')}</p>
                        </div>
                        <Switch id="subscriber-dnt" checked={form.data.do_not_track} onCheckedChange={(checked) => form.setData('do_not_track', checked)} />
                    </div>
                    {fields.map((field) => (
                        <Field key={field.key} label={field.label} htmlFor={`subscriber-field-${field.key}`} error={errors[`fields.${field.key}`]}>
                            <CustomFieldInput
                                field={field}
                                id={`subscriber-field-${field.key}`}
                                value={form.data.fields[field.key] ?? null}
                                onChange={(value) => form.setData('fields', { ...form.data.fields, [field.key]: value })}
                            />
                        </Field>
                    ))}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function ImportDialog({ tags, open, onOpenChange }: { tags: TagOption[]; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm<{ file: File | null; tag_id: string }>({ file: null, tag_id: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/subscribers/import', { forceFormData: true, preserveScroll: true, onSuccess: () => onOpenChange(false) });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{t('Import subscribers')}</DialogTitle>
                        <DialogDescription>
                            {t('A CSV file with a header row: "email" (required), "name", "tags" (comma separated). New addresses are added as confirmed; people who unsubscribed or bounced are never resubscribed.')}
                        </DialogDescription>
                    </DialogHeader>
                    <Field label={t('CSV file')} htmlFor="import-file" error={form.errors.file}>
                        <Input id="import-file" type="file" accept=".csv,text/csv,text/plain" required onChange={(event) => form.setData('file', event.target.files?.[0] ?? null)} />
                    </Field>
                    <Field label={t('Add this tag to every row')} htmlFor="import-tag" hint={t('Optional')}>
                        <Select value={form.data.tag_id || 'none'} onValueChange={(value) => form.setData('tag_id', value === 'none' ? '' : value)}>
                            <SelectTrigger id="import-tag" className="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">{t('No tag')}</SelectItem>
                                {tags.map((tag) => (
                                    <SelectItem key={tag.id} value={tag.id}>
                                        {tag.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing || !form.data.file}>
                            {t('Import')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function SubscribersIndex({ subscribers, filters, tags, fields, counts }: { subscribers: Paginated<Subscriber>; filters: Filters; tags: TagOption[]; fields: CustomFieldDefinition[]; counts: Record<string, number> }) {
    const viewer = useViewer();
    const [editing, setEditing] = useState<Subscriber | null | undefined>(undefined);
    const [deleting, setDeleting] = useState<Subscriber | null>(null);
    const [importing, setImporting] = useState(false);
    const [selected, setSelected] = useState<string[]>([]);
    const [bulkDelete, setBulkDelete] = useState(false);
    const total = Object.values(counts).reduce((sum, value) => sum + Number(value), 0);

    useEffect(() => {
        if (new URLSearchParams(window.location.search).has('new') && viewer.can('subscribers.create')) {
            setEditing(null);
        }
    }, []);

    useEffect(() => setSelected([]), [subscribers.current_page, filters]);

    const pageIds = subscribers.data.map((subscriber) => subscriber.id);
    const allSelected = pageIds.length > 0 && pageIds.every((id) => selected.includes(id));
    const bulk = (action: string, tagId?: string) =>
        router.post('/subscribers/bulk', { action, ids: selected, tag_id: tagId }, { preserveScroll: true, onSuccess: () => setSelected([]) });
    const exportUrl = `/subscribers/export${window.location.search}`;

    return (
        <Page
            title={t('Subscribers')}
            description={t(':total people, :confirmed confirmed.', { total: viewer.number(total), confirmed: viewer.number(Number(counts.confirmed ?? 0)) })}
            actions={
                <>
                    {viewer.can('subscribers.export') && (
                        <Button variant="outline" asChild>
                            <a href={exportUrl}>
                                <Download className="size-4" />
                                {t('Export')}
                            </a>
                        </Button>
                    )}
                    {viewer.can('subscribers.import') && (
                        <Button variant="outline" onClick={() => setImporting(true)}>
                            <Upload className="size-4" />
                            {t('Import')}
                        </Button>
                    )}
                    {viewer.can('subscribers.create') && (
                        <Button onClick={() => setEditing(null)}>
                            <Plus className="size-4" />
                            {t('New subscriber')}
                        </Button>
                    )}
                </>
            }
        >
            <Toolbar>
                <SearchInput value={filters.search} placeholder={t('Search by email or name…')} />
                <Select value={filters.status ?? 'all'} onValueChange={(value) => applyFilters({ status: value === 'all' ? null : value })}>
                    <SelectTrigger className="w-44" aria-label={t('Status')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('All statuses')}</SelectItem>
                        {subscriberStatuses.map((status) => (
                            <SelectItem key={status.value} value={status.value}>
                                {t(status.label)} ({viewer.number(Number(counts[status.value] ?? 0))})
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <Select value={filters.tag ?? 'all'} onValueChange={(value) => applyFilters({ tag: value === 'all' ? null : value })}>
                    <SelectTrigger className="w-44" aria-label={t('Tag')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('All tags')}</SelectItem>
                        {tags.map((tag) => (
                            <SelectItem key={tag.id} value={tag.id}>
                                {tag.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {selected.length > 0 && (
                    <div className="ml-auto flex items-center gap-2 text-sm">
                        <span className="text-muted-foreground">{t(':count selected', { count: selected.length })}</span>
                        {viewer.can('subscribers.update') && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button variant="outline" size="sm">
                                        {t('Add tag')}
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" className="max-h-72 overflow-y-auto">
                                    {tags.map((tag) => (
                                        <DropdownMenuItem key={tag.id} onClick={() => bulk('tag', tag.id)}>
                                            {tag.name}
                                        </DropdownMenuItem>
                                    ))}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                        {viewer.can('subscribers.delete') && (
                            <Button variant="outline" size="sm" className="text-destructive" onClick={() => setBulkDelete(true)}>
                                {t('Delete')}
                            </Button>
                        )}
                    </div>
                )}
            </Toolbar>

            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-10">
                                <Checkbox
                                    checked={allSelected}
                                    onCheckedChange={(checked) => setSelected(checked === true ? [...new Set([...selected, ...pageIds])] : selected.filter((id) => !pageIds.includes(id)))}
                                    aria-label={t('Select all')}
                                />
                            </TableHead>
                            <TableHead>
                                <SortHeader column="email" sort={filters.sort} direction={filters.direction}>
                                    {t('Email')}
                                </SortHeader>
                            </TableHead>
                            <TableHead>{t('Status')}</TableHead>
                            <TableHead className="hidden lg:table-cell">{t('Tags')}</TableHead>
                            <TableHead className="hidden md:table-cell">
                                <SortHeader column="created_at" sort={filters.sort} direction={filters.direction}>
                                    {t('Added')}
                                </SortHeader>
                            </TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {subscribers.data.length === 0 && (
                            <EmptyRow
                                colSpan={6}
                                title={total === 0 ? t('No subscribers yet') : t('Nothing found.')}
                                description={total === 0 ? t('Add people one by one, import a CSV file, or share the public sign-up page.') : t('Try another search or clear the filters.')}
                            />
                        )}
                        {subscribers.data.map((subscriber) => (
                            <TableRow key={subscriber.id} data-state={selected.includes(subscriber.id) ? 'selected' : undefined}>
                                <TableCell>
                                    <Checkbox
                                        checked={selected.includes(subscriber.id)}
                                        onCheckedChange={(checked) => setSelected(checked === true ? [...selected, subscriber.id] : selected.filter((id) => id !== subscriber.id))}
                                        aria-label={t('Select :name', { name: subscriber.email })}
                                    />
                                </TableCell>
                                <TableCell>
                                    <Link href={`/subscribers/${subscriber.id}`} className="font-medium hover:underline">
                                        {subscriber.email}
                                    </Link>
                                    {subscriber.name && <p className="text-xs text-muted-foreground">{subscriber.name}</p>}
                                </TableCell>
                                <TableCell>
                                    <SubscriberStatus status={subscriber.status} />
                                </TableCell>
                                <TableCell className="hidden lg:table-cell">
                                    <div className="flex flex-wrap gap-1">
                                        {subscriber.tags.map((tag) => (
                                            <Badge key={tag.id} variant="secondary">
                                                {tag.name}
                                            </Badge>
                                        ))}
                                    </div>
                                </TableCell>
                                <TableCell className="hidden text-muted-foreground md:table-cell">
                                    <DateTime value={subscriber.created_at} />
                                </TableCell>
                                <TableCell>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="ghost" size="icon" className="size-8" aria-label={t('Actions')}>
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem asChild>
                                                <Link href={`/subscribers/${subscriber.id}`}>{t('View')}</Link>
                                            </DropdownMenuItem>
                                            {viewer.can('subscribers.update') && <DropdownMenuItem onClick={() => setEditing(subscriber)}>{t('Edit')}</DropdownMenuItem>}
                                            {viewer.can('subscribers.delete') && (
                                                <DropdownMenuItem variant="destructive" onClick={() => setDeleting(subscriber)}>
                                                    {t('Delete')}
                                                </DropdownMenuItem>
                                            )}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>
            <TablePagination page={subscribers} />

            {editing !== undefined && <SubscriberDialog key={editing?.id ?? 'new'} subscriber={editing} tags={tags} fields={fields} open onOpenChange={(open) => !open && setEditing(undefined)} />}
            {importing && <ImportDialog tags={tags} open onOpenChange={setImporting} />}
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete subscriber')}
                description={t(':email will no longer receive messages. Past statistics are kept.', { email: deleting?.email })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/subscribers/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
            <Confirm
                open={bulkDelete}
                onOpenChange={setBulkDelete}
                title={t('Delete :count subscribers?', { count: selected.length })}
                description={t('They will no longer receive messages. Past statistics are kept.')}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => {
                    bulk('delete');
                    setBulkDelete(false);
                }}
            />
        </Page>
    );
}
