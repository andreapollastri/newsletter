import { Link, router } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { MessageStatus, ToneBadge } from '@/components/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';

export interface MessageRow {
    id: string;
    subject: string;
    campaign: { id: string; name: string } | null;
    status: string;
    automated?: boolean;
    audience: string[];
    excluded: string[];
    emails_sent: number;
    opens: number;
    scheduled_at: string | null;
    sent_at: string | null;
    paused_at?: string | null;
    cancelled_at?: string | null;
    estimated: string | null;
    can: { view: boolean; update: boolean; delete: boolean; send: boolean; control?: boolean };
}

export function Audience({ audience, excluded }: { audience: string[]; excluded: string[] }) {
    return (
        <div className="flex flex-wrap gap-1 [&>span]:max-w-full [&>span]:whitespace-normal [&>span]:wrap-anywhere">
            {audience.length === 0 && <Badge variant="outline">{t('All subscribers')}</Badge>}
            {audience.map((name) => (
                <Badge key={name} variant="secondary">
                    {name}
                </Badge>
            ))}
            {excluded.map((name) => (
                <Badge key={`not-${name}`} variant="outline" className="text-destructive line-through">
                    {name}
                </Badge>
            ))}
        </div>
    );
}

export function MessagesTable({ messages, showCampaign = true, empty }: { messages: MessageRow[]; showCampaign?: boolean; empty: { title: string; description?: string } }) {
    const viewer = useViewer();
    const [sending, setSending] = useState<MessageRow | null>(null);
    const [deleting, setDeleting] = useState<MessageRow | null>(null);
    const href = (message: MessageRow) => (message.can.update ? `/messages/${message.id}/edit` : `/messages/${message.id}`);

    return (
        <>
            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Message')}</TableHead>
                            <TableHead className="hidden lg:table-cell">{t('Audience')}</TableHead>
                            <TableHead>{t('Status')}</TableHead>
                            <TableHead className="hidden text-right md:table-cell">{t('Emails sent')}</TableHead>
                            <TableHead className="hidden text-right md:table-cell">{t('Opens (total)')}</TableHead>
                            <TableHead className="hidden xl:table-cell">{t('When')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {messages.length === 0 && <EmptyRow colSpan={7} title={empty.title} description={empty.description} />}
                        {messages.map((message) => (
                            <TableRow key={message.id}>
                                <TableCell className="max-w-xs">
                                    <Link href={href(message)} title={message.subject} className="block truncate font-medium hover:underline">
                                        {message.subject}
                                    </Link>
                                    {showCampaign && message.campaign && <p className="text-xs text-muted-foreground">{message.campaign.name}</p>}
                                </TableCell>
                                <TableCell className="hidden lg:table-cell">
                                    <Audience audience={message.audience} excluded={message.excluded} />
                                </TableCell>
                                <TableCell>
                                    {message.automated ? <ToneBadge tone="info">{t('Automation')}</ToneBadge> : <MessageStatus status={message.status} />}
                                    {message.estimated && <p className="mt-1 text-xs text-muted-foreground">{message.estimated}</p>}
                                </TableCell>
                                <TableCell className="hidden text-right tabular-nums md:table-cell">{viewer.number(message.emails_sent)}</TableCell>
                                <TableCell className="hidden text-right tabular-nums md:table-cell">{viewer.number(message.opens)}</TableCell>
                                <TableCell className="hidden text-sm text-muted-foreground xl:table-cell">
                                    {message.sent_at ? (
                                        <>
                                            {t('Sent')} <DateTime value={message.sent_at} />
                                        </>
                                    ) : message.scheduled_at ? (
                                        <>
                                            {t('Scheduled')} <DateTime value={message.scheduled_at} />
                                        </>
                                    ) : (
                                        '—'
                                    )}
                                </TableCell>
                                <TableCell>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="ghost" size="icon" className="size-8" aria-label={t('Actions')}>
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            {message.can.update && (
                                                <DropdownMenuItem asChild>
                                                    <Link href={`/messages/${message.id}/edit`}>{t('Edit')}</Link>
                                                </DropdownMenuItem>
                                            )}
                                            {message.can.view && (
                                                <DropdownMenuItem asChild>
                                                    <Link href={`/messages/${message.id}`}>{message.automated || ['sent', 'sending', 'paused'].includes(message.status) ? t('Report') : t('View')}</Link>
                                                </DropdownMenuItem>
                                            )}
                                            {message.can.send && message.status === 'ready' && <DropdownMenuItem onClick={() => setSending(message)}>{t('Send Now')}</DropdownMenuItem>}
                                            {viewer.can('messages.create') && (
                                                <DropdownMenuItem onClick={() => router.post(`/messages/${message.id}/duplicate`)}>{t('Duplicate')}</DropdownMenuItem>
                                            )}
                                            {message.can.delete && (
                                                <>
                                                    <DropdownMenuSeparator />
                                                    <DropdownMenuItem variant="destructive" onClick={() => setDeleting(message)}>
                                                        {t('Delete')}
                                                    </DropdownMenuItem>
                                                </>
                                            )}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>

            <Confirm
                open={sending !== null}
                onOpenChange={(open) => !open && setSending(null)}
                title={t('Send Message')}
                description={t('Are you sure you want to send this message immediately?')}
                confirmLabel={t('Send Now')}
                onConfirm={() => sending && router.post(`/messages/${sending.id}/send`, {}, { onFinish: () => setSending(null) })}
            />
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete message')}
                description={t('":subject" will be deleted. This cannot be undone.', { subject: deleting?.subject })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/messages/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </>
    );
}
