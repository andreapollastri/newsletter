import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { SubscriberStatus, ToneBadge } from '@/components/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import type { TagOption } from '@/types';
import { SubscriberDialog, type Subscriber } from './index';

interface Send {
    id: string;
    message_id: string;
    subject: string | null;
    sent_at: string | null;
    failed_at: string | null;
    error: string | null;
    opens: number;
    clicks: number;
}

export default function SubscriberShow({ subscriber, tags, sends }: { subscriber: Subscriber & { unsubscribed_at: string | null; unsubscribed_from: string | null }; tags: TagOption[]; sends: Send[] }) {
    const viewer = useViewer();
    const [editing, setEditing] = useState(false);
    const [deleting, setDeleting] = useState(false);

    return (
        <Page
            title={subscriber.email}
            description={subscriber.name ?? undefined}
            actions={
                <>
                    <Button variant="outline" asChild>
                        <Link href="/subscribers">
                            <ArrowLeft className="size-4" />
                            {t('Subscribers')}
                        </Link>
                    </Button>
                    {viewer.can('subscribers.update') && (
                        <Button variant="outline" onClick={() => setEditing(true)}>
                            <Pencil className="size-4" />
                            {t('Edit')}
                        </Button>
                    )}
                    {viewer.can('subscribers.delete') && (
                        <Button variant="outline" className="text-destructive" onClick={() => setDeleting(true)}>
                            <Trash2 className="size-4" />
                            {t('Delete')}
                        </Button>
                    )}
                </>
            }
        >
            <div className="grid gap-4 lg:grid-cols-3">
                <Card className="lg:col-span-1">
                    <CardHeader>
                        <CardTitle>{t('Details')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid gap-3 text-sm">
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Status')}</dt>
                                <dd>
                                    <SubscriberStatus status={subscriber.status} />
                                </dd>
                            </div>
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Added')}</dt>
                                <dd>
                                    <DateTime value={subscriber.created_at} />
                                </dd>
                            </div>
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Confirmed')}</dt>
                                <dd>
                                    <DateTime value={subscriber.confirmed_at} />
                                </dd>
                            </div>
                            {subscriber.unsubscribed_at && (
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-muted-foreground">{t('Unsubscribed')}</dt>
                                    <dd className="text-right">
                                        <DateTime value={subscriber.unsubscribed_at} />
                                        {subscriber.unsubscribed_from && <p className="text-xs text-muted-foreground">{subscriber.unsubscribed_from}</p>}
                                    </dd>
                                </div>
                            )}
                            <div className="grid gap-2">
                                <dt className="text-muted-foreground">{t('Tags')}</dt>
                                <dd className="flex flex-wrap gap-1">
                                    {subscriber.tags.length === 0 && <span className="text-muted-foreground">—</span>}
                                    {subscriber.tags.map((tag) => (
                                        <Badge key={tag.id} variant="secondary">
                                            {tag.name}
                                        </Badge>
                                    ))}
                                </dd>
                            </div>
                        </dl>
                    </CardContent>
                </Card>

                <Card className="overflow-hidden lg:col-span-2">
                    <CardHeader>
                        <CardTitle>{t('Messages received')}</CardTitle>
                    </CardHeader>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Message')}</TableHead>
                                <TableHead>{t('Sent')}</TableHead>
                                <TableHead className="text-right">{t('Opens')}</TableHead>
                                <TableHead className="text-right">{t('Clicks')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {sends.length === 0 && <EmptyRow colSpan={4} title={t('No message has been sent to this person yet.')} />}
                            {sends.map((send) => (
                                <TableRow key={send.id}>
                                    <TableCell className="font-medium">
                                        {viewer.can('messages.view-sent') ? (
                                            <Link href={`/messages/${send.message_id}`} className="hover:underline">
                                                {send.subject}
                                            </Link>
                                        ) : (
                                            send.subject
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {send.failed_at ? (
                                            <span title={send.error ?? undefined}>
                                                <ToneBadge tone="danger">{t('failed')}</ToneBadge>
                                            </span>
                                        ) : send.sent_at ? (
                                            <DateTime value={send.sent_at} />
                                        ) : (
                                            <ToneBadge tone="warning">{t('queued')}</ToneBadge>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">{send.opens}</TableCell>
                                    <TableCell className="text-right tabular-nums">{send.clicks}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
            </div>

            {editing && <SubscriberDialog subscriber={subscriber} tags={tags} open onOpenChange={setEditing} />}
            <Confirm
                open={deleting}
                onOpenChange={setDeleting}
                title={t('Delete subscriber')}
                description={t(':email will no longer receive messages. Past statistics are kept.', { email: subscriber.email })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => router.delete(`/subscribers/${subscriber.id}`)}
            />
        </Page>
    );
}
