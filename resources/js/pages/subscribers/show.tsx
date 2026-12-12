import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Ban, Download, Eraser, LogOut, Mail, MailCheck, MailOpen, MailX, MousePointerClick, Pause, Pencil, Send, ShieldCheck, ShieldQuestion, Trash2, UserPlus, Zap } from 'lucide-react';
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
import { languages, SubscriberDialog, type Subscriber } from './index';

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
    automation: msg('by an automation, for inactivity'),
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

interface TimelineEvent {
    type: string;
    at: string;
    subject: string | null;
    message_id: string | null;
    detail: string | null;
    machine: boolean;
}

const events: Record<string, [string, typeof Mail, string]> = {
    added: [msg('Added to the list'), UserPlus, 'text-muted-foreground'],
    consent_requested: [msg('Asked to subscribe'), ShieldQuestion, 'text-muted-foreground'],
    consent_granted: [msg('Consent given'), ShieldCheck, 'text-success'],
    consent_withdrawn: [msg('Consent withdrawn'), ShieldQuestion, 'text-warning'],
    sent: [msg('Sent'), Send, 'text-muted-foreground'],
    delivered: [msg('Delivered'), MailCheck, 'text-success'],
    failed: [msg('Not sent'), MailX, 'text-destructive'],
    opened: [msg('Opened'), MailOpen, 'text-chart-1'],
    clicked: [msg('Clicked'), MousePointerClick, 'text-chart-1'],
    bounced: [msg('Bounced'), MailX, 'text-destructive'],
    complained: [msg('Marked as spam'), Ban, 'text-destructive'],
    unsubscribed: [msg('Unsubscribed'), LogOut, 'text-warning'],
    paused: [msg('Taking a break'), Pause, 'text-muted-foreground'],
    event: [msg('Event received'), Zap, 'text-chart-2'],
};

const sources: Record<string, string> = {
    form: msg('public form'),
    admin: msg('added by the organisation'),
    import: msg('import'),
    api: msg('API'),
    webhook: msg('incoming webhook'),
    legacy: msg('before version 3'),
    person: msg('by the person'),
    bounce: msg('bounce'),
    erasure: msg('erasure'),
    complaint: msg('spam complaint'),
    hard: msg('permanent'),
    soft: msg('temporary'),
};

function Timeline({ timeline, reasons }: { timeline: TimelineEvent[]; reasons: Record<string, string> }) {
    const [all, setAll] = useState(false);
    const shown = all ? timeline : timeline.slice(0, 12);

    const detail = (event: TimelineEvent): string | null => {
        if (event.detail === null) {
            return null;
        }
        if (event.type === 'unsubscribed') {
            return reasons[event.detail] ?? (sources[event.detail] ? t(sources[event.detail]) : event.detail);
        }
        if (event.type === 'opened' || event.type === 'clicked' || event.type === 'failed') {
            return event.detail;
        }

        return sources[event.detail] ? t(sources[event.detail]) : event.detail;
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Timeline')}</CardTitle>
                <CardDescription>{t('What happened between this person and the newsletter, newest first.')}</CardDescription>
            </CardHeader>
            <CardContent>
                <ol className="grid gap-4">
                    {shown.map((event, index) => {
                        const [label, Icon, tone] = events[event.type] ?? [event.type, Mail, 'text-muted-foreground'];
                        const note = event.type === 'paused' && event.detail ? null : detail(event);

                        return (
                            <li key={`${event.type}-${event.at}-${index}`} className="flex gap-3 text-sm">
                                <Icon className={`mt-0.5 size-4 shrink-0 ${tone}`} aria-hidden />
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-baseline justify-between gap-x-4">
                                        <span className="font-medium">
                                            {t(label)}
                                            {event.machine && <span className="ml-2 font-normal text-muted-foreground">{t('by a machine, not counted')}</span>}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            <DateTime value={event.at} />
                                        </span>
                                    </div>
                                    {event.subject && (
                                        <div className="truncate text-muted-foreground">
                                            {event.message_id ? (
                                                <Link href={`/messages/${event.message_id}`} className="hover:underline">
                                                    {event.subject}
                                                </Link>
                                            ) : (
                                                event.subject
                                            )}
                                        </div>
                                    )}
                                    {event.type === 'paused' && event.detail && (
                                        <div className="text-muted-foreground">
                                            {t('Until')} <DateTime value={event.detail} />
                                        </div>
                                    )}
                                    {note && <div className="break-all text-xs text-muted-foreground">{note}</div>}
                                </div>
                            </li>
                        );
                    })}
                </ol>
                {timeline.length > 12 && (
                    <Button variant="ghost" size="sm" className="mt-4 px-0 text-muted-foreground hover:bg-transparent" onClick={() => setAll(!all)}>
                        {all ? t('Show less') : t('Show all :count events', { count: timeline.length })}
                    </Button>
                )}
            </CardContent>
        </Card>
    );
}

interface Props {
    subscriber: Subscriber & { unsubscribed_at: string | null; unsubscribed_from: string | null; unsubscribe_reason: string | null; unsubscribe_comment: string | null; paused_until: string | null };
    tags: TagOption[];
    fields: CustomFieldDefinition[];
    sends: Send[];
    consents: Consent[];
    timeline: TimelineEvent[];
    reasons: Record<string, string>;
    can: { export: boolean; erase: boolean };
}

export default function SubscriberShow({ subscriber, tags, fields, sends, consents, timeline, reasons, can }: Props) {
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
                            {subscriber.unsubscribe_reason && (
                                <div className="flex items-start justify-between gap-4">
                                    <dt className="text-muted-foreground">{t('Reason')}</dt>
                                    <dd className="text-right">
                                        {reasons[subscriber.unsubscribe_reason] ??
                                            (subscriber.unsubscribe_reason === 'complaint' ? t('Marked as spam') : subscriber.unsubscribe_reason === 'inactive' ? t('Inactive for too long') : subscriber.unsubscribe_reason)}
                                        {subscriber.unsubscribe_comment && <p className="text-xs text-muted-foreground">“{subscriber.unsubscribe_comment}”</p>}
                                    </dd>
                                </div>
                            )}
                            {subscriber.paused_until && (
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-muted-foreground">{t('Taking a break until')}</dt>
                                    <dd className="text-right">
                                        <DateTime value={subscriber.paused_until} />
                                    </dd>
                                </div>
                            )}
                            <div className="flex items-center justify-between gap-4">
                                <dt className="text-muted-foreground">{t('Language')}</dt>
                                <dd className="text-right">{subscriber.locale ? languages[subscriber.locale] : t('Not known')}</dd>
                            </div>
                            {subscriber.do_not_track && (
                                <div className="flex items-center justify-between gap-4">
                                    <dt className="text-muted-foreground">{t('Tracking')}</dt>
                                    <dd className="text-right">
                                        <ToneBadge>{t('do not track')}</ToneBadge>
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
                <Timeline timeline={timeline} reasons={reasons} />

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
