import { router } from '@inertiajs/react';
import { FilePlus2, Search, UserRoundPlus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { CommandDialog, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList, CommandSeparator } from '@/components/ui/command';
import { Kbd } from '@/components/ui/kbd';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import { navigation } from '@/lib/navigation';

/**
 * ⌘K / Ctrl+K: go anywhere the viewer is allowed to go.
 */
export function CommandPalette() {
    const [open, setOpen] = useState(false);
    const viewer = useViewer();

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (event.key.toLowerCase() === 'k' && (event.metaKey || event.ctrlKey)) {
                event.preventDefault();
                setOpen((value) => !value);
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const go = (href: string) => {
        setOpen(false);
        router.visit(href);
    };

    return (
        <>
            <Button variant="outline" size="sm" className="hidden h-8 w-56 justify-between text-muted-foreground md:flex" onClick={() => setOpen(true)}>
                <span className="flex items-center gap-2">
                    <Search className="size-4" />
                    {t('Search…')}
                </span>
                <Kbd>⌘K</Kbd>
            </Button>
            <Button variant="ghost" size="icon" className="size-8 md:hidden" onClick={() => setOpen(true)} aria-label={t('Search…')}>
                <Search className="size-4" />
            </Button>
            <CommandDialog open={open} onOpenChange={setOpen} title={t('Go to…')} description={t('Search pages and actions')}>
                <CommandInput placeholder={t('Search pages and actions')} />
                <CommandList>
                    <CommandEmpty>{t('Nothing found.')}</CommandEmpty>
                    <CommandGroup heading={t('Actions')}>
                        {viewer.can('messages.create') && (
                            <CommandItem onSelect={() => go('/messages/create')}>
                                <FilePlus2 />
                                {t('New message')}
                            </CommandItem>
                        )}
                        {viewer.can('subscribers.create') && (
                            <CommandItem onSelect={() => go('/subscribers?new=1')}>
                                <UserRoundPlus />
                                {t('New subscriber')}
                            </CommandItem>
                        )}
                    </CommandGroup>
                    <CommandSeparator />
                    {navigation.map((group) => {
                        const items = group.items.filter((item) => !item.permission || viewer.can(item.permission));

                        return items.length === 0 ? null : (
                            <CommandGroup key={group.label} heading={t(group.label)}>
                                {items.map((item) => (
                                    <CommandItem key={item.href} onSelect={() => go(item.href)}>
                                        <item.icon />
                                        {t(item.title)}
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        );
                    })}
                    <CommandGroup heading={t('Account')}>
                        <CommandItem onSelect={() => go('/account/profile')}>{t('Profile')}</CommandItem>
                        <CommandItem onSelect={() => go('/account/security')}>{t('Security')}</CommandItem>
                    </CommandGroup>
                </CommandList>
            </CommandDialog>
        </>
    );
}
