import { Link, router, useForm } from '@inertiajs/react';
import { MoreHorizontal, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow, SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import type { Paginated } from '@/types';

export interface Campaign {
    id: string;
    name: string;
    slug: string | null;
    description: string | null;
    owner: string | null;
    messages_count?: number;
    created_at: string | null;
}

export function CampaignDialog({ campaign, open, onOpenChange }: { campaign: Campaign | null; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ name: campaign?.name ?? '', slug: campaign?.slug ?? '', description: campaign?.description ?? '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (campaign) {
            form.put(`/campaigns/${campaign.id}`, options);
        } else {
            form.post('/campaigns', options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{campaign ? t('Edit campaign') : t('New campaign')}</DialogTitle>
                        <DialogDescription>{t('A campaign groups the messages of one newsletter or one initiative.')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('Name')} htmlFor="campaign-name" error={form.errors.name}>
                        <Input id="campaign-name" autoFocus required maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                    </Field>
                    <Field label={t('Slug')} htmlFor="campaign-slug" error={form.errors.slug} hint={t('Used in tracking links (utm_campaign). Leave empty to derive it from the name.')}>
                        <Input id="campaign-slug" maxLength={255} value={form.data.slug} onChange={(event) => form.setData('slug', event.target.value)} />
                    </Field>
                    <Field label={t('Description')} htmlFor="campaign-description" error={form.errors.description}>
                        <Textarea id="campaign-description" rows={3} value={form.data.description} onChange={(event) => form.setData('description', event.target.value)} />
                    </Field>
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

export default function CampaignsIndex({ campaigns, filters }: { campaigns: Paginated<Campaign>; filters: { search: string } }) {
    const viewer = useViewer();
    const [editing, setEditing] = useState<Campaign | null | undefined>(undefined);
    const [deleting, setDeleting] = useState<Campaign | null>(null);

    return (
        <Page
            title={t('Campaigns')}
            description={t('Each campaign collects its messages and their results.')}
            actions={
                viewer.can('campaigns.create') && (
                    <Button onClick={() => setEditing(null)}>
                        <Plus className="size-4" />
                        {t('New campaign')}
                    </Button>
                )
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
                            <TableHead className="hidden md:table-cell">{t('Owner')}</TableHead>
                            <TableHead className="text-right">{t('Messages')}</TableHead>
                            <TableHead className="hidden md:table-cell">{t('Created')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {campaigns.data.length === 0 && (
                            <EmptyRow
                                colSpan={5}
                                title={filters.search ? t('Nothing found.') : t('No campaigns yet')}
                                description={filters.search ? undefined : t('Create a campaign, then write its first message.')}
                            />
                        )}
                        {campaigns.data.map((campaign) => (
                            <TableRow key={campaign.id}>
                                <TableCell>
                                    <Link href={`/campaigns/${campaign.id}`} className="font-medium hover:underline">
                                        {campaign.name}
                                    </Link>
                                    {campaign.description && <p className="max-w-md truncate text-xs text-muted-foreground">{campaign.description}</p>}
                                </TableCell>
                                <TableCell className="hidden text-muted-foreground md:table-cell">{campaign.owner ?? '—'}</TableCell>
                                <TableCell className="text-right tabular-nums">{campaign.messages_count}</TableCell>
                                <TableCell className="hidden text-muted-foreground md:table-cell">
                                    <DateTime value={campaign.created_at} />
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
                                                <Link href={`/campaigns/${campaign.id}`}>{t('View')}</Link>
                                            </DropdownMenuItem>
                                            {viewer.can('campaigns.update') && <DropdownMenuItem onClick={() => setEditing(campaign)}>{t('Edit')}</DropdownMenuItem>}
                                            {viewer.can('campaigns.delete') && (
                                                <DropdownMenuItem variant="destructive" onClick={() => setDeleting(campaign)}>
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
            <TablePagination page={campaigns} />

            {editing !== undefined && <CampaignDialog key={editing?.id ?? 'new'} campaign={editing} open onOpenChange={(open) => !open && setEditing(undefined)} />}
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete campaign')}
                description={t('":name" and its messages will no longer be listed.', { name: deleting?.name })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/campaigns/${deleting.id}`, { onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
