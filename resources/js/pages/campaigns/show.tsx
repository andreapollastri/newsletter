import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Confirm } from '@/components/confirm';
import { DateTime } from '@/components/date-time';
import { MessagesTable, type MessageRow } from '@/components/messages-table';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import { CampaignDialog, type Campaign } from './index';

export default function CampaignShow({ campaign, messages }: { campaign: Campaign; messages: MessageRow[] }) {
    const viewer = useViewer();
    const [editing, setEditing] = useState(false);
    const [deleting, setDeleting] = useState(false);

    return (
        <Page
            title={campaign.name}
            description={
                <>
                    {campaign.description && <span className="mb-1 block">{campaign.description}</span>}
                    <span className="text-xs">
                        {campaign.owner} · <DateTime value={campaign.created_at} />
                    </span>
                </>
            }
            actions={
                <>
                    <Button variant="outline" asChild>
                        <Link href="/campaigns">
                            <ArrowLeft className="size-4" />
                            {t('Campaigns')}
                        </Link>
                    </Button>
                    {viewer.can('campaigns.update') && (
                        <Button variant="outline" onClick={() => setEditing(true)}>
                            <Pencil className="size-4" />
                            {t('Edit')}
                        </Button>
                    )}
                    {viewer.can('campaigns.delete') && (
                        <Button variant="outline" className="text-destructive" onClick={() => setDeleting(true)}>
                            <Trash2 className="size-4" />
                            {t('Delete')}
                        </Button>
                    )}
                    {viewer.can('messages.create') && (
                        <Button asChild>
                            <Link href={`/messages/create?campaign=${campaign.id}`}>
                                <Plus className="size-4" />
                                {t('New message')}
                            </Link>
                        </Button>
                    )}
                </>
            }
        >
            <MessagesTable messages={messages} showCampaign={false} empty={{ title: t('No messages yet'), description: t('Write the first message of this campaign.') }} />

            {editing && <CampaignDialog campaign={campaign} open onOpenChange={setEditing} />}
            <Confirm
                open={deleting}
                onOpenChange={setDeleting}
                title={t('Delete campaign')}
                description={t('":name" and its messages will no longer be listed.', { name: campaign.name })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => router.delete(`/campaigns/${campaign.id}`)}
            />
        </Page>
    );
}
