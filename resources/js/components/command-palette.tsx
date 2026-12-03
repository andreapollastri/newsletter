import { router } from '@inertiajs/react';
import { FileCode2, FilePlus2, Filter, Megaphone, Search, Send, Tag, UserRoundPlus, Users, UsersRound, Workflow, type LucideIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { CommandDialog, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList, CommandSeparator } from '@/components/ui/command';
import { Kbd } from '@/components/ui/kbd';
import { useViewer } from '@/hooks/use-viewer';
import { request } from '@/lib/http';
import { msg, t } from '@/lib/i18n';
import { navigation } from '@/lib/navigation';

interface Result {
    id: string;
    title: string;
    subtitle: string | null;
    status: string | null;
    href: string;
}

interface ResultGroup {
    type: string;
    items: Result[];
}

// The kinds of record the server looks into (app/Support/GlobalSearch.php): each only for who may see it.
const kinds: Record<string, [string, LucideIcon]> = {
    subscribers: [msg('Subscribers'), UsersRound],
    messages: [msg('Messages'), Send],
    campaigns: [msg('Campaigns'), Megaphone],
    automations: [msg('Automations'), Workflow],
    templates: [msg('Templates'), FileCode2],
    segments: [msg('Segments'), Filter],
    tags: [msg('Tags'), Tag],
    users: [msg('Users'), Users],
};

/** What a record is in, said in a word next to it: the state of a message, of a subscriber, of an automation. */
const states: Record<string, string> = {
    draft: msg('Draft'),
    ready: msg('Ready'),
    sending: msg('Sending'),
    paused: msg('Paused'),
    sent: msg('Sent'),
    pending: msg('Pending'),
    confirmed: msg('Confirmed'),
    unsubscribed: msg('Unsubscribed'),
    bounced: msg('Bounced'),
    active: msg('Switched on'),
};

/**
 * ⌘K / Ctrl+K: go anywhere the viewer is allowed to go — pages, actions and, as they type, the
 * records that match: a subscriber, a message, a campaign… The server only answers with what the
 * viewer may see; pages and actions are filtered here with the same permissions as the menu.
 */
export function CommandPalette() {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<{ query: string; groups: ResultGroup[] }>({ query: '', groups: [] });
    const viewer = useViewer();
    const needle = query.trim().toLowerCase();
    const searching = needle.length >= 2 && found.query !== needle;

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

    // Records are asked for a moment after the last key; an answer that arrives late is dropped.
    useEffect(() => {
        if (needle.length < 2) {
            return;
        }
        let stale = false;
        const timer = setTimeout(() => {
            request<{ groups: ResultGroup[] }>(`/search?q=${encodeURIComponent(needle)}`)
                .then((data) => !stale && setFound({ query: needle, groups: data.groups }))
                .catch(() => !stale && setFound({ query: needle, groups: [] }));
        }, 200);

        return () => {
            stale = true;
            clearTimeout(timer);
        };
    }, [needle]);

    // Closed in any way — a choice, Escape, a click outside — the field starts empty the next time.
    const toggle = (next: boolean) => {
        setOpen(next);
        if (!next) {
            setQuery('');
        }
    };

    const go = (href: string) => {
        toggle(false);
        router.visit(href);
    };

    const matches = (...texts: string[]) => needle === '' || texts.some((text) => text.toLowerCase().includes(needle));
    const actions = [
        { title: t('New message'), href: '/messages/create', icon: FilePlus2, allowed: viewer.can('messages.create') },
        { title: t('New subscriber'), href: '/subscribers?new=1', icon: UserRoundPlus, allowed: viewer.can('subscribers.create') },
    ].filter((action) => action.allowed && matches(action.title));
    const pages = navigation
        .map((group) => ({ label: t(group.label), items: group.items.filter((item) => (!item.permission || viewer.can(item.permission)) && matches(t(item.title), t(group.label))) }))
        .filter((group) => group.items.length > 0);
    const account = [
        { title: t('Profile'), href: '/account/profile' },
        { title: t('Security'), href: '/account/security' },
    ].filter((item) => matches(item.title, t('Account')));
    const records = needle.length >= 2 && found.query === needle ? found.groups : [];
    const nothing = actions.length === 0 && pages.length === 0 && account.length === 0 && records.length === 0 && !searching;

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
            {/* Filtering is done here, not by the list: the records come already chosen by the server. */}
            <CommandDialog open={open} onOpenChange={toggle} title={t('Go to…')} description={t('Search pages, actions and records')} shouldFilter={false}>
                <CommandInput placeholder={t('Search pages, actions and records')} value={query} onValueChange={setQuery} />
                <CommandList>
                    {nothing && <CommandEmpty>{t('Nothing found.')}</CommandEmpty>}
                    {actions.length > 0 && (
                        <CommandGroup heading={t('Actions')}>
                            {actions.map((action) => (
                                <CommandItem key={action.href} value={`action ${action.href}`} onSelect={() => go(action.href)}>
                                    <action.icon />
                                    {action.title}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                    )}
                    {actions.length > 0 && pages.length > 0 && <CommandSeparator />}
                    {pages.map((group) => (
                        <CommandGroup key={group.label} heading={group.label}>
                            {group.items.map((item) => (
                                <CommandItem key={item.href} value={`page ${item.href}`} onSelect={() => go(item.href)}>
                                    <item.icon />
                                    {t(item.title)}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                    ))}
                    {account.length > 0 && (
                        <CommandGroup heading={t('Account')}>
                            {account.map((item) => (
                                <CommandItem key={item.href} value={`page ${item.href}`} onSelect={() => go(item.href)}>
                                    {item.title}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                    )}
                    {records.map((group) => {
                        const [label, Icon] = kinds[group.type] ?? [group.type, Search];

                        return (
                            <CommandGroup key={group.type} heading={t(label)}>
                                {group.items.map((item) => (
                                    <CommandItem key={item.id} value={`${group.type} ${item.id}`} onSelect={() => go(item.href)}>
                                        <Icon />
                                        <span className="min-w-0 flex-1 truncate">
                                            {item.title}
                                            {item.subtitle && <span className="ml-2 text-muted-foreground">{item.subtitle}</span>}
                                        </span>
                                        {item.status && states[item.status] && <span className="shrink-0 text-xs text-muted-foreground">{t(states[item.status])}</span>}
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        );
                    })}
                    {searching && <p className="px-4 py-3 text-sm text-muted-foreground">{t('Searching…')}</p>}
                </CommandList>
            </CommandDialog>
        </>
    );
}
