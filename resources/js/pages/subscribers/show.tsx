import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Download, Eraser, Pencil, ShieldCheck, ShieldQuestion, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { customFieldText, type CustomFieldDefinition } from '@/components/custom-field-input';
import { EmptyRow } from '@/components/data-table';
import { Field } from '@/components/field';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { SubscriberStatus, ToneBadge } from '@/components/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import type { TagOption } from '@/types';
import { SubscriberDialog, type Subscriber } from './index';

interface Send {
    id: string;
    message_id: string;
    subject: string | null;
    sent_at: string | null;
    failed_at: string | null;
    error: string | null;
    opens: number;
    clicks: number;
}

interface Consent {
    id: number;
    source: string;
    proof_captured: boolean;
    wording: string | null;
    requested_at: string | null;
    request_ip: string | null;
    granted_at: string | null;
    ip_address: string | null;
    recorded_by: string | null;
    revoked_at: string | null;
    revoked_source: string | null;
}

const consentSources: Record<string, string> = {
    form: msg('Sign-up form with confirmation by email'),
    admin: msg('Added by a person of the organisation'),
    import: msg('Imported from a file'),
    api: msg('Added through the API'),
    legacy: msg('Subscribed before version 3'),
    system: msg('Added by the system'),
};

const revocationSources: Record<string, string> = {
    link: msg('with the unsubscribe link'),
    admin: msg('by a person of the organisation'),
    api: msg('through the API'),
    bounce: msg('after the address bounced'),
    complaint: msg('after a complaint'),
    manual: msg('when the address was put on the suppression list'),
    legacy: msg('before version 3'),
    system: msg('by the system'),
};

function ConsentCard({ consents }: { consents: Consent[] }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Consent')}</CardTitle>
                <CardDescription>{t('When and how this person agreed to receive email.')}</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-3">
                {consents.length === 0 && <p className="text-sm text-muted-foreground">{t('No consent on record.')}</p>}
                {consents.map((consent) => (
                    <div key={consent.id} className="grid gap-1 rounded-md border px-3 py-2.5 text-sm">
                        <p className="flex items-center gap-2 font-medium">
                            {consent.proof_captured ? <ShieldCheck className="size-4 shrink-0 text-success" /> : <ShieldQuestion className="size-4 shrink-0 text-muted-foreground" />}
                            {t(consentSources[consent.source] ?? consent.source)}
                        </p>
                        {consent.requested_at && (
                            <p className="text-xs text-muted-foreground">
                                {t('Asked')} <DateTime value={consent.requested_at} /> {consent.request_ip && <>· {consent.request_ip}</>}
                            </p>
                        )}
                        <p className="text-xs text-muted-foreground">
                            {consent.granted_at ? (
                                <>
                                    {t('Given')} <DateTime value={consent.granted_at} /> {consent.ip_address && <>· {consent.ip_address}</>} {consent.recorded_by && <>· {consent.recorded_by}</>}
                                </>
                            ) : (
                                t('Waiting for the confirmation by email.')
                            )}
                        </p>
                        {!consent.proof_captured && <p className="text-xs text-muted-foreground">{t('No proof from the person was captured: the organisation vouches for it.')}</p>}
                        {consent.revoked_at && (
                            <p className="text-xs font-medium text-destructive">
                                {t('Withdrawn')} <DateTime value={consent.revoked_at} /> {consent.revoked_source && t(revocationSources[consent.revoked_source] ?? consent.revoked_source)}
                            </p>
                        )}
                    </div>
                ))}
            </CardContent>
        </Card>
    );
}

