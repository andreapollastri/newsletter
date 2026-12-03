import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, CircleAlert, CircleCheck, Copy, Eye, FlaskConical, History, Send, Trash2, TriangleAlert } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { EmailPreviewDialog } from '@/components/email-preview';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { RichEditor } from '@/components/rich-editor';
import { TagsSelect } from '@/components/tags-select';
import { TimezoneSelect } from '@/components/timezone-select';
import { VersionHistory } from '@/components/version-history';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useViewer } from '@/hooks/use-viewer';
import { formatDateTime, isoToWallClock, wallClockToIso, zoneLabel } from '@/lib/dates';
import { request } from '@/lib/http';
import { t } from '@/lib/i18n';
import type { Option, TagOption } from '@/types';

interface MessageForm {
    id: string | null;
    campaign_id: string | null;
    template_id: string | null;
    subject: string;
    html_content: string;
    status: string;
    scheduled_at: string | null;
    tag_ids: string[];
    excluded_tag_ids: string[];
    segment_id: number | null;
    preheader: string;
    sender_identity_id: number | null;
    text_content: string;
}

interface ChecklistItem {
    key: string;
    level: 'ok' | 'warning' | 'problem';
    title: string;
    detail: string;
}

interface Props {
    message: MessageForm;
    campaigns: Option[];
    templates: Option[];
    tags: TagOption[];
    segments: Array<{ id: number; name: string }>;
    senders: Array<{ id: number; name: string; email: string }>;
    defaultSender: string;
    checklist: ChecklistItem[];
    canSchedule: boolean;
    can: { update: boolean; delete: boolean; send: boolean };
}

