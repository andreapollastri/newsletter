import { Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { EmptyRow } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { AutomationStatus } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';

interface AutomationRow {
    id: number;
    name: string;
    status: string;
    trigger: string;
    tag: string | null;
    event: string | null;
    inactive_days: number | null;
    steps: number;
    emails: number;
    inside: number;
    finished: number;
    updated_at: string | null;
}

export default function AutomationsIndex({ automations, can }: { automations: AutomationRow[]; can: { manage: boolean; activate: boolean } }) {
    const viewer = useViewer();

    return (
        <Page
            title={t('Automations')}
            description={t('Sequences people go through on their own: a welcome series when they confirm, a follow-up when they receive a tag or when another system says something happened. Steps send emails, wait, change tags and call webhooks.')}
            actions={
                can.manage && (
                    <Button asChild>
                        <Link href="/automations/create">
                            <Plus className="size-4" />
                            {t('New automation')}
                        </Link>
                    </Button>
                )
            }
        >
            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Automation')}</TableHead>
                            <TableHead>{t('Status')}</TableHead>
                            <TableHead className="hidden text-right md:table-cell">{t('Emails')}</TableHead>
                            <TableHead className="text-right">{t('Inside now')}</TableHead>
                            <TableHead className="hidden text-right md:table-cell">{t('Finished')}</TableHead>
                            <TableHead className="hidden lg:table-cell">{t('Changed')}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {automations.length === 0 && (
                            <EmptyRow colSpan={6} title={t('No automations yet')} description={t('For example: a welcome email as soon as somebody confirms, and a second one three days later.')} />
                        )}
                        {automations.map((automation) => (
                            <TableRow key={automation.id}>
                                <TableCell>
                                    <Link href={`/automations/${automation.id}/edit`} className="font-medium hover:underline">
                                        {automation.name}
                                    </Link>
                                    <p className="max-w-md truncate text-xs text-muted-foreground">
                                        {automation.trigger === 'tag_added'
                                            ? t('Starts when somebody receives the tag :tag', { tag: automation.tag ?? '—' })
                                            : automation.trigger === 'event'
                                              ? t('Starts when the event :event arrives', { event: automation.event ?? '—' })
                                              : automation.trigger === 'inactive'
                                                ? t('Starts when somebody has not opened anything for :days days', { days: automation.inactive_days ?? '—' })
                                                : t('Starts when somebody confirms their subscription')}
                                    </p>
                                </TableCell>
                                <TableCell>
                                    <AutomationStatus status={automation.status} />
                                </TableCell>
                                <TableCell className="hidden text-right tabular-nums md:table-cell">{viewer.number(automation.emails)}</TableCell>
                                <TableCell className="text-right tabular-nums">{viewer.number(automation.inside)}</TableCell>
                                <TableCell className="hidden text-right tabular-nums md:table-cell">{viewer.number(automation.finished)}</TableCell>
                                <TableCell className="hidden text-muted-foreground lg:table-cell">
                                    <DateTime value={automation.updated_at} relative />
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>
        </Page>
    );
}