function EraseDialog({ subscriber, open, onOpenChange }: { subscriber: Subscriber; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ email: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/subscribers/${subscriber.id}/erase`);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{t('Erase personal data')}</DialogTitle>
                        <DialogDescription>
                            {t('Name, address, tags, consent records, IP addresses and bounces of this person are deleted for good. The numbers of the messages already sent stay, tied to nobody. The address goes on the suppression list and cannot be added or imported again.')}
                        </DialogDescription>
                    </DialogHeader>
                    <Field label={t('Type :email to confirm', { email: subscriber.email })} htmlFor="erase-email" error={form.errors.email}>
                        <Input id="erase-email" autoComplete="off" required value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} />
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="destructive" disabled={form.processing || form.data.email !== subscriber.email}>
                            {t('Erase for good')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

interface Props {
    subscriber: Subscriber & { unsubscribed_at: string | null; unsubscribed_from: string | null };
    tags: TagOption[];
    fields: CustomFieldDefinition[];
    sends: Send[];
    consents: Consent[];
    can: { export: boolean; erase: boolean };
}

export default function SubscriberShow({ subscriber, tags, fields, sends, consents, can }: Props) {
    const viewer = useViewer();
    const [editing, setEditing] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [erasing, setErasing] = useState(false);

    return (
        <Page
            title={subscriber.email}
            description={subscriber.name ?? undefined}
            actions={
                <>
                    <Button variant="outline" asChild>
                        <Link href="/subscribers">
                            <ArrowLeft className="size-4" />
                            {t('Subscribers')}
                        </Link>
                    </Button>
                    {viewer.can('subscribers.update') && (
                        <Button variant="outline" onClick={() => setEditing(true)}>
                            <Pencil className="size-4" />
                            {t('Edit')}
                        </Button>
                    )}
                    {viewer.can('subscribers.delete') && (
                        <Button variant="outline" className="text-destructive" onClick={() => setDeleting(true)}>
                            <Trash2 className="size-4" />
                            {t('Delete')}
                        </Button>
                    )}
                </>
            }
        >
            <div className="grid gap-4 lg:grid-cols-3">
                <Card className="lg:col-span-1">
                    <CardHeader>
                        <CardTitle>{t('Details')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid gap-3 text-sm">
                            {fields.map((field) => (
                                <div key={field.key} className="order-last flex items-start justify-between gap-4">
                                    <dt className="text-muted-foreground">{field.label}</dt>
                                    <dd className="text-right break-words">{customFieldText(subscriber.fields[field.key])}</dd>
                                </div>
                            ))}
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Status')}</dt>
                                <dd>
                                    <SubscriberStatus status={subscriber.status} />
                                </dd>
                            </div>
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Added')}</dt>
                                <dd>
                                    <DateTime value={subscriber.created_at} />
                                </dd>
                            </div>
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Confirmed')}</dt>
                                <dd>
                                    <DateTime value={subscriber.confirmed_at} />
                                </dd>
                            </div>
                            {subscriber.unsubscribed_at && (
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-muted-foreground">{t('Unsubscribed')}</dt>
                                    <dd className="text-right">
                                        <DateTime value={subscriber.unsubscribed_at} />
                                        {subscriber.unsubscribed_from && <p className="text-xs text-muted-foreground">{subscriber.unsubscribed_from}</p>}
                                    </dd>
                                </div>
                            )}
                            <div className="grid gap-2">
                                <dt className="text-muted-foreground">{t('Tags')}</dt>
                                <dd className="flex flex-wrap gap-1">
                                    {subscriber.tags.length === 0 && <span className="text-muted-foreground">—</span>}
                                    {subscriber.tags.map((tag) => (
                                        <Badge key={tag.id} variant="secondary">
                                            {tag.name}
                                        </Badge>
                                    ))}
                                </dd>
                            </div>
                        </dl>
                    </CardContent>
                </Card>

                <div className="grid content-start gap-6 lg:col-span-2">
                <ConsentCard consents={consents} />

                {(can.export || can.erase) && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Personal data')}</CardTitle>
                            <CardDescription>{t('For requests of access, portability and erasure (GDPR articles 15, 17 and 20).')}</CardDescription>
                        </CardHeader>
                        <CardContent className="flex flex-wrap gap-2">
                            {can.export && (
                                <Button variant="outline" asChild>
                                    <a href={`/subscribers/${subscriber.id}/personal-data`}>
                                        <Download className="size-4" />
                                        {t('Download everything we hold')}
                                    </a>
                                </Button>
                            )}
                            {can.erase && (
                                <Button variant="outline" className="text-destructive" onClick={() => setErasing(true)}>
                                    <Eraser className="size-4" />
                                    {t('Erase personal data')}
                                </Button>
                            )}
                        </CardContent>
                    </Card>
                )}

                <Card className="overflow-hidden">
                    <CardHeader>
                        <CardTitle>{t('Messages received')}</CardTitle>
                    </CardHeader>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Message')}</TableHead>
                                <TableHead>{t('Sent')}</TableHead>
                                <TableHead className="text-right">{t('Opens')}</TableHead>
                                <TableHead className="text-right">{t('Clicks')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {sends.length === 0 && <EmptyRow colSpan={4} title={t('No message has been sent to this person yet.')} />}
                            {sends.map((send) => (
                                <TableRow key={send.id}>
                                    <TableCell className="font-medium">
                                        {viewer.can('messages.view-sent') ? (
                                            <Link href={`/messages/${send.message_id}`} className="hover:underline">
                                                {send.subject}
                                            </Link>
                                        ) : (
                                            send.subject
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {send.failed_at ? (
                                            <span title={send.error ?? undefined}>
                                                <ToneBadge tone="danger">{t('failed')}</ToneBadge>
                                            </span>
                                        ) : send.sent_at ? (
                                            <DateTime value={send.sent_at} />
                                        ) : (
                                            <ToneBadge tone="warning">{t('queued')}</ToneBadge>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">{send.opens}</TableCell>
                                    <TableCell className="text-right tabular-nums">{send.clicks}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
                </div>
            </div>

            {erasing && <EraseDialog subscriber={subscriber} open onOpenChange={setErasing} />}

            {editing && <SubscriberDialog subscriber={subscriber} tags={tags} fields={fields} open onOpenChange={setEditing} />}
            <Confirm
                open={deleting}
                onOpenChange={setDeleting}
                title={t('Delete subscriber')}
                description={t(':email will no longer receive messages. Past statistics are kept.', { email: subscriber.email })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => router.delete(`/subscribers/${subscriber.id}`)}
            />
        </Page>
    );
}
