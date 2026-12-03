import { Monitor, Smartphone } from 'lucide-react';
import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * Shows an email in a sandboxed frame, at desktop or phone width.
 */
export function EmailFrame({ src, srcDoc, className }: { src?: string; srcDoc?: string; className?: string }) {
    return <iframe title={t('Email preview')} src={src} srcDoc={srcDoc} sandbox="" className={cn('h-full w-full bg-white', className)} />;
}

export function EmailPreviewDialog({ src, open, onOpenChange, title }: { src: string; open: boolean; onOpenChange: (open: boolean) => void; title: string }) {
    const [device, setDevice] = useState('desktop');

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex h-[88vh] flex-col gap-4 sm:max-w-5xl">
                <DialogHeader className="flex-row items-center justify-between gap-4 pr-8">
                    <div className="space-y-1 text-left">
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>{t('As a recipient sees it, with your name and address in place of the placeholders.')}</DialogDescription>
                    </div>
                    <Tabs value={device} onValueChange={setDevice}>
                        <TabsList>
                            <TabsTrigger value="desktop" aria-label={t('Desktop')}>
                                <Monitor className="size-4" />
                            </TabsTrigger>
                            <TabsTrigger value="mobile" aria-label={t('Phone')}>
                                <Smartphone className="size-4" />
                            </TabsTrigger>
                        </TabsList>
                    </Tabs>
                </DialogHeader>
                <div className="flex min-h-0 flex-1 justify-center overflow-hidden rounded-md border bg-muted/40">
                    <EmailFrame src={open ? src : undefined} className={device === 'mobile' ? 'max-w-[390px] border-x' : undefined} />
                </div>
            </DialogContent>
        </Dialog>
    );
}
