import { Link, router } from '@inertiajs/react';
import { FileCode2, LayoutTemplate, MoreHorizontal, Plus } from 'lucide-react';
import { useState } from 'react';
import { Confirm } from '@/components/confirm';
import { SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { ToneBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import type { Paginated } from '@/types';

interface Template {
    id: string;
    name: string;
    messages_count: number;
    has_body: boolean;
    has_unsubscribe: boolean;
    size: number;
    updated_at: string | null;
}

export default function TemplatesIndex({ templates, filters }: { templates: Paginated<Template>; filters: { search: string } }) {
    const viewer = useViewer();
    const manage = viewer.can('templates.manage');
    const [deleting, setDeleting] = useState<Template | null>(null);

    return (
        <Page
            title={t('Templates')}
            description={t('The HTML frame of your emails. The content of each message replaces {{body}}.')}
            actions={
                manage && (
                    <>
                        <Button variant="outline" asChild>
                            <Link href="/templates/starters">
                                <LayoutTemplate className="size-4" />
                                {t('Start from a template')}
                            </Link>
                        </Button>
                        <Button asChild>
                            <Link href="/templates/create">
                                <Plus className="size-4" />
                                {t('New template')}
                            </Link>
                        </Button>
                    </>
                )
            }
        >
            <Toolbar>
                <SearchInput value={filters.search} />
            </Toolbar>

            {templates.data.length === 0 ? (
                <Card className="items-center py-14 text-center">
                    <FileCode2 className="size-8 text-muted-foreground" />
                    <div>
                        <p className="text-sm font-medium">{filters.search ? t('Nothing found.') : t('No templates yet')}</p>
                        {!filters.search && <p className="mt-1 text-sm text-muted-foreground">{t('Start from the built-in layout and make it yours.')}</p>}
                    </div>
                </Card>
            ) : (
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    {templates.data.map((template) => (
                        <Card key={template.id} className="gap-3">
                            <CardHeader>
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0 space-y-1">
                                        <CardTitle className="truncate text-base">
                                            {manage ? (
                                                <Link href={`/templates/${template.id}/edit`} className="hover:underline">
                                                    {template.name}
                                                </Link>
                                            ) : (
                                                template.name
                                            )}
                                        </CardTitle>
                                        <CardDescription>
                                            {t('Used by :count messages', { count: template.messages_count })} · {(template.size / 1024).toFixed(1)} KB
                                        </CardDescription>
                                    </div>
                                    {manage && (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button variant="ghost" size="icon" className="-mt-1 -mr-2 size-8" aria-label={t('Actions')}>
                                                    <MoreHorizontal className="size-4" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                <DropdownMenuItem asChild>
                                                    <Link href={`/templates/${template.id}/edit`}>{t('Edit')}</Link>
                                                </DropdownMenuItem>
                                                <DropdownMenuItem onClick={() => router.post(`/templates/${template.id}/duplicate`)}>{t('Duplicate')}</DropdownMenuItem>
                                                <DropdownMenuItem variant="destructive" onClick={() => setDeleting(template)}>
                                                    {t('Delete')}
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    )}
                                </div>
                            </CardHeader>
                            <CardContent className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                {!template.has_body && <ToneBadge tone="warning">{t('no {{body}}')}</ToneBadge>}
                                {!template.has_unsubscribe && <ToneBadge tone="warning">{t('no unsubscribe link')}</ToneBadge>}
                                <span className="ml-auto">
                                    <DateTime value={template.updated_at} relative />
                                </span>
                            </CardContent>
                        </Card>
                    ))}
                </div>
            )}
            <TablePagination page={templates} />

            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete template')}
                description={
                    deleting && deleting.messages_count > 0
                        ? t('":name" is used by :count messages: they keep their content but lose the frame.', { name: deleting.name, count: deleting.messages_count })
                        : t('":name" will be deleted. This cannot be undone.', { name: deleting?.name })
                }
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/templates/${deleting.id}`, { onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
