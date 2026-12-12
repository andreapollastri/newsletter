import { Activity, AtSign, Ban, ChartLine, FileCode2, Filter, Fingerprint, Images, Palette, KeyRound, LayoutDashboard, ListPlus, Mails, Megaphone, RefreshCw, Send, Settings, ShieldCheck, Tag, Users, UsersRound, Workflow } from 'lucide-react';
import { msg } from '@/lib/i18n';
import type { NavItem } from '@/types';

export const navigation: Array<{ label: string; items: NavItem[] }> = [
    {
        label: msg('Overview'),
        items: [
            { title: msg('Dashboard'), href: '/', icon: LayoutDashboard, permission: 'dashboard.view', match: '^/$' },
            { title: msg('Reports'), href: '/reports', icon: ChartLine, permission: 'reports.view' },
        ],
    },
    {
        label: msg('Audience'),
        items: [
            { title: msg('Subscribers'), href: '/subscribers', icon: UsersRound, permission: 'subscribers.view' },
            { title: msg('Segments'), href: '/segments', icon: Filter, permission: 'segments.view' },
            { title: msg('Tags'), href: '/tags', icon: Tag, permission: 'tags.manage' },
            { title: msg('Custom fields'), href: '/fields', icon: ListPlus, permission: 'fields.manage' },
            { title: msg('Suppression list'), href: '/suppression', icon: Ban, permission: 'suppression.manage' },
        ],
    },
    {
        label: msg('Campaigns'),
        items: [
            { title: msg('Campaigns'), href: '/campaigns', icon: Megaphone, permission: 'campaigns.view' },
            { title: msg('Messages'), href: '/messages', icon: Send, permission: 'messages.view' },
            { title: msg('Automations'), href: '/automations', icon: Workflow, permission: 'automations.view' },
        ],
    },
    {
        label: msg('Content'),
        items: [
            { title: msg('Templates'), href: '/templates', icon: FileCode2, permission: 'templates.view' },
            { title: msg('Media'), href: '/media', icon: Images, permission: ['messages.create', 'messages.update', 'templates.manage'] },
            { title: msg('Brand kit'), href: '/brand', icon: Palette, permission: 'settings.manage' },
        ],
    },
    {
        label: msg('Developers'),
        items: [{ title: msg('API tokens'), href: '/api-tokens', icon: KeyRound, permission: ['tokens.own', 'tokens.all'] }],
    },
    {
        label: msg('Administration'),
        items: [
            { title: msg('Users'), href: '/users', icon: Users, permission: 'users.manage' },
            { title: msg('Roles'), href: '/roles', icon: ShieldCheck, permission: 'roles.manage' },
            { title: msg('Audit log'), href: '/audit-log', icon: Activity, permission: 'audit.view' },
            { title: msg('Senders'), href: '/senders', icon: AtSign, permission: 'settings.manage' },
            { title: msg('Mail providers'), href: '/settings/sending', icon: Mails, permission: 'settings.manage' },
            { title: msg('Single sign-on'), href: '/settings/sso', icon: Fingerprint, permission: 'sso.manage' },
            { title: msg('Settings'), href: '/settings', icon: Settings, permission: 'settings.manage', match: '^/settings(?!/sso|/sending)' },
            { title: msg('Updates'), href: '/updates', icon: RefreshCw, permission: 'updates.manage' },
        ],
    },
];

export function isActive(item: NavItem, path: string): boolean {
    return item.match ? new RegExp(item.match).test(path) : path === item.href || path.startsWith(`${item.href}/`);
}
