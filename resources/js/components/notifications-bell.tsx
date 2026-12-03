import { Link, usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { useViewer } from '@/hooks/use-viewer';
import { request } from '@/lib/http';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Notice {
    id: string;
    title: string;
    body: string | null;
    status: string;
    url: string | null;
    read: boolean;
    at: string | null;
}

const dot: Record<string, string> = { success: 'bg-success', warning: 'bg-warning', danger: 'bg-destructive', info: 'bg-chart-1' };

export function NotificationsBell() {
    const shared = usePage().props.unreadNotifications;
    const viewer = useViewer();
    const [open, setOpen] = useState(false);
    const [unread, setUnread] = useState(shared);
    const [notices, setNotices] = useState<Notice[] | null>(null);

    useEffect(() => setUnread(shared), [shared]);

    useEffect(() => {
        if (!open) {
            return;
        }
        request<{ unread: number; notifications: Notice[] }>('/notifications').then((data) => {
            setNotices(data.notifications);
            if (data.unread > 0) {
                request('/notifications/read', { method: 'POST' }).then(() => setUnread(0));
            }
        });
    }, [open]);

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button variant="ghost" size="icon" className="relative size-8" aria-label={t('Notifications')}>
                    <Bell className="size-4" />
                    {unread > 0 && (
                        <span className="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] font-semibold text-primary-foreground">
                            {unread > 9 ? '9+' : unread}
                        </span>
                    )}
                </Button>
            </PopoverTrigger>
            <PopoverContent align="end" className="flex max-h-[min(32rem,var(--radix-popover-content-available-height))] w-[min(22rem,calc(100vw-1.5rem))] flex-col overflow-hidden p-0">
                <div className="shrink-0 border-b px-4 py-3 text-sm font-semibold">{t('Notifications')}</div>
                {/* A plain scrolling box: the list never grows past the popover, however many notices or how long. */}
                <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                    {notices === null && <p className="px-4 py-6 text-sm text-muted-foreground">{t('Loading…')}</p>}
                    {notices?.length === 0 && <p className="px-4 py-6 text-sm text-muted-foreground">{t('Nothing new.')}</p>}
                    {notices?.map((notice) => {
                        const body = (
                            <div className="flex gap-3 px-4 py-3">
                                <span className={cn('mt-1.5 size-2 shrink-0 rounded-full', dot[notice.status] ?? dot.info, notice.read && 'opacity-30')} />
                                <div className="min-w-0 space-y-0.5">
                                    <p className="text-sm font-medium wrap-anywhere">{notice.title}</p>
                                    {notice.body && <p className="text-sm text-muted-foreground wrap-anywhere">{notice.body}</p>}
                                    <p className="text-xs text-muted-foreground">{viewer.relative(notice.at)}</p>
                                </div>
                            </div>
                        );

                        return notice.url ? (
                            <Link key={notice.id} href={notice.url} className="block border-b last:border-0 hover:bg-accent/50" onClick={() => setOpen(false)}>
                                {body}
                            </Link>
                        ) : (
                            <div key={notice.id} className="border-b last:border-0">
                                {body}
                            </div>
                        );
                    })}
                </div>
            </PopoverContent>
        </Popover>
    );
}
