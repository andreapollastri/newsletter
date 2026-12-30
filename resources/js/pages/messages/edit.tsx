import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, ChevronDown, CircleAlert, CircleCheck, Copy, Eye, FlaskConical, History, Send, Trash2, TriangleAlert } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import { BlockEditor, withIds, withoutIds, type Block, type SavedBlock } from '@/components/block-editor';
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
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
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
    automated?: boolean;
    scheduled_at: string | null;
    tag_ids: string[];
    excluded_tag_ids: string[];
    segment_id: number | null;
    preheader: string;
    sender_identity_id: number | null;
    text_content: string;
    ab_test: AbTestSettings | null;
    blocks: unknown[] | null;
}

interface AbTestSettings {
    enabled: boolean;
    variants: Array<{ key?: string; subject: string }>;
    sample_percent: number;
    metric: string;
    hours: number;
    automatic: boolean;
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
    savedBlocks: SavedBlock[];
    can: { update: boolean; delete: boolean; send: boolean };
}

function TestDialog({ messageId, open, onOpenChange }: { messageId: string; open: boolean; onOpenChange: (open: boolean) => void }) {
    const viewer = useViewer();
    const form = useForm({ test_email: viewer.user?.email ?? '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        event.stopPropagation();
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
            <CardContent className="grid grid-cols-1 gap-4">
                <ul className={`divide-y empty:hidden ${stale ? 'opacity-60' : ''}`}>
                    {shown.map((item) => (
                        <li key={item.key} className="flex gap-2.5 py-3 text-sm first:pt-0 last:pb-0">
                            {item.level === 'problem' ? (
                                <CircleAlert className="mt-0.5 size-4 shrink-0 text-destructive" aria-label={t('Problem')} />
                            ) : item.level === 'warning' ? (
                                <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" aria-label={t('Advice')} />
                            ) : (
                                <CircleCheck className="mt-0.5 size-4 shrink-0 text-success" aria-label={t('Fine')} />
                            )}
                            <div className="min-w-0 space-y-1">
                                <div className="font-medium">{item.title}</div>
                                {item.detail && <div className="text-muted-foreground">{item.detail}</div>}
                            </div>
                        </li>
                    ))}
                </ul>
                {items.some((item) => item.level === 'ok') && (
                    <Button type="button" variant="outline" size="sm" aria-expanded={showAll} className="h-auto min-h-8 whitespace-normal" onClick={() => setShowAll(!showAll)}>
                        <ChevronDown className={showAll ? 'rotate-180' : undefined} />
                        {showAll ? t('Show only what needs a look') : t('Show all :count checks', { count: items.length })}
                    </Button>
                )}
            </CardContent>
        </Card>
    );
}

export default function MessageEdit({ message, campaigns, templates, tags, segments, senders, defaultSender, checklist, canSchedule, savedBlocks, can }: Props) {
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
        ab_test: (message.ab_test ?? { enabled: false, variants: [{ subject: '' }], sample_percent: 20, metric: 'opens', hours: 4, automatic: true }) as AbTestSettings,
    });
    // Written in blocks, or as one rich text: the blocks live here and travel with the form when it is saved.
    const [blocks, setBlocks] = useState<Block[] | null>(message.blocks === null ? null : withIds(message.blocks));
    const [blocksChanged, setBlocksChanged] = useState(false);
    const changeBlocks = (next: Block[] | null) => {
        setBlocks(next);
        setBlocksChanged(true);
    };
    const dirty = form.isDirty || blocksChanged;
    const test = form.data.ab_test;
    const setTest = (changes: Partial<AbTestSettings>) => form.setData('ab_test', { ...test, ...changes });
    const [writingText, setWritingText] = useState(message.text_content !== '');
    const [zone, setZone] = useState(viewer.zone);
    const [recipients, setRecipients] = useState<number | null>(null);
    const [preview, setPreview] = useState(false);
    const [testing, setTesting] = useState(false);
    const [history, setHistory] = useState(false);
    const [sending, setSending] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [leavingBlocks, setLeavingBlocks] = useState(false);
    const exists = message.id !== null;
    const hasChecklist = exists && checklist.length > 0;
    const settingsLayout = blocks === null
        ? '@2xl/editor:grid-cols-2 @5xl/editor:grid-cols-1'
        : '@2xl/editor:grid-cols-2 @5xl/editor:col-span-3';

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
        form.transform((data) => ({ ...data, blocks: blocks === null ? null : withoutIds(blocks) }));
        if (exists) {
            form.put(`/messages/${message.id}`, { preserveScroll: true, onSuccess: () => setBlocksChanged(false) });
        } else {
            form.post('/messages');
        }
    };

    const toBlocks = () => changeBlocks(form.data.html_content.replace(/<[^>]+>/g, '').trim() === '' ? [] : withIds([{ type: 'text', html: form.data.html_content }]));

    // Back to one rich text: the server writes the HTML of the blocks, which then is edited as text.
    const toSimple = () => {
        if (blocks === null || blocks.length === 0) {
            changeBlocks(null);

            return;
        }
        request<{ html: string }>('/messages/blocks/preview', { method: 'POST', body: { blocks: withoutIds(blocks), body: true } })
            .then((data) => {
                form.setData('html_content', data.html);
                changeBlocks(null);
            })
            .catch((error: Error) => toast.error(error.message));
    };

    const scheduled = form.data.scheduled_at;

    const startFromHtml = async () => {
        try {
            // In blocks, the content to read is the HTML the server draws from them.
            const html = blocks !== null && blocks.length > 0 ? (await request<{ html: string }>('/messages/blocks/preview', { method: 'POST', body: { blocks: withoutIds(blocks), body: true } })).html : form.data.html_content;
            const data = await request<{ text: string }>('/messages/plain-text', { method: 'POST', body: { template_id: form.data.template_id || null, html_content: html || '<p></p>' } });
            form.setData('text_content', data.text);
        } catch {
            // The box stays as it is: the automatic version is written when the message goes out anyway.
        }
    };

    return (
        <form onSubmit={submit} className="@container/editor">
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
                            <Button type="button" variant="outline" onClick={() => setPreview(true)} disabled={dirty} title={dirty ? t('Save to preview the latest changes.') : undefined}>
                                <Eye className="size-4" />
                                {t('Preview')}
                            </Button>
                        )}
                        {exists && can.send && (
                            <Button type="button" variant="outline" onClick={() => setTesting(true)} disabled={dirty}>
                                <FlaskConical className="size-4" />
                                {t('Send Test')}
                            </Button>
                        )}
                        {exists && (
                            <Button type="button" variant="outline" onClick={() => setHistory(true)} disabled={dirty} title={dirty ? t('Save first: the history shows what was saved.') : undefined}>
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
                <div className="grid grid-cols-1 items-start gap-6 @5xl/editor:grid-cols-3">
                    <Card className={blocks === null ? 'min-w-0 @5xl/editor:col-span-2' : 'min-w-0 @5xl/editor:col-span-3'}>
                        <CardHeader>
                            <CardTitle>{t('Content')}</CardTitle>
                        </CardHeader>
                        <CardContent className="grid grid-cols-1 gap-5">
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
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <p className="text-sm font-medium">{t('Message Content')}</p>
                                    <p className="text-xs text-muted-foreground">{t('It takes the place of {{body}} in the template.')}</p>
                                </div>
                                <Tabs value={blocks === null ? 'simple' : 'blocks'} onValueChange={(mode) => (mode === 'blocks' ? toBlocks() : setLeavingBlocks(true))}>
                                    <TabsList>
                                        <TabsTrigger value="simple">{t('Simple')}</TabsTrigger>
                                        <TabsTrigger value="blocks">{t('Blocks')}</TabsTrigger>
                                    </TabsList>
                                </Tabs>
                            </div>
                            {blocks === null ? (
                                <Field error={form.errors.html_content} hint={t('Placeholders: {{name}}, {{email}}')}>
                                    <RichEditor value={form.data.html_content} onChange={(html) => form.setData('html_content', html)} invalid={!!form.errors.html_content} />
                                </Field>
                            ) : (
                                <BlockEditor blocks={blocks} onChange={changeBlocks} templateId={form.data.template_id || null} saved={savedBlocks} error={(form.errors as Record<string, string | undefined>).blocks} />
                            )}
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
                                            <Button type="button" variant="outline" size="sm" onClick={() => void startFromHtml()}>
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
                                            void startFromHtml();
                                        }}
                                    >
                                        {t('Write it by hand')}
                                    </Button>
                                )}
                            </Field>
                        </CardContent>
                    </Card>

                    <div className={`grid min-w-0 grid-cols-1 items-start gap-6 wrap-anywhere [&>div]:min-w-0 ${settingsLayout}`}>
                        {hasChecklist && <Checklist items={checklist} stale={dirty} />}

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Recipients')}</CardTitle>
                                <CardDescription>{t('If no tag is selected, every confirmed subscriber receives the message.')}</CardDescription>
                            </CardHeader>
                            <CardContent className="grid grid-cols-1 gap-5">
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
                                    <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 rounded-lg border bg-muted/40 px-3 py-2.5">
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
                                    <div className="flex items-center justify-between gap-3">
                                        <CardTitle className="leading-snug">{t('A/B test of the subject')}</CardTitle>
                                        <Switch checked={test.enabled} onCheckedChange={(checked) => setTest({ enabled: checked })} aria-label={t('A/B test of the subject')} />
                                    </div>
                                    <CardDescription>{t('A part of the audience gets one of the subjects; the best one goes to everybody else.')}</CardDescription>
                                </CardHeader>
                                {test.enabled && (
                                    <CardContent className="grid grid-cols-1 gap-5">
                                        <div className="grid gap-2">
                                            <span className="text-sm font-medium">{t('Subjects')}</span>
                                            <div className="flex items-center gap-2">
                                                <span className="w-5 text-sm font-medium text-muted-foreground">A</span>
                                                <Input readOnly disabled value={form.data.subject} aria-label={t('Subject A')} />
                                            </div>
                                            {test.variants.map((variant, index) => (
                                                <div key={index} className="flex items-center gap-2">
                                                    <span className="w-5 text-sm font-medium text-muted-foreground">{'BCD'[index]}</span>
                                                    <Input
                                                        maxLength={255}
                                                        value={variant.subject}
                                                        aria-label={t('Subject :letter', { letter: 'BCD'[index] })}
                                                        onChange={(event) => setTest({ variants: test.variants.map((item, position) => (position === index ? { ...item, subject: event.target.value } : item)) })}
                                                    />
                                                    {test.variants.length > 1 && (
                                                        <Button type="button" variant="ghost" size="icon" aria-label={t('Remove')} onClick={() => setTest({ variants: test.variants.filter((_, position) => position !== index) })}>
                                                            <Trash2 className="size-4" />
                                                        </Button>
                                                    )}
                                                </div>
                                            ))}
                                            {(form.errors as Record<string, string | undefined>)['ab_test.variants'] && <p className="text-sm text-destructive">{(form.errors as Record<string, string | undefined>)['ab_test.variants']}</p>}
                                            {test.variants.length < 3 && (
                                                <Button type="button" variant="outline" size="sm" className="justify-self-start" onClick={() => setTest({ variants: [...test.variants, { subject: '' }] })}>
                                                    {t('Add a subject')}
                                                </Button>
                                            )}
                                        </div>
                                        <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,9rem),1fr))] items-start gap-5">
                                            <Field label={t('Test group')} htmlFor="ab-sample" error={(form.errors as Record<string, string | undefined>)['ab_test.sample_percent']} hint={t('% of the audience, split evenly.')}>
                                                <Input id="ab-sample" type="number" min={10} max={50} value={test.sample_percent} onChange={(event) => setTest({ sample_percent: Number(event.target.value) })} />
                                            </Field>
                                            <Field label={t('Lasts')} htmlFor="ab-hours" error={(form.errors as Record<string, string | undefined>)['ab_test.hours']} hint={t('Hours before the winner goes out.')}>
                                                <Input id="ab-hours" type="number" min={1} max={72} value={test.hours} onChange={(event) => setTest({ hours: Number(event.target.value) })} />
                                            </Field>
                                        </div>
                                        <Field label={t('The winner is the subject with more')} htmlFor="ab-metric" hint={t('Clicks say more than opens, which mail programs partly make on their own — but they need links in the message.')}>
                                            <Select value={test.metric} onValueChange={(value) => setTest({ metric: value })}>
                                                <SelectTrigger id="ab-metric" className="w-full">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="opens">{t('People who opened')}</SelectItem>
                                                    <SelectItem value="clicks">{t('People who clicked')}</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </Field>
                                        <label htmlFor="ab-automatic" className="flex items-start justify-between gap-4 text-sm">
                                            <span className="grid gap-0.5">
                                                <span className="font-medium">{t('Send the winner on its own')}</span>
                                                <span className="text-muted-foreground">{t('Off: the test waits until somebody picks the winner on the page of the message.')}</span>
                                            </span>
                                            <Switch id="ab-automatic" checked={test.automatic} onCheckedChange={(checked) => setTest({ automatic: checked })} />
                                        </label>
                                        <p className="text-xs text-muted-foreground">{t('With fewer than :count recipients per subject in the test group the test is skipped and subject A goes to everyone.', { count: 10 })}</p>
                                    </CardContent>
                                )}
                            </Card>
                        )}

                        {canSchedule && (
                            <Card className="odd:col-span-full">
                                <CardHeader>
                                    <CardTitle>{t('Sending')}</CardTitle>
                                    <CardDescription>{t('A message is sent only when it is "Ready": at the scheduled time, or when you send it now.')}</CardDescription>
                                </CardHeader>
                                <CardContent className="grid grid-cols-1 gap-5">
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
                                    <Field
                                        label={t('Status')}
                                        htmlFor="status"
                                        error={form.errors.status}
                                        hint={message.automated ? t('An automation sends this message, one person at a time: it stays a draft, and audience and schedule do not apply.') : undefined}
                                    >
                                        <Select value={form.data.status} disabled={message.automated} onValueChange={(value) => form.setData('status', value)}>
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
                                        <Button type="button" variant="secondary" onClick={() => setSending(true)} disabled={dirty}>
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
                    open={leavingBlocks}
                    onOpenChange={setLeavingBlocks}
                    title={t('Go back to the simple editor?')}
                    description={t('The blocks become one text that you edit as a whole. It cannot be split into blocks again.')}
                    confirmLabel={t('Use the simple editor')}
                    onConfirm={() => {
                        setLeavingBlocks(false);
                        toSimple();
                    }}
                />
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
