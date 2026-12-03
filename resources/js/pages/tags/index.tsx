import { router, useForm } from '@inertiajs/react';
import { MoreHorizontal, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow, SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { ToneBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import type { Paginated } from '@/types';

interface Tag {
    id: string;
    name: string;
    is_testing: boolean;
    is_public: boolean;
    subscribers_count: number;
    created_at: string | null;
}

function TagDialog({ tag, open, onOpenChange }: { tag: Tag | null; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ name: tag?.name ?? '', is_testing: tag?.is_testing ?? false, is_public: tag?.is_public ?? false });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (tag) {
            form.put(`/tags/${tag.id}`, options);
        } else {
            form.post('/tags', options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{tag ? t('Edit tag') : t('New tag')}</DialogTitle>
                        <DialogDescription>{t('Tags group subscribers and decide who receives a message.')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('Name')} htmlFor="tag-name" error={form.errors.name}>
                        <Input id="tag-name" autoFocus required maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                    </Field>
                    <div className="flex items-start justify-between gap-4 rounded-lg border p-3">
                        <div className="space-y-1">
                            <label htmlFor="tag-testing" className="text-sm font-medium">
                                {t('Testing tag')}
                            </label>
                            <p className="text-xs text-muted-foreground">{t('Messages sent only to testing tags are left out of the statistics.')}</p>
                        </div>
                        <Switch id="tag-testing" checked={form.data.is_testing} onCheckedChange={(checked) => form.setData((data) => ({ ...data, is_testing: checked, is_public: checked ? false : data.is_public }))} />
                    </div>
                    <div className="flex items-start justify-between gap-4 rounded-lg border p-3">
                        <div className="space-y-1">
                            <label htmlFor="tag-public" className="text-sm font-medium">
                                {t('Topic people can choose')}
                            </label>
                            <p className="text-xs text-muted-foreground">{t('Shown with this name on the sign-up form and in the preferences of each subscriber, who can add or remove it themselves.')}</p>
                        </div>
                        <Switch id="tag-public" checked={form.data.is_public} disabled={form.data.is_testing} onCheckedChange={(checked) => form.setData('is_public', checked)} />
                    </div>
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

export default function TagsIndex({ tags, filters }: { tags: Paginated<Tag>; filters: { search: string } }) {
    const viewer = useViewer();
    const [editing, setEditing] = useState<Tag | null | undefined>(undefined);
    const [deleting, setDeleting] = useState<Tag | null>(null);

    return (
        <Page
            title={t('Tags')}
            description={t('Group subscribers and target messages.')}
            actions={
                <Button onClick={() => setEditing(null)}>
                    <Plus className="size-4" />
                    {t('New tag')}
                </Button>
            }
        >
            <Toolbar>
                <SearchInput value={filters.search} />
            </Toolbar>
            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Name')}</TableHead>
                            <TableHead className="text-right">{t('Subscribers')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {tags.data.length === 0 && (
                            <EmptyRow
                                colSpan={3}
                                title={filters.search ? t('Nothing found.') : t('No tags yet')}
                                description={filters.search ? undefined : t('Create a tag, then assign it to subscribers to send to part of your audience.')}
                            />
                        )}
                        {tags.data.map((tag) => (
                            <TableRow key={tag.id}>
                                <TableCell className="font-medium">
                                    <span className="mr-2">{tag.name}</span>
                                    {tag.is_testing && <ToneBadge tone="warning">{t('testing')}</ToneBadge>}
                                    {tag.is_public && <ToneBadge tone="info">{t('topic')}</ToneBadge>}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">{viewer.number(tag.subscribers_count)}</TableCell>
                                <TableCell>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="ghost" size="icon" className="size-8" aria-label={t('Actions')}>
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem onClick={() => setEditing(tag)}>{t('Edit')}</DropdownMenuItem>
                                            <DropdownMenuItem onClick={() => router.get('/subscribers', { tag: tag.id })}>{t('View subscribers')}</DropdownMenuItem>
                                            <DropdownMenuItem variant="destructive" onClick={() => setDeleting(tag)}>
                                                {t('Delete')}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>
            <TablePagination page={tags} />

            {editing !== undefined && <TagDialog key={editing?.id ?? 'new'} tag={editing} open onOpenChange={(open) => !open && setEditing(undefined)} />}
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete tag')}
                description={t('":name" will be removed from every subscriber and message. Subscribers are not deleted.', { name: deleting?.name })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/tags/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