function TestDialog({ messageId, open, onOpenChange }: { messageId: string; open: boolean; onOpenChange: (open: boolean) => void }) {
    const viewer = useViewer();
    const form = useForm({ test_email: viewer.user?.email ?? '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/messages/${messageId}/test`, { preserveScroll: true, onSuccess: () => onOpenChange(false) });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{t('Send Test')}</DialogTitle>
                        <DialogDescription>{t('Sends the saved version of this message to one address. The subject is prefixed with [TEST].')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('Test Email')} htmlFor="test-email" error={form.errors.test_email}>
                        <Input id="test-email" type="email" required autoFocus value={form.data.test_email} onChange={(event) => form.setData('test_email', event.target.value)} />
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Send Test')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * What is worth a look before the message goes out, as it was when the message was last saved.
 */
function Checklist({ items, stale }: { items: ChecklistItem[]; stale: boolean }) {
    const problems = items.filter((item) => item.level === 'problem').length;
    const warnings = items.filter((item) => item.level === 'warning').length;
    const [showAll, setShowAll] = useState(false);
    const shown = showAll ? items : items.filter((item) => item.level !== 'ok');

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Before sending')}</CardTitle>
                <CardDescription>
                    {problems > 0
                        ? t('Problems stop the sending; the rest is advice.')
                        : warnings > 0
                          ? t('Nothing stops the sending. A few things are worth a look.')
                          : t('Everything looks right.')}
                    {stale && <> {t('Save to check the latest changes.')}</>}
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-3">
                <ul className={stale ? 'grid gap-3 opacity-60' : 'grid gap-3'}>
                    {shown.map((item) => (
                        <li key={item.key} className="flex gap-2.5 text-sm">
                            {item.level === 'problem' ? (
                                <CircleAlert className="mt-0.5 size-4 shrink-0 text-destructive" aria-label={t('Problem')} />
                            ) : item.level === 'warning' ? (
                                <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" aria-label={t('Advice')} />
                            ) : (
                                <CircleCheck className="mt-0.5 size-4 shrink-0 text-success" aria-label={t('Fine')} />
                            )}
                            <div className="min-w-0">
                                <div className="font-medium">{item.title}</div>
                                {item.detail && <div className="break-words text-muted-foreground">{item.detail}</div>}
                            </div>
                        </li>
                    ))}
                </ul>
                {items.some((item) => item.level === 'ok') && (
                    <Button type="button" variant="ghost" size="sm" className="justify-self-start px-0 text-muted-foreground hover:bg-transparent" onClick={() => setShowAll(!showAll)}>
                        {showAll ? t('Show only what needs a look') : t('Show all :count checks', { count: items.length })}
                    </Button>
                )}
            </CardContent>
        </Card>
    );
}

export default function MessageEdit({ message, campaigns, templates, tags, segments, senders, defaultSender, checklist, canSchedule, can }: Props) {
    const viewer = useViewer();
    const form = useForm({
        campaign_id: message.campaign_id ?? '',
        template_id: message.template_id ?? '',
        subject: message.subject,
        html_content: message.html_content,
        status: message.status,
        scheduled_at: message.scheduled_at,
        tag_ids: message.tag_ids,
        excluded_tag_ids: message.excluded_tag_ids,
        segment_id: message.segment_id,
        preheader: message.preheader,
        sender_identity_id: message.sender_identity_id,
        text_content: message.text_content,
    });
    const [writingText, setWritingText] = useState(message.text_content !== '');
    const [zone, setZone] = useState(viewer.zone);
    const [recipients, setRecipients] = useState<number | null>(null);
    const [preview, setPreview] = useState(false);
    const [testing, setTesting] = useState(false);
    const [history, setHistory] = useState(false);
    const [sending, setSending] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const exists = message.id !== null;

    useEffect(() => {
        if (!canSchedule) {
            return;
        }
        let cancelled = false;
        request<{ count: number }>('/messages/audience', { method: 'POST', body: { tag_ids: form.data.tag_ids, excluded_tag_ids: form.data.excluded_tag_ids, segment_id: form.data.segment_id } })
            .then((data) => !cancelled && setRecipients(data.count))
            .catch(() => !cancelled && setRecipients(null));

        return () => {
            cancelled = true;
        };
    }, [form.data.tag_ids, form.data.excluded_tag_ids, form.data.segment_id, canSchedule]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (exists) {
            form.put(`/messages/${message.id}`, { preserveScroll: true });
        } else {
            form.post('/messages');
        }
    };

    const scheduled = form.data.scheduled_at;

    const startFromHtml = () => {
        request<{ text: string }>('/messages/plain-text', { method: 'POST', body: { template_id: form.data.template_id || null, html_content: form.data.html_content || '<p></p>' } })
            .then((data) => form.setData('text_content', data.text))
            .catch(() => undefined);
    };

    return (
        <form onSubmit={submit}>
            <Page
                title={exists ? form.data.subject || t('Message') : t('New message')}
                description={exists ? undefined : t('Pick a campaign and a template, write the content, choose who receives it.')}
                actions={
                    <>
                        <Button type="button" variant="outline" asChild>
                            <Link href="/messages">
                                <ArrowLeft className="size-4" />
                                {t('Messages')}
                            </Link>
                        </Button>
                        {exists && (
                            <Button type="button" variant="outline" onClick={() => setPreview(true)} disabled={form.isDirty} title={form.isDirty ? t('Save to preview the latest changes.') : undefined}>
                                <Eye className="size-4" />
                                {t('Preview')}
                            </Button>
                        )}
                        {exists && can.send && (
                            <Button type="button" variant="outline" onClick={() => setTesting(true)} disabled={form.isDirty}>
                                <FlaskConical className="size-4" />
                                {t('Send Test')}
                            </Button>
                        )}
                        {exists && (
                            <Button type="button" variant="outline" onClick={() => setHistory(true)} disabled={form.isDirty} title={form.isDirty ? t('Save first: the history shows what was saved.') : undefined}>
                                <History className="size-4" />
                                {t('History')}
                            </Button>
                        )}
                        {exists && (
                            <Button type="button" variant="outline" onClick={() => router.post(`/messages/${message.id}/duplicate`)}>
                                <Copy className="size-4" />
                                {t('Duplicate')}
                            </Button>
                        )}
                        {exists && can.delete && (
                            <Button type="button" variant="outline" className="text-destructive" onClick={() => setDeleting(true)}>
                                <Trash2 className="size-4" />
                                {t('Delete')}
                            </Button>
                        )}
                        <Button type="submit" disabled={form.processing}>
                            {exists ? t('Save') : t('Create')}
                        </Button>
                    </>
                }
            >
                <div className="grid items-start gap-6 lg:grid-cols-3">
                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle>{t('Content')}</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-5">
                            <div className="grid gap-5 sm:grid-cols-2">
                                <Field label={t('Campaign')} htmlFor="campaign" error={form.errors.campaign_id}>
                                    <Select value={form.data.campaign_id} onValueChange={(value) => form.setData('campaign_id', value)}>
                                        <SelectTrigger id="campaign" className="w-full">
                                            <SelectValue placeholder={t('Choose a campaign')} />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {campaigns.map((campaign) => (
                                                <SelectItem key={campaign.id} value={campaign.id}>
                                                    {campaign.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </Field>
                                <Field label={t('Template')} htmlFor="template" error={form.errors.template_id}>
                                    <Select value={form.data.template_id} onValueChange={(value) => form.setData('template_id', value)}>
                                        <SelectTrigger id="template" className="w-full">
                                            <SelectValue placeholder={t('Choose a template')} />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {templates.map((template) => (
                                                <SelectItem key={template.id} value={template.id}>
                                                    {template.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </Field>
                            </div>
                            <Field label={t('Subject')} htmlFor="subject" error={form.errors.subject} hint={t('Placeholders: {{name}}, {{email}}')}>
                                <Input id="subject" required maxLength={255} value={form.data.subject} onChange={(event) => form.setData('subject', event.target.value)} />
                            </Field>
                            <Field label={t('Preheader')} htmlFor="preheader" error={form.errors.preheader} hint={t('The line mail programs show after the subject. Around 40–90 characters work best.')}>
                                <Input id="preheader" maxLength={255} value={form.data.preheader} onChange={(event) => form.setData('preheader', event.target.value)} />
                            </Field>
                            <Field
                                label={t('Message Content')}
                                error={form.errors.html_content}
                                hint={t('This content will be inserted into the template in place of {{body}}. Placeholders: {{name}}, {{email}}')}
                            >
                                <RichEditor value={form.data.html_content} onChange={(html) => form.setData('html_content', html)} invalid={!!form.errors.html_content} />
                            </Field>
                            <Field
                                label={t('Plain-text version')}
                                htmlFor="text-content"
                                error={form.errors.text_content}
                                hint={
                                    writingText
                                        ? t('Sent next to the HTML for the programs that do not show it. Merge tags work here too; the unsubscribe link is added at the end if it is missing.')
                                        : t('Written automatically from the content when the message goes out.')
                                }
                            >
                                {writingText ? (
                                    <div className="grid gap-2">
                                        <Textarea id="text-content" rows={10} className="font-mono text-sm" value={form.data.text_content} onChange={(event) => form.setData('text_content', event.target.value)} />
                                        <div className="flex flex-wrap gap-2">
                                            <Button type="button" variant="outline" size="sm" onClick={startFromHtml}>
                                                {t('Start from the content')}
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => {
                                                    form.setData('text_content', '');
                                                    setWritingText(false);
                                                }}
                                            >
                                                {t('Go back to the automatic one')}
                                            </Button>
                                        </div>
                                    </div>
                                ) : (
                                    <Button
                                        id="text-content"
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="justify-self-start"
                                        onClick={() => {
                                            setWritingText(true);
                                            startFromHtml();
                                        }}
                                    >
                                        {t('Write it by hand')}
                                    </Button>
                                )}
                            </Field>
                        </CardContent>
                    </Card>

                    <div className="grid gap-6">
                        {exists && checklist.length > 0 && <Checklist items={checklist} stale={form.isDirty} />}

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Recipients')}</CardTitle>
                                <CardDescription>{t('If no tag is selected, every confirmed subscriber receives the message.')}</CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-5">
                                <Field label={t('Tags')} htmlFor="tags" error={form.errors.tag_ids}>
                                    <TagsSelect id="tags" options={tags} value={form.data.tag_ids} onChange={(value) => form.setData('tag_ids', value)} placeholder={t('All subscribers')} />
                                </Field>
                                {segments.length > 0 && (
                                    <Field label={t('Segment')} htmlFor="segment" error={form.errors.segment_id} hint={t('Only subscribers who match the segment when the message goes out. Tags then include and exclude within it.')}>
                                        <Select value={form.data.segment_id === null ? 'none' : String(form.data.segment_id)} onValueChange={(value) => form.setData('segment_id', value === 'none' ? null : Number(value))}>
                                            <SelectTrigger id="segment" className="w-full">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="none">{t('No segment')}</SelectItem>
                                                {segments.map((segment) => (
                                                    <SelectItem key={segment.id} value={String(segment.id)}>
                                                        {segment.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </Field>
                                )}
                                <Field label={t('Exclude tags')} htmlFor="excluded" error={form.errors.excluded_tag_ids} hint={t('Subscribers with these tags will not receive the message.')}>
                                    <TagsSelect id="excluded" options={tags} value={form.data.excluded_tag_ids} onChange={(value) => form.setData('excluded_tag_ids', value)} placeholder={t('Nobody')} />
                                </Field>
                                {canSchedule && (
                                    <div className="flex items-baseline justify-between rounded-lg border bg-muted/40 px-3 py-2.5">
                                        <span className="text-sm text-muted-foreground">{t('Estimated recipients')}</span>
                                        <span className={recipients === 0 ? 'text-lg font-semibold text-destructive tabular-nums' : 'text-lg font-semibold tabular-nums'}>
                                            {recipients === null ? '…' : viewer.number(recipients)}
                                        </span>
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        {canSchedule && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('Sending')}</CardTitle>
                                    <CardDescription>{t('A message is sent only when it is "Ready": at the scheduled time, or when you send it now.')}</CardDescription>
                                </CardHeader>
                                <CardContent className="grid gap-5">
                                    <Field label={t('From')} htmlFor="sender" error={form.errors.sender_identity_id} hint={senders.length === 0 ? t('Administrators add other senders in Administration → Senders.') : undefined}>
                                        <Select
                                            value={form.data.sender_identity_id === null ? 'default' : String(form.data.sender_identity_id)}
                                            onValueChange={(value) => form.setData('sender_identity_id', value === 'default' ? null : Number(value))}
                                        >
                                            <SelectTrigger id="sender" className="w-full">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="default">{defaultSender}</SelectItem>
                                                {senders.map((sender) => (
                                                    <SelectItem key={sender.id} value={String(sender.id)}>
                                                        {sender.name} &lt;{sender.email}&gt;
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </Field>
                                    <Field label={t('Status')} htmlFor="status" error={form.errors.status}>
                                        <Select value={form.data.status} onValueChange={(value) => form.setData('status', value)}>
                                            <SelectTrigger id="status" className="w-full">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="draft">{t('Draft')}</SelectItem>
                                                <SelectItem value="ready">{t('Ready')}</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </Field>
                                    <Field label={t('Scheduled Date and Time')} htmlFor="scheduled" error={form.errors.scheduled_at}>
                                        <Input
                                            id="scheduled"
                                            type="datetime-local"
                                            value={isoToWallClock(scheduled, zone)}
                                            onChange={(event) => form.setData('scheduled_at', event.target.value ? wallClockToIso(event.target.value, zone) : null)}
                                        />
                                    </Field>
                                    <Field label={t('Time zone')} htmlFor="zone">
                                        <TimezoneSelect id="zone" value={zone} onChange={setZone} />
                                    </Field>
                                    {scheduled && (
                                        <p className="text-xs text-muted-foreground">
                                            {t('Goes out :when (:zone).', { when: formatDateTime(scheduled, viewer.locale, zone), zone: zoneLabel(zone, viewer.locale, new Date(scheduled)) })}
                                            {zone !== viewer.organisationZone && (
                                                <>
                                                    {' '}
                                                    {t('In the organisation\'s zone: :when (:zone).', {
                                                        when: formatDateTime(scheduled, viewer.locale, viewer.organisationZone),
                                                        zone: zoneLabel(viewer.organisationZone, viewer.locale, new Date(scheduled)),
                                                    })}
                                                </>
                                            )}
                                        </p>
                                    )}
                                    {exists && can.send && message.status === 'ready' && (
                                        <Button type="button" variant="secondary" onClick={() => setSending(true)} disabled={form.isDirty}>
                                            <Send className="size-4" />
                                            {t('Send Now')}
                                        </Button>
                                    )}
                                </CardContent>
                            </Card>
                        )}
                    </div>
                </div>

                {exists && <EmailPreviewDialog src={`/messages/${message.id}/preview`} open={preview} onOpenChange={setPreview} title={form.data.subject} />}
                {exists && testing && <TestDialog messageId={message.id as string} open onOpenChange={setTesting} />}
                {exists && <VersionHistory basePath={`/messages/${message.id}/versions`} open={history} onOpenChange={setHistory} canDuplicate />}
                <Confirm
                    open={sending}
                    onOpenChange={setSending}
                    title={t('Send Message')}
                    description={t('Are you sure you want to send this message immediately?')}
                    confirmLabel={t('Send Now')}
                    onConfirm={() => router.post(`/messages/${message.id}/send`)}
                />
                <Confirm
                    open={deleting}
                    onOpenChange={setDeleting}
                    title={t('Delete message')}
                    description={t('":subject" will be deleted. This cannot be undone.', { subject: message.subject })}
                    confirmLabel={t('Delete')}
                    destructive
                    onConfirm={() => router.delete(`/messages/${message.id}`)}
                />
            </Page>
        </form>
    );
}
