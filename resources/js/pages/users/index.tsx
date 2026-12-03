import { router, useForm } from '@inertiajs/react';
import { KeyRound, Mail, MoreHorizontal, ShieldCheck, UserRoundPlus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow, SearchInput, TablePagination, Toolbar } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { ToneBadge } from '@/components/status-badge';
import { TimezoneSelect } from '@/components/timezone-select';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { BROWSER_ZONE } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { roleName } from '@/lib/roles';
import { localeNames } from '@/lib/locales';
import type { Paginated } from '@/types';

interface UserRow {
    id: number;
    name: string;
    email: string;
    role: string | null;
    locale: string;
    timezone?: string | null;
    two_factor: boolean;
    passkeys: number;
    email_codes: boolean;
    second_factor_required: boolean;
    invited: boolean;
    suspended_at: string | null;
    last_login_at: string | null;
    is_self: boolean;
}

function UserDialog({ user, roles, open, onOpenChange }: { user: UserRow | null; roles: string[]; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({
        name: user?.name ?? '',
        email: user?.email ?? '',
        role: user?.role ?? 'Editor',
        locale: user?.locale ?? document.documentElement.lang.slice(0, 2),
        timezone: user?.timezone ?? '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (user) {
            form.put(`/users/${user.id}`, options);
        } else {
            form.post('/users', options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{user ? t('Edit user') : t('Invite a person')}</DialogTitle>
                        <DialogDescription>
                            {user ? t('Change the role, the language or the contact details of this person.') : t('They receive an email with a link to choose their own password. The link is valid for 7 days.')}
                        </DialogDescription>
                    </DialogHeader>
                    <Field label={t('Name')} htmlFor="user-name" error={form.errors.name}>
                        <Input id="user-name" autoFocus required maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                    </Field>
                    <Field label={t('Email')} htmlFor="user-email" error={form.errors.email}>
                        <Input id="user-email" type="email" required maxLength={255} value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} />
                    </Field>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field label={t('Role')} htmlFor="user-role" error={form.errors.role}>
                            <Select value={form.data.role} onValueChange={(value) => form.setData('role', value)}>
                                <SelectTrigger id="user-role" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {roles.map((role) => (
                                        <SelectItem key={role} value={role}>
                                            {roleName(role)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field label={t('Language')} htmlFor="user-locale" error={form.errors.locale}>
                            <Select value={form.data.locale} onValueChange={(value) => form.setData('locale', value)}>
                                <SelectTrigger id="user-locale" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(localeNames).map(([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    </div>
                    {user && (
                        <Field label={t('Time zone')} htmlFor="user-zone" error={form.errors.timezone}>
                            <TimezoneSelect
                                id="user-zone"
                                value={form.data.timezone || 'organisation'}
                                onChange={(value) => form.setData('timezone', value === 'organisation' ? '' : value)}
                                extra={[
                                    { value: 'organisation', label: t('Same as the organisation') },
                                    { value: BROWSER_ZONE, label: t('Same as their browser') },
                                ]}
                            />
                        </Field>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {user ? t('Save') : t('Send invitation')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function UsersIndex({ users, roles, filters }: { users: Paginated<UserRow>; roles: string[]; filters: { search: string } }) {
    const [editing, setEditing] = useState<UserRow | null | undefined>(undefined);
    const [suspending, setSuspending] = useState<UserRow | null>(null);
    const [deleting, setDeleting] = useState<UserRow | null>(null);
    const [resetting, setResetting] = useState<UserRow | null>(null);

    return (
        <Page
            title={t('Users')}
            description={t('The people who can sign in, and what they are allowed to do.')}
            actions={
                <Button onClick={() => setEditing(null)}>
                    <UserRoundPlus className="size-4" />
                    {t('Invite a person')}
                </Button>
            }
        >
            <Toolbar>
                <SearchInput value={filters.search} placeholder={t('Search by email or name…')} />
            </Toolbar>
            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Name')}</TableHead>
                            <TableHead>{t('Role')}</TableHead>
                            <TableHead className="hidden md:table-cell">{t('Sign-in protection')}</TableHead>
                            <TableHead className="hidden lg:table-cell">{t('Last access')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {users.data.length === 0 && <EmptyRow colSpan={5} title={t('Nothing found.')} />}
                        {users.data.map((user) => (
                            <TableRow key={user.id}>
                                <TableCell>
                                    <span className="font-medium">{user.name}</span>
                                    {user.is_self && <span className="ml-2 text-xs text-muted-foreground">({t('you')})</span>}
                                    <p className="text-xs text-muted-foreground">{user.email}</p>
                                </TableCell>
                                <TableCell>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <Badge variant="secondary">{user.role ? roleName(user.role) : '—'}</Badge>
                                        {user.suspended_at && <ToneBadge tone="danger">{t('suspended')}</ToneBadge>}
                                        {user.invited && <ToneBadge tone="warning">{t('invited')}</ToneBadge>}
                                    </div>
                                </TableCell>
                                <TableCell className="hidden md:table-cell">
                                    <div className="flex items-center gap-2 text-muted-foreground">
                                        {user.two_factor && (
                                            <Tooltip>
                                                <TooltipTrigger>
                                                    <ShieldCheck className="size-4 text-success" />
                                                </TooltipTrigger>
                                                <TooltipContent>{t('Authenticator app')}</TooltipContent>
                                            </Tooltip>
                                        )}
                                        {user.passkeys > 0 && (
                                            <Tooltip>
                                                <TooltipTrigger className="flex items-center gap-1 text-xs">
                                                    <KeyRound className="size-4 text-success" />
                                                    {user.passkeys}
                                                </TooltipTrigger>
                                                <TooltipContent>{t('Passkeys')}</TooltipContent>
                                            </Tooltip>
                                        )}
                                        {user.email_codes && (
                                            <Tooltip>
                                                <TooltipTrigger>
                                                    <Mail className="size-4 text-success" />
                                                </TooltipTrigger>
                                                <TooltipContent>{t('Codes by email')}</TooltipContent>
                                            </Tooltip>
                                        )}
                                        {!user.two_factor && !user.email_codes && user.passkeys === 0 && (
                                            <span className="text-xs">{user.second_factor_required ? t('must set up at next sign-in') : t('password only')}</span>
                                        )}
                                    </div>
                                </TableCell>
                                <TableCell className="hidden text-muted-foreground lg:table-cell">{user.last_login_at ? <DateTime value={user.last_login_at} relative /> : t('never')}</TableCell>
                                <TableCell>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="ghost" size="icon" className="size-8" aria-label={t('Actions')}>
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem onClick={() => setEditing(user)}>{t('Edit')}</DropdownMenuItem>
                                            {user.invited && (
                                                <DropdownMenuItem onClick={() => router.post(`/users/${user.id}/invitation`, {}, { preserveScroll: true })}>{t('Send the invitation again')}</DropdownMenuItem>
                                            )}
                                            {!user.is_self && (user.two_factor || user.email_codes || user.passkeys > 0) && (
                                                <DropdownMenuItem onClick={() => setResetting(user)}>{t('Remove the second factor')}</DropdownMenuItem>
                                            )}
                                            {!user.is_self && (
                                                <>
                                                    <DropdownMenuSeparator />
                                                    {user.suspended_at ? (
                                                        <DropdownMenuItem onClick={() => router.post(`/users/${user.id}/resume`, {}, { preserveScroll: true })}>{t('Reactivate')}</DropdownMenuItem>
                                                    ) : (
                                                        <DropdownMenuItem onClick={() => setSuspending(user)}>{t('Suspend')}</DropdownMenuItem>
                                                    )}
                                                    <DropdownMenuItem variant="destructive" onClick={() => setDeleting(user)}>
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
            <TablePagination page={users} />

            {editing !== undefined && <UserDialog key={editing?.id ?? 'new'} user={editing} roles={roles} open onOpenChange={(open) => !open && setEditing(undefined)} />}
            <Confirm
                open={resetting !== null}
                onOpenChange={(open) => !open && setResetting(null)}
                title={t('Remove the second factor of :name?', { name: resetting?.name })}
                description={t('For somebody who lost the phone or the mailbox. Authenticator app, recovery codes, codes by email and passkeys are removed: the password alone signs in, until a new second factor is set up.')}
                confirmLabel={t('Remove')}
                destructive
                onConfirm={() => resetting && router.post(`/users/${resetting.id}/second-factor/reset`, {}, { preserveScroll: true, onFinish: () => setResetting(null) })}
            />
            <Confirm
                open={suspending !== null}
                onOpenChange={(open) => !open && setSuspending(null)}
                title={t('Suspend :name?', { name: suspending?.name })}
                description={t('They are signed out and cannot sign in again until the account is reactivated. Their API tokens are revoked.')}
                confirmLabel={t('Suspend')}
                destructive
                onConfirm={() => suspending && router.post(`/users/${suspending.id}/suspend`, {}, { preserveScroll: true, onFinish: () => setSuspending(null) })}
            />
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete :name?', { name: deleting?.name })}
                description={t('The account is removed for good. What this person did stays in the audit log.')}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/users/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
