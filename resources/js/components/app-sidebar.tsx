import { Link, router, usePage } from '@inertiajs/react';
import { ChevronsUpDown, LogOut, Mail, Monitor, Moon, ShieldCheck, Sun, UserRound } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarRail,
} from '@/components/ui/sidebar';
import { useAppearance, type Appearance } from '@/hooks/use-appearance';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import { roleName } from '@/lib/roles';
import { isActive, navigation } from '@/lib/navigation';

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase())
        .join('');
}

export function AppSidebar() {
    const page = usePage();
    const viewer = useViewer();
    const { appearance, updateAppearance } = useAppearance();
    const path = page.url.split('?')[0];
    const user = viewer.user;

    const themes: Array<[Appearance, string, typeof Sun]> = [
        ['light', msg('Light'), Sun],
        ['dark', msg('Dark'), Moon],
        ['system', msg('System'), Monitor],
    ];

    return (
        <Sidebar collapsible="icon">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/">
                                <div className="flex aspect-square size-8 items-center justify-center rounded-lg bg-primary text-primary-foreground">
                                    <Mail className="size-4" />
                                </div>
                                <div className="grid flex-1 text-left text-sm leading-tight">
                                    <span className="truncate font-semibold">{page.props.app.name}</span>
                                    <span className="truncate text-xs text-muted-foreground">Newsletter {page.props.app.version}</span>
                                </div>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                {navigation.map((group) => {
                    const items = group.items.filter((item) => !item.permission || viewer.can(item.permission));
                    if (items.length === 0) {
                        return null;
                    }

                    return (
                        <SidebarGroup key={group.label}>
                            <SidebarGroupLabel>{t(group.label)}</SidebarGroupLabel>
                            <SidebarMenu>
                                {items.map((item) => (
                                    <SidebarMenuItem key={item.href}>
                                        <SidebarMenuButton asChild isActive={isActive(item, path)} tooltip={t(item.title)}>
                                            <Link href={item.href}>
                                                <item.icon />
                                                <span>{t(item.title)}</span>
                                            </Link>
                                        </SidebarMenuButton>
                                    </SidebarMenuItem>
                                ))}
                            </SidebarMenu>
                        </SidebarGroup>
                    );
                })}
            </SidebarContent>

            {user && (
                <SidebarFooter>
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <SidebarMenuButton size="lg" className="data-[state=open]:bg-sidebar-accent">
                                        <div className="flex size-8 items-center justify-center rounded-lg bg-muted text-xs font-semibold">{initials(user.name)}</div>
                                        <div className="grid flex-1 text-left text-sm leading-tight">
                                            <span className="truncate font-medium">{user.name}</span>
                                            <span className="truncate text-xs text-muted-foreground">{user.email}</span>
                                        </div>
                                        <ChevronsUpDown className="ml-auto size-4" />
                                    </SidebarMenuButton>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent className="w-(--radix-dropdown-menu-trigger-width) min-w-56" side="top" align="end">
                                    <DropdownMenuLabel className="font-normal">
                                        <div className="grid text-sm leading-tight">
                                            <span className="truncate font-medium">{user.name}</span>
                                            <span className="truncate text-xs text-muted-foreground">{user.role ? roleName(user.role) : user.email}</span>
                                        </div>
                                    </DropdownMenuLabel>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuGroup>
                                        <DropdownMenuItem asChild>
                                            <Link href="/account/profile">
                                                <UserRound />
                                                {t('Profile')}
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild>
                                            <Link href="/account/security">
                                                <ShieldCheck />
                                                {t('Security')}
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuSub>
                                            <DropdownMenuSubTrigger>
                                                {appearance === 'dark' ? <Moon /> : appearance === 'light' ? <Sun /> : <Monitor />}
                                                <span className="ml-2">{t('Theme')}</span>
                                            </DropdownMenuSubTrigger>
                                            <DropdownMenuSubContent>
                                                {themes.map(([value, label, Icon]) => (
                                                    <DropdownMenuItem key={value} onClick={() => updateAppearance(value)}>
                                                        <Icon />
                                                        {t(label)}
                                                        {appearance === value && <span className="ml-auto text-xs text-muted-foreground">●</span>}
                                                    </DropdownMenuItem>
                                                ))}
                                            </DropdownMenuSubContent>
                                        </DropdownMenuSub>
                                    </DropdownMenuGroup>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem onClick={() => router.post('/logout')}>
                                        <LogOut />
                                        {t('Sign out')}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarFooter>
            )}
            <SidebarRail />
        </Sidebar>
    );
}
