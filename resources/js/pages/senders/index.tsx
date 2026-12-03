import { router, useForm } from '@inertiajs/react';
import { MoreHorizontal, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { ToneBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { t } from '@/lib/i18n';

interface Sender {
    id: number;
    name: string;
    email: string;
    reply_to: string | null;
    verified_at: string | null;
    messages: number;
}

function SenderDialog({ sender, open, onOpenChange }: { sender: Sender | null; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ name: sender?.name ?? '', email: sender?.email ?? '', reply_to: sender?.reply_to ?? '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (sender) {
            form.put(`/senders/${sender.id}`, options);
        } else {
            form.post('/senders', options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{sender ? t('Edit sender') : t('New sender')}</DialogTitle>
                        <DialogDescription>{t('We send a link to the address: it can be used once somebody who reads that mailbox opens it.')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('Name')} htmlFor="sender-name" error={form.errors.name} hint={t('What people see in their inbox, for example "Ada from Acme".')}>
                        <Input id="sender-name" autoFocus required maxLength={120} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                    </Field>
                    <Field label={t('Email')} htmlFor="sender-email" error={form.errors.email} hint={sender?.verified_at ? t('Changing the address asks to confirm it again.') : undefined}>
                        <Input id="sender-email" type="email" required maxLength={255} value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} />
                    </Field>
                    <Field label={t('Replies go to')} htmlFor="sender-reply" error={form.errors.reply_to} hint={t('Leave empty to receive replies at the same address.')}>
                        <Input id="sender-reply" type="email" maxLength={255} value={form.data.reply_to} onChange={(event) => form.setData('reply_to', event.target.value)} />
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function Senders({ senders, default: fallback, mailer }: { senders: Sender[]; default: { name: string; email: string }; mailer: string }) {
    const [editing, setEditing] = useState<Sender | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Sender | null>(null);

    return (
        <Page
            title={t('Senders')}
            description={t('The names and addresses messages can be sent from. The mail server must accept them too: the domain needs SPF and DKIM at your provider.')}
            actions={
                <Button onClick={() => setEditing('new')}>
                    <Plus className="size-4" />
                    {t('New sender')}
                </Button>
            }
        >
            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Name')}</TableHead>
                            <TableHead>{t('Email')}</TableHead>
                            <TableHead>{t('Replies go to')}</TableHead>
                            <TableHead>{t('Status')}</TableHead>
                            <TableHead className="text-right">{t('Messages')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow>
                            <TableCell className="font-medium">{fallback.name}</TableCell>
                            <TableCell>{fallback.email}</TableCell>
                            <TableCell className="text-muted-foreground">—</TableCell>
                            <TableCell>
                                <ToneBadge>{t('default, from the mail configuration (:mailer)', { mailer })}</ToneBadge>
                            </TableCell>
                            <TableCell />
                            <TableCell />
                        </TableRow>
                        {senders.length === 0 && (
                            <TableRow>
                                <TableCell colSpan={6} className="py-8 text-center text-sm text-muted-foreground">
                                    {t('No other senders yet: every message goes out from the default address.')}
                                </TableCell>
                            </TableRow>
                        )}
                        {senders.map((sender) => (
                            <TableRow key={sender.id}>
                                <TableCell className="font-medium">{sender.name}</TableCell>
                                <TableCell>{sender.email}</TableCell>
                                <TableCell className="text-muted-foreground">{sender.reply_to ?? '—'}</TableCell>
                                <TableCell>
                                    {sender.verified_at ? (
                                        <span className="flex flex-wrap items-center gap-2">
                                            <ToneBadge tone="success">{t('confirmed')}</ToneBadge>
                                            <span className="text-xs text-muted-foreground">
                                                <DateTime value={sender.verified_at} />
                                            </span>
                                        </span>
                                    ) : (
                                        <ToneBadge tone="warning">{t('waiting for confirmation')}</ToneBadge>
                                    )}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">{sender.messages}</TableCell>
                                <TableCell>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="ghost" size="icon" aria-label={t('Actions for :name', { name: sender.name })}>
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem onClick={() => setEditing(sender)}>{t('Edit')}</DropdownMenuItem>
                                            {!sender.verified_at && (
                                                <DropdownMenuItem onClick={() => router.post(`/senders/${sender.id}/verification`, {}, { preserveScroll: true })}>{t('Send the link again')}</DropdownMenuItem>
                                            )}
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem variant="destructive" onClick={() => setDeleting(sender)}>
                                                {t('Delete')}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>

            {editing && <SenderDialog sender={editing === 'new' ? null : editing} open onOpenChange={() => setEditing(null)} />}
            <Confirm
                open={deleting !== null}
                onOpenChange={() => setDeleting(null)}
                title={t('Delete sender')}
                description={t('Messages that used ":name" keep what was sent; drafts go back to the default address.', { name: deleting?.name ?? '' })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/senders/${deleting.id}`, { preserveScroll: true })}
            />
        </Page>
    );
}
