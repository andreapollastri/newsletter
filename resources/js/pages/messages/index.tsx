import { Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { applyFilters, SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { MessagesTable, type MessageRow } from '@/components/messages-table';
import { Page } from '@/components/page';
import { messageStatuses } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import type { Option, Paginated } from '@/types';

export default function MessagesIndex({ messages, filters, campaigns }: { messages: Paginated<MessageRow>; filters: { search: string; status: string | null; campaign: string | null }; campaigns: Option[] }) {
    const viewer = useViewer();
    const filtered = filters.search !== '' || filters.status !== null || filters.campaign !== null;

    return (
        <Page
            title={t('Messages')}
            description={t('Drafts, scheduled sends and what already went out.')}
            actions={
                viewer.can('messages.create') && (
                    <Button asChild>
                        <Link href="/messages/create">
                            <Plus className="size-4" />
                            {t('New message')}
                        </Link>
                    </Button>
                )
            }
        >
            <Toolbar>
                <SearchInput value={filters.search} placeholder={t('Search by subject…')} />
                <Select value={filters.status ?? 'all'} onValueChange={(value) => applyFilters({ status: value === 'all' ? null : value })}>
                    <SelectTrigger className="w-40" aria-label={t('Status')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('All statuses')}</SelectItem>
                        {messageStatuses
                            .filter((status) => viewer.can('messages.view-sent') || !['sent', 'sending', 'paused'].includes(status.value))
                            .map((status) => (
                                <SelectItem key={status.value} value={status.value}>
                                    {t(status.label)}
                                </SelectItem>
                            ))}
                    </SelectContent>
                </Select>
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
            </Toolbar>
            <MessagesTable
                messages={messages.data}
                empty={
                    filtered
                        ? { title: t('Nothing found.'), description: t('Try another search or clear the filters.') }
                        : { title: t('No messages yet'), description: t('Write your first message: pick a campaign, a template and who should receive it.') }
                }
            />
            <TablePagination page={messages} />
        </Page>
    );
}
