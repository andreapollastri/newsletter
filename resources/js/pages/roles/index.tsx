import { router, useForm } from '@inertiajs/react';
import { Lock, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ScrollArea } from '@/components/ui/scroll-area';
import { msg, t } from '@/lib/i18n';
import { roleName } from '@/lib/roles';

interface Role {
    id: number;
    name: string;
    description: string | null;
    system: boolean;
    users: number;
    permissions: string[];
}

type Catalogue = Record<string, string[]>;

const areaLabels: Record<string, string> = {
    dashboard: msg('Dashboard'), subscribers: msg('Subscribers'), tags: msg('Tags'), fields: msg('Custom fields'), segments: msg('Segments'), campaigns: msg('Campaigns'),
    messages: msg('Messages'), templates: msg('Templates'), automations: msg('Automations'), reports: msg('Reports'), suppression: msg('Suppression list'), gdpr: msg('Privacy requests'),
    users: msg('Users'), roles: msg('Roles'), tokens: msg('API tokens'), webhooks: msg('Webhooks'), sso: msg('Single sign-on'), settings: msg('Settings'), audit: msg('Audit log'),
    updates: msg('Updates'), data: msg('Backups'),
};

const actionLabels: Record<string, string> = {
    view: msg('view'), create: msg('create'), update: msg('edit'), delete: msg('delete'), import: msg('import'), export: msg('export'), erase: msg('erase personal data'), manage: msg('manage'),
    'view-sent': msg('view sent'), send: msg('schedule and send'), activate: msg('activate'), own: msg('own tokens'), all: msg('all tokens'), backup: msg('download backups'),
};

const systemDescriptions: Record<string, string> = {
    Administrator: msg('Everything, including users, roles, settings and updates.'),
    Manager: msg('Audience, campaigns, templates and sending. No administration.'),
    Editor: msg('Writes draft messages in existing campaigns. Cannot send.'),
    Analyst: msg('Reads everything and exports reports. Changes nothing.'),
};

function RoleDialog({ role, catalogue, open, onOpenChange }: { role: Role | null; catalogue: Catalogue; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ name: role?.name ?? '', description: role?.description ?? '', permissions: role?.permissions ?? [] });
    const readOnly = role?.system ?? false;
    const has = (permission: string) => form.data.permissions.includes(permission);
    const toggle = (permission: string, on: boolean) => form.setData('permissions', on ? [...form.data.permissions, permission] : form.data.permissions.filter((p) => p !== permission));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (role) {
            form.put(`/roles/${role.id}`, options);
        } else {
            form.post('/roles', options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-2xl">
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{readOnly ? roleName(role!.name) : role ? t('Edit role') : t('New role')}</DialogTitle>
                        <DialogDescription>{readOnly ? t('System roles cannot be changed. Create a custom role instead.') : t('Tick what people with this role may do.')}</DialogDescription>
                    </DialogHeader>
                    {!readOnly && (
                        <div className="grid gap-5 sm:grid-cols-2">
                            <Field label={t('Name')} htmlFor="role-name" error={form.errors.name}>
                                <Input id="role-name" autoFocus required maxLength={60} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                            </Field>
                            <Field label={t('Description')} htmlFor="role-description" error={form.errors.description}>
                                <Input id="role-description" maxLength={255} value={form.data.description} onChange={(event) => form.setData('description', event.target.value)} />
                            </Field>
                        </div>
                    )}
                    <ScrollArea className="h-[46vh] rounded-md border">
                        <div className="divide-y">
                            {Object.entries(catalogue).map(([area, actions]) => (
                                <div key={area} className="grid gap-2 px-4 py-3 sm:grid-cols-[11rem_1fr]">
                                    <span className="text-sm font-medium">{t(areaLabels[area] ?? area)}</span>
                                    <div className="flex flex-wrap gap-x-5 gap-y-2">
                                        {actions.map((action) => {
                                            const permission = `${area}.${action}`;

                                            return (
                                                <label key={permission} className="flex items-center gap-2 text-sm">
                                                    <Checkbox checked={has(permission)} disabled={readOnly} onCheckedChange={(checked) => toggle(permission, checked === true)} />
                                                    {t(actionLabels[action] ?? action)}
                                                </label>
                                            );
                                        })}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </ScrollArea>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {readOnly ? t('Close') : t('Cancel')}
                        </Button>
                        {!readOnly && (
                            <Button type="submit" disabled={form.processing}>
                                {t('Save')}
                            </Button>
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function RolesIndex({ roles, catalogue }: { roles: Role[]; catalogue: Catalogue }) {
    const [editing, setEditing] = useState<Role | null | undefined>(undefined);
    const [deleting, setDeleting] = useState<Role | null>(null);
    const total = Object.values(catalogue).reduce((sum, actions) => sum + actions.length, 0);

    return (
        <Page
            title={t('Roles')}
            description={t('A role is a set of permissions. Every person has one role.')}
            actions={
                <Button onClick={() => setEditing(null)}>
                    <Plus className="size-4" />
                    {t('New role')}
                </Button>
            }
        >
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                {roles.map((role) => (
                    <Card key={role.id}>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2">
                                {roleName(role.name)}
                                {role.system && <Lock className="size-3.5 text-muted-foreground" aria-label={t('System role')} />}
                            </CardTitle>
                            <CardDescription className="min-h-10">{role.system ? t(systemDescriptions[role.name] ?? '') : role.description || t('Custom role')}</CardDescription>
                        </CardHeader>
                        <CardContent className="flex gap-8 text-sm">
                            <div>
                                <p className="text-2xl font-semibold tabular-nums">{role.users}</p>
                                <p className="text-xs text-muted-foreground">{t('people')}</p>
                            </div>
                            <div>
                                <p className="text-2xl font-semibold tabular-nums">
                                    {role.permissions.length}
                                    <span className="text-sm font-normal text-muted-foreground"> / {total}</span>
                                </p>
                                <p className="text-xs text-muted-foreground">{t('permissions')}</p>
                            </div>
                        </CardContent>
                        <CardFooter className="gap-2">
                            <Button variant="outline" size="sm" onClick={() => setEditing(role)}>
                                {role.system ? t('View permissions') : t('Edit')}
                            </Button>
                            {!role.system && (
                                <Button variant="ghost" size="sm" className="text-destructive" disabled={role.users > 0} onClick={() => setDeleting(role)} title={role.users > 0 ? t('This role is still assigned to someone.') : undefined}>
                                    {t('Delete')}
                                </Button>
                            )}
                        </CardFooter>
                    </Card>
                ))}
            </div>

            {editing !== undefined && <RoleDialog key={editing?.id ?? 'new'} role={editing} catalogue={catalogue} open onOpenChange={(open) => !open && setEditing(undefined)} />}
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete role')}
                description={t('":name" will be deleted. This cannot be undone.', { name: deleting?.name })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/roles/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
