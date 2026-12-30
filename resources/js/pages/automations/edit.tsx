import { Link, router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowLeft, ArrowUp, Check, Clock, Copy, Mail, MailOpen, Pause, Play, RefreshCw, Tag as TagIcon, Trash2, UserMinus, UserPlus, Webhook, X } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { Confirm } from '@/components/confirm';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Kpi } from '@/components/report-parts';
import { DateTime } from '@/components/date-time';
import { AutomationStatus, ToneBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type Outcome = 'continue' | 'stop';

type Step =
    | { type: 'send'; message_id: string | null }
    | { type: 'wait'; amount: number; unit: 'hours' | 'days' }
    | { type: 'wait_for'; event: 'open' | 'click'; message_id: string | null; amount: number; unit: 'hours' | 'days'; then: Outcome; otherwise: Outcome }
    | { type: 'tag'; action: 'add' | 'remove'; tag_id: string | null }
    | { type: 'webhook'; url: string }
    | { type: 'unsubscribe' };

interface Automation {
    id: number | null;
    name: string;
    status: string;
    trigger: 'subscribed' | 'tag_added' | 'event' | 'inactive';
    trigger_tag_id: string | null;
    trigger_event: string | null;
    trigger_inactive_days: number | null;
    trigger_inactive_emails: number | null;
    webhook_email_path: string | null;
    steps: Step[];
    activated_at: string | null;
}

interface Statistics {
    entered: number;
    inside: number;
    finished: number;
    left: number;
    waiting: Record<string, number>;
    emails: Record<string, { sent: number; opened: number; clicked: number }>;
    webhooks: Record<string, { delivered?: number; failed?: number; pending?: number }>;
}

interface Delivery {
    id: number;
    step: number;
    url: string;
    status: 'pending' | 'delivered' | 'failed';
    response_code: number | null;
    error: string | null;
    attempts: number;
    email: string | null;
    at: string | null;
}

interface Props {
    automation: Automation;
    statistics: Statistics | null;
    tags: Array<{ id: string; name: string }>;
    messages: Array<{ id: string; subject: string; campaign: string | null }>;
    can: { manage: boolean; activate: boolean };
    eventsUrl: string;
    connections: { webhook_url: string; signing_secret: string } | null;
    deliveries: Delivery[];
}

/** Something to copy — an address, a secret, a command — with the button that copies it. */
function Copyable({ value, label, secret = false }: { value: string; label: string; secret?: boolean }) {
    const [copied, setCopied] = useState(false);
    const [shown, setShown] = useState(!secret);

    const copy = () => {
        void navigator.clipboard?.writeText(value).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        });
    };

    return (
        <div className="flex items-center gap-1.5">
            <code className="min-w-0 flex-1 rounded-md border bg-muted/50 px-2.5 py-1.5 font-mono text-xs break-all">{shown ? value : '•'.repeat(24)}</code>
            {secret && (
                <Button type="button" variant="ghost" size="sm" className="h-8 px-2 text-xs" onClick={() => setShown(!shown)}>
                    {shown ? t('Hide') : t('Show')}
                </Button>
            )}
            <Button type="button" variant="ghost" size="icon" className="size-8 shrink-0" aria-label={t('Copy :what', { what: label })} onClick={copy}>
                {copied ? <Check className="size-4 text-success" /> : <Copy className="size-4" />}
            </Button>
        </div>
    );
}

/** One stop of the sequence: an icon on the line, the card beside it. */
function Stop({ icon, tone, last, children }: { icon: ReactNode; tone: 'start' | Step['type']; last?: boolean; children: ReactNode }) {
    const tones = {
        start: 'bg-foreground text-background',
        send: 'bg-chart-1/15 text-chart-1',
        wait: 'bg-muted text-muted-foreground',
        wait_for: 'bg-chart-3/15 text-chart-3',
        tag: 'bg-chart-2/15 text-chart-2',
        webhook: 'bg-chart-4/15 text-chart-4',
        unsubscribe: 'bg-destructive/12 text-destructive',
    };

    return (
        <li className="relative flex gap-4 pb-4 last:pb-0">
            {!last && <span className="absolute top-9 bottom-0 left-[1.0625rem] w-px bg-border" aria-hidden />}
            <span className={cn('relative z-10 flex size-9 shrink-0 items-center justify-center rounded-full', tones[tone])}>{icon}</span>
            <div className="min-w-0 flex-1 rounded-xl border bg-card p-4 shadow-xs">{children}</div>
        </li>
    );
}

export default function AutomationEdit({ automation, statistics, tags, messages, can, eventsUrl, connections, deliveries }: Props) {
    const viewer = useViewer();
    const exists = automation.id !== null;
    const active = automation.status === 'active';
    const locked = active || !can.manage;
    const form = useForm({
        name: automation.name,
        trigger: automation.trigger,
        trigger_tag_id: automation.trigger_tag_id,
        trigger_event: automation.trigger_event ?? '',
        trigger_inactive_days: automation.trigger_inactive_days ?? 90,
        trigger_inactive_emails: automation.trigger_inactive_emails ?? 3,
        webhook_email_path: automation.webhook_email_path ?? '',
        steps: automation.steps,
    });
    const [deleting, setDeleting] = useState(false);
    const [rotating, setRotating] = useState<'webhook_token' | 'signing_secret' | null>(null);
    const eventName = form.data.trigger_event.trim().toLowerCase() || 'purchase';
    const emailPath = form.data.webhook_email_path.trim() || 'email';
    const callsWebhooks = form.data.steps.some((step) => step.type === 'webhook');
    const errors = form.errors as Record<string, string | undefined>;
    const steps = form.data.steps;

    const setSteps = (next: Step[]) => form.setData('steps', next);
    const change = (index: number, patch: Partial<Step>) => setSteps(steps.map((step, position) => (position === index ? ({ ...step, ...patch } as Step) : step)));
    const move = (index: number, by: -1 | 1) => {
        const next = [...steps];
        [next[index], next[index + by]] = [next[index + by], next[index]];
        setSteps(next);
    };
    const used = (index: number) => steps.flatMap((step, position) => (step.type === 'send' && position !== index && step.message_id ? [step.message_id] : []));
    const sentBefore = (index: number) => steps.slice(0, index).flatMap((step) => (step.type === 'send' && step.message_id ? [step.message_id] : []));
    const subject = (id: string) => messages.find((message) => message.id === id)?.subject ?? t('Email');
    const icons: Record<Step['type'], ReactNode> = {
        send: <Mail className="size-4" />,
        wait: <Clock className="size-4" />,
        wait_for: <MailOpen className="size-4" />,
        tag: <TagIcon className="size-4" />,
        webhook: <Webhook className="size-4" />,
        unsubscribe: <UserMinus className="size-4" />,
    };
    const titles: Record<Step['type'], string> = {
        send: t('Send an email'),
        wait: t('Wait'),
        wait_for: t('Wait for an open or a click'),
        tag: t('Change a tag'),
        webhook: t('Call a webhook'),
        unsubscribe: t('Take off the list'),
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (exists) {
            form.put(`/automations/${automation.id}`, { preserveScroll: true });
        } else {
            form.post('/automations');
        }
    };

    return (
        <form onSubmit={submit} className="@container/editor">
            <Page
                title={exists ? form.data.name || t('Automation') : t('New automation')}
                description={t('Each person goes through the steps on their own clock, from the moment they enter.')}
                actions={
                    <>
                        <Button type="button" variant="outline" asChild>
                            <Link href="/automations">
                                <ArrowLeft className="size-4" />
                                {t('Automations')}
                            </Link>
                        </Button>
                        {exists && can.manage && !active && (
                            <Button type="button" variant="outline" className="text-destructive" onClick={() => setDeleting(true)}>
                                <Trash2 className="size-4" />
                                {t('Delete')}
                            </Button>
                        )}
                        {exists && can.activate && active && (
                            <Button type="button" variant="outline" onClick={() => router.post(`/automations/${automation.id}/pause`, {}, { preserveScroll: true })}>
                                <Pause className="size-4" />
                                {t('Pause')}
                            </Button>
                        )}
                        {exists && can.activate && !active && (
                            <Button type="button" variant="outline" disabled={form.isDirty} onClick={() => router.post(`/automations/${automation.id}/activate`, {}, { preserveScroll: true })}>
                                <Play className="size-4" />
                                {t('Switch on')}
                            </Button>
                        )}
                        {can.manage && !active && (
                            <Button type="submit" disabled={form.processing}>
                                {exists ? t('Save') : t('Create')}
                            </Button>
                        )}
                    </>
                }
            >
                <div className="grid grid-cols-1 items-start gap-6 @5xl/editor:grid-cols-3">
                    <div className="grid min-w-0 grid-cols-1 gap-6 @5xl/editor:col-span-2">
                        <Card>
                            <CardContent className="grid gap-5 sm:grid-cols-[1fr_auto] sm:items-end">
                                <Field label={t('Name')} htmlFor="automation-name" error={errors.name}>
                                    <Input id="automation-name" required maxLength={120} disabled={locked} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                                </Field>
                                {exists && (
                                    <div className="pb-2">
                                        <AutomationStatus status={automation.status} />
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        {active && <p className="rounded-lg border border-dashed px-4 py-3 text-sm text-muted-foreground">{t('The automation is on. Pause it to change its steps: people stay where they are in the meantime.')}</p>}

                        <ol className="list-none">
                            <Stop icon={<UserPlus className="size-4" />} tone="start" last={false}>
                                <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">{t('It starts when')}</p>
                                <div className="mt-2 grid gap-3 sm:grid-cols-2">
                                    <Select value={form.data.trigger} disabled={locked} onValueChange={(value) => form.setData('trigger', value as Automation['trigger'])}>
                                        <SelectTrigger className="w-full" aria-label={t('It starts when')}>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="subscribed">{t('somebody confirms their subscription')}</SelectItem>
                                            <SelectItem value="tag_added">{t('somebody receives a tag')}</SelectItem>
                                            <SelectItem value="event">{t('an event arrives from another system')}</SelectItem>
                                            <SelectItem value="inactive">{t('somebody stops opening the emails')}</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    {form.data.trigger === 'event' && (
                                        <Input
                                            aria-label={t('Name of the event')}
                                            aria-invalid={Boolean(errors.trigger_event)}
                                            placeholder="purchase"
                                            maxLength={60}
                                            spellCheck={false}
                                            disabled={locked}
                                            className="font-mono"
                                            value={form.data.trigger_event}
                                            onChange={(event) => form.setData('trigger_event', event.target.value)}
                                        />
                                    )}
                                    {form.data.trigger === 'tag_added' && (
                                        <Select value={form.data.trigger_tag_id ?? ''} disabled={locked} onValueChange={(value) => form.setData('trigger_tag_id', value)}>
                                            <SelectTrigger className="w-full" aria-label={t('Tag')} aria-invalid={Boolean(errors.trigger_tag_id)}>
                                                <SelectValue placeholder={t('Choose a tag')} />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {tags.map((tag) => (
                                                    <SelectItem key={tag.id} value={tag.id}>
                                                        {tag.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    )}
                                </div>
                                {form.data.trigger === 'inactive' && (
                                    <div className="mt-3 flex flex-wrap items-center gap-2 text-sm">
                                        <span>{t('no open and no click for')}</span>
                                        <Input
                                            type="number"
                                            min={7}
                                            max={730}
                                            disabled={locked}
                                            className="w-24"
                                            aria-label={t('Days without opens or clicks')}
                                            aria-invalid={Boolean(errors.trigger_inactive_days)}
                                            value={form.data.trigger_inactive_days}
                                            onChange={(event) => form.setData('trigger_inactive_days', Number(event.target.value))}
                                        />
                                        <span>{t('days, while receiving at least')}</span>
                                        <Input
                                            type="number"
                                            min={1}
                                            max={100}
                                            disabled={locked}
                                            className="w-20"
                                            aria-label={t('Emails received')}
                                            aria-invalid={Boolean(errors.trigger_inactive_emails)}
                                            value={form.data.trigger_inactive_emails}
                                            onChange={(event) => form.setData('trigger_inactive_emails', Number(event.target.value))}
                                        />
                                        <span>{t('emails')}</span>
                                    </div>
                                )}
                                {(errors.trigger_tag_id || errors.trigger_event || errors.webhook_email_path || errors.trigger_inactive_days || errors.trigger_inactive_emails) && (
                                    <p className="mt-2 text-sm font-medium text-destructive" role="alert">
                                        {errors.trigger_tag_id ?? errors.trigger_event ?? errors.webhook_email_path ?? errors.trigger_inactive_days ?? errors.trigger_inactive_emails}
                                    </p>
                                )}
                                {form.data.trigger === 'event' && (
                                    <div className="mt-3 grid gap-4 rounded-lg border border-dashed p-3 text-sm">
                                        <p className="text-pretty text-muted-foreground">
                                            {t('Another system — a shop, a booking tool, a form, Zapier, n8n — tells the newsletter that this happened to a subscriber. There are two ways to say it; both only work for people already on the list.')}
                                        </p>
                                        <div className="grid gap-1.5">
                                            <p className="font-medium">{t('With an API token')}</p>
                                            <Copyable label={t('the command')} value={`curl -X POST ${eventsUrl} -H "Authorization: Bearer TOKEN" -H "Content-Type: application/json" -d '{"event":"${eventName}","email":"ada@example.com","data":{"order":"A-1042"}}'`} />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <p className="font-medium">{t('With a webhook, for systems that can only call an address')}</p>
                                            {connections ? (
                                                <>
                                                    <Copyable label={t('the address')} value={connections.webhook_url} />
                                                    <p className="text-xs text-pretty text-muted-foreground">{t('POST, as JSON or as a form. The address is the secret: whoever knows it can send this event.')}</p>
                                                </>
                                            ) : (
                                                <p className="text-xs text-muted-foreground">{exists ? t('Only who can change automations sees the address.') : t('The automation gets its own address when it is created.')}</p>
                                            )}
                                            <div className="flex flex-wrap items-center gap-2">
                                                <label htmlFor="email-path" className="text-xs text-muted-foreground">
                                                    {t('The email is read from')}
                                                </label>
                                                <Input
                                                    id="email-path"
                                                    className="h-8 w-56 font-mono text-xs"
                                                    placeholder="email"
                                                    maxLength={120}
                                                    spellCheck={false}
                                                    disabled={locked}
                                                    value={form.data.webhook_email_path}
                                                    onChange={(event) => form.setData('webhook_email_path', event.target.value)}
                                                />
                                                <span className="text-xs text-muted-foreground">{t('for example :sample', { sample: `{"${emailPath.split('.').join('":{"')}":"ada@example.com"${'}'.repeat(emailPath.split('.').length)}` })}</span>
                                            </div>
                                        </div>
                                    </div>
                                )}
                                <p className="mt-2 text-xs text-muted-foreground">
                                    {form.data.trigger === 'inactive'
                                        ? t('People already inactive when the automation is switched on enter it too, and each person goes through it once. People who asked not to be tracked never enter: nothing could tell whether they read.')
                                        : t('Only people who arrive after the automation is switched on enter it, and each person goes through it once.')}
                                </p>
                            </Stop>

                            {steps.map((step, index) => {
                                const waiting = statistics?.waiting[String(index + 1)] ?? 0;
                                const email = step.type === 'send' && step.message_id ? statistics?.emails[step.message_id] : undefined;

                                return (
                                    <Stop
                                        key={index}
                                        tone={step.type}
                                        last={index === steps.length - 1 && locked}
                                        icon={icons[step.type]}
                                    >
                                        <div className="flex items-start justify-between gap-3">
                                            <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">{titles[step.type]}</p>
                                            {!locked && (
                                                <div className="-mt-1.5 -mr-1.5 flex">
                                                    <Button type="button" variant="ghost" size="icon" className="size-7" disabled={index === 0} aria-label={t('Move up')} onClick={() => move(index, -1)}>
                                                        <ArrowUp className="size-3.5" />
                                                    </Button>
                                                    <Button type="button" variant="ghost" size="icon" className="size-7" disabled={index === steps.length - 1} aria-label={t('Move down')} onClick={() => move(index, 1)}>
                                                        <ArrowDown className="size-3.5" />
                                                    </Button>
                                                    <Button type="button" variant="ghost" size="icon" className="size-7" aria-label={t('Remove step')} onClick={() => setSteps(steps.filter((_, position) => position !== index))}>
                                                        <X className="size-3.5" />
                                                    </Button>
                                                </div>
                                            )}
                                        </div>

                                        {step.type === 'send' && (
                                            <div className="mt-2 grid gap-2">
                                                <Select value={step.message_id ?? ''} disabled={locked} onValueChange={(value) => change(index, { message_id: value })}>
                                                    <SelectTrigger className="w-full" aria-label={t('Message')}>
                                                        <SelectValue placeholder={t('Choose a draft message')} />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {messages
                                                            .filter((message) => !used(index).includes(message.id))
                                                            .map((message) => (
                                                                <SelectItem key={message.id} value={message.id}>
                                                                    {message.subject}
                                                                    {message.campaign && <span className="text-muted-foreground"> · {message.campaign}</span>}
                                                                </SelectItem>
                                                            ))}
                                                    </SelectContent>
                                                </Select>
                                                {step.message_id && (
                                                    <p className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
                                                        {email && (
                                                            <span className="tabular-nums">
                                                                {t(':sent sent · :opened opened · :clicked clicked', {
                                                                    sent: viewer.number(email.sent),
                                                                    opened: viewer.number(email.opened),
                                                                    clicked: viewer.number(email.clicked),
                                                                })}
                                                            </span>
                                                        )}
                                                        <Link href={`/messages/${step.message_id}/edit`} className="font-medium text-foreground hover:underline">
                                                            {t('Edit the email')}
                                                        </Link>
                                                        {email && email.sent > 0 && (
                                                            <Link href={`/messages/${step.message_id}`} className="font-medium text-foreground hover:underline">
                                                                {t('Open the report')}
                                                            </Link>
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                        )}

                                        {step.type === 'wait' && (
                                            <div className="mt-2 flex flex-wrap items-center gap-2">
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    max={365}
                                                    disabled={locked}
                                                    className="w-24"
                                                    aria-label={t('How long')}
                                                    value={step.amount}
                                                    onChange={(event) => change(index, { amount: Number(event.target.value) })}
                                                />
                                                <Select value={step.unit} disabled={locked} onValueChange={(value) => change(index, { unit: value as 'hours' | 'days' })}>
                                                    <SelectTrigger className="w-32" aria-label={t('Unit')}>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="hours">{t('hours')}</SelectItem>
                                                        <SelectItem value="days">{t('days')}</SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                {waiting > 0 && <span className="text-xs text-muted-foreground tabular-nums">{t(':count waiting here', { count: viewer.number(waiting) })}</span>}
                                            </div>
                                        )}

                                        {step.type === 'wait_for' && (
                                            <div className="mt-2 grid gap-3">
                                                <div className="grid gap-2 sm:grid-cols-[auto_1fr]">
                                                    <Select value={step.event} disabled={locked} onValueChange={(value) => change(index, { event: value as 'open' | 'click' })}>
                                                        <SelectTrigger className="w-full sm:w-44" aria-label={t('What to wait for')}>
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="open">{t('until they open')}</SelectItem>
                                                            <SelectItem value="click">{t('until they click in')}</SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                    <Select value={step.message_id ?? ''} disabled={locked} onValueChange={(value) => change(index, { message_id: value })}>
                                                        <SelectTrigger className="w-full" aria-label={t('Email')} aria-invalid={sentBefore(index).length === 0}>
                                                            <SelectValue placeholder={sentBefore(index).length === 0 ? t('Put an email before this step') : t('Choose an email')} />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {sentBefore(index).map((id) => (
                                                                <SelectItem key={id} value={id}>
                                                                    {subject(id)}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectContent>
                                                    </Select>
                                                </div>
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="text-sm text-muted-foreground">{t('for at most')}</span>
                                                    <Input
                                                        type="number"
                                                        min={1}
                                                        max={365}
                                                        disabled={locked}
                                                        className="w-24"
                                                        aria-label={t('How long')}
                                                        value={step.amount}
                                                        onChange={(event) => change(index, { amount: Number(event.target.value) })}
                                                    />
                                                    <Select value={step.unit} disabled={locked} onValueChange={(value) => change(index, { unit: value as 'hours' | 'days' })}>
                                                        <SelectTrigger className="w-32" aria-label={t('Unit')}>
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="hours">{t('hours')}</SelectItem>
                                                            <SelectItem value="days">{t('days')}</SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                    {waiting > 0 && <span className="text-xs text-muted-foreground tabular-nums">{t(':count waiting here', { count: viewer.number(waiting) })}</span>}
                                                </div>
                                                <div className="grid gap-2 sm:grid-cols-2">
                                                    {(
                                                        [
                                                            ['then', step.event === 'click' ? t('If they click') : t('If they open')],
                                                            ['otherwise', t('If not, when the time is over')],
                                                        ] as Array<['then' | 'otherwise', string]>
                                                    ).map(([key, label]) => (
                                                        <div key={key} className="grid gap-1">
                                                            <span className="text-xs text-muted-foreground">{label}</span>
                                                            <Select value={step[key]} disabled={locked} onValueChange={(value) => change(index, { [key]: value as Outcome })}>
                                                                <SelectTrigger className="w-full" aria-label={label}>
                                                                    <SelectValue />
                                                                </SelectTrigger>
                                                                <SelectContent>
                                                                    <SelectItem value="continue">{t('go on with the next steps')}</SelectItem>
                                                                    <SelectItem value="stop">{t('stop here: the automation is over for them')}</SelectItem>
                                                                </SelectContent>
                                                            </Select>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        )}

                                        {step.type === 'unsubscribe' && (
                                            <p className="mt-2 text-sm text-pretty text-muted-foreground">
                                                {t('The person is unsubscribed, with "inactive" as the reason, and receives nothing more. Only tags and webhooks can follow.')}
                                            </p>
                                        )}

                                        {step.type === 'webhook' && (
                                            <div className="mt-2 grid gap-2">
                                                <Input
                                                    type="url"
                                                    aria-label={t('Address to call')}
                                                    placeholder="https://example.com/hooks/newsletter"
                                                    maxLength={500}
                                                    spellCheck={false}
                                                    disabled={locked}
                                                    className="font-mono text-sm"
                                                    value={step.url}
                                                    onChange={(event) => change(index, { url: event.target.value })}
                                                />
                                                <p className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
                                                    <span>{t('A signed POST with who the person is and what let them in. The sequence goes on without waiting for the answer.')}</span>
                                                    {statistics?.webhooks[String(index)] && (
                                                        <span className="tabular-nums">
                                                            {t(':delivered delivered · :failed failed · :pending on their way', {
                                                                delivered: viewer.number(statistics.webhooks[String(index)].delivered ?? 0),
                                                                failed: viewer.number(statistics.webhooks[String(index)].failed ?? 0),
                                                                pending: viewer.number(statistics.webhooks[String(index)].pending ?? 0),
                                                            })}
                                                        </span>
                                                    )}
                                                </p>
                                            </div>
                                        )}

                                        {step.type === 'tag' && (
                                            <div className="mt-2 grid gap-2 sm:grid-cols-2">
                                                <Select value={step.action} disabled={locked} onValueChange={(value) => change(index, { action: value as 'add' | 'remove' })}>
                                                    <SelectTrigger className="w-full" aria-label={t('Action')}>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="add">{t('Give the tag')}</SelectItem>
                                                        <SelectItem value="remove">{t('Take the tag away')}</SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                <Select value={step.tag_id ?? ''} disabled={locked} onValueChange={(value) => change(index, { tag_id: value })}>
                                                    <SelectTrigger className="w-full" aria-label={t('Tag')}>
                                                        <SelectValue placeholder={t('Choose a tag')} />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {tags.map((tag) => (
                                                            <SelectItem key={tag.id} value={tag.id}>
                                                                {tag.name}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        )}
                                    </Stop>
                                );
                            })}

                            {!locked && (
                                <li className="relative flex gap-4">
                                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full border border-dashed text-muted-foreground">+</span>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Button type="button" variant="outline" size="sm" onClick={() => setSteps([...steps, { type: 'send', message_id: null }])}>
                                            <Mail className="size-4" />
                                            {t('Email')}
                                        </Button>
                                        <Button type="button" variant="outline" size="sm" onClick={() => setSteps([...steps, { type: 'wait', amount: 1, unit: 'days' }])}>
                                            <Clock className="size-4" />
                                            {t('Wait')}
                                        </Button>
                                        <Button type="button" variant="outline" size="sm" onClick={() => setSteps([...steps, { type: 'tag', action: 'add', tag_id: null }])}>
                                            <TagIcon className="size-4" />
                                            {t('Tag')}
                                        </Button>
                                        <Button type="button" variant="outline" size="sm" onClick={() => setSteps([...steps, { type: 'webhook', url: '' }])}>
                                            <Webhook className="size-4" />
                                            {t('Webhook')}
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setSteps([...steps, { type: 'wait_for', event: 'open', message_id: sentBefore(steps.length).at(-1) ?? null, amount: 3, unit: 'days', then: 'continue', otherwise: 'continue' }])
                                            }
                                        >
                                            <MailOpen className="size-4" />
                                            {t('Wait for an open')}
                                        </Button>
                                        <Button type="button" variant="outline" size="sm" onClick={() => setSteps([...steps, { type: 'unsubscribe' }])}>
                                            <UserMinus className="size-4" />
                                            {t('Take off the list')}
                                        </Button>
                                    </div>
                                </li>
                            )}
                        </ol>

                        {errors.steps && (
                            <p className="text-sm font-medium text-destructive" role="alert">
                                {errors.steps}
                            </p>
                        )}
                    </div>

                    <div className="grid min-w-0 grid-cols-1 gap-6">
                        {statistics && (
                            <div className="grid grid-cols-2 gap-4">
                                <Kpi label={t('Entered')} value={viewer.number(statistics.entered)} />
                                <Kpi label={t('Inside now')} value={viewer.number(statistics.inside)} />
                                <Kpi label={t('Finished')} value={viewer.number(statistics.finished)} />
                                <Kpi label={t('Left before the end')} value={viewer.number(statistics.left)} />
                            </div>
                        )}
                        {callsWebhooks && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('Webhook calls')}</CardTitle>
                                    <CardDescription>{t('Every call is signed, so the other side can tell it is yours.')}</CardDescription>
                                </CardHeader>
                                <CardContent className="grid gap-4 text-sm">
                                    {connections ? (
                                        <div className="grid gap-1.5">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <p className="font-medium">{t('Signing secret')}</p>
                                                <Button type="button" variant="ghost" size="sm" className="h-7 px-2 text-xs" onClick={() => setRotating('signing_secret')}>
                                                    <RefreshCw className="size-3.5" />
                                                    {t('New one')}
                                                </Button>
                                            </div>
                                            <Copyable secret label={t('the signing secret')} value={connections.signing_secret} />
                                            <p className="text-xs text-pretty text-muted-foreground">
                                                {t('The header X-Newsletter-Signature holds t=<time>,v1=<signature>: the signature is the HMAC-SHA256 of "<time>.<body>" with this secret.')}
                                            </p>
                                        </div>
                                    ) : (
                                        <p className="text-xs text-muted-foreground">{exists ? t('Only who can change automations sees the signing secret.') : t('The automation gets its signing secret when it is created.')}</p>
                                    )}
                                    {deliveries.length > 0 && (
                                        <ul className="grid gap-2.5 border-t pt-4">
                                            {deliveries.map((delivery) => (
                                                <li key={delivery.id} className="grid gap-0.5">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <ToneBadge tone={delivery.status === 'delivered' ? 'success' : delivery.status === 'failed' ? 'danger' : 'neutral'}>
                                                            {delivery.status === 'delivered' ? t('delivered') : delivery.status === 'failed' ? t('failed') : t('on its way')}
                                                            {delivery.response_code ? ` · ${delivery.response_code}` : ''}
                                                        </ToneBadge>
                                                        <span className="text-xs text-muted-foreground">{delivery.at && <DateTime value={delivery.at} />}</span>
                                                    </div>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        {t('Step :step', { step: delivery.step })}
                                                        {delivery.email ? ` · ${delivery.email}` : ''}
                                                        {delivery.attempts > 1 ? ` · ${t(':count attempts', { count: delivery.attempts })}` : ''}
                                                    </p>
                                                    {delivery.status !== 'delivered' && delivery.error && <p className="text-xs break-words text-muted-foreground">{delivery.error}</p>}
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    <p className="border-t pt-4 text-xs text-pretty text-muted-foreground">
                                        {t('A call that times out or gets a 5xx is tried again after 1, 5 and 30 minutes; any other refusal is final. Private and local addresses are not called.')}
                                    </p>
                                </CardContent>
                            </Card>
                        )}
                        {form.data.trigger === 'event' && connections && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('Incoming address')}</CardTitle>
                                    <CardDescription>{t('If it ends up in the wrong hands, make a new one: the old one stops working at once.')}</CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setRotating('webhook_token')}>
                                        <RefreshCw className="size-4" />
                                        {t('Make a new address')}
                                    </Button>
                                </CardContent>
                            </Card>
                        )}
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('How it works')}</CardTitle>
                                <CardDescription>{t('Emails are ordinary draft messages: write them under Messages, then choose them here.')}</CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-3 text-sm text-muted-foreground">
                                <p>{t('A message chosen here stays a draft and can no longer be sent to a whole audience. You can keep editing it: people who reach the step later receive the new version.')}</p>
                                <p>{t('Whoever unsubscribes, bounces or is deleted leaves the automation. Whoever is taking a break continues when the break is over.')}</p>
                                <p>{t('Opens, clicks and unsubscribes of each email are in the report of its message.')}</p>
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </Page>

            <Confirm
                open={deleting}
                onOpenChange={setDeleting}
                title={t('Delete :name?', { name: automation.name })}
                description={t('People inside stop receiving its emails. What was already sent stays in the reports.')}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => router.delete(`/automations/${automation.id}`, { onFinish: () => setDeleting(false) })}
            />
            <Confirm
                open={rotating !== null}
                onOpenChange={(open) => !open && setRotating(null)}
                title={rotating === 'webhook_token' ? t('Make a new incoming address?') : t('Make a new signing secret?')}
                description={
                    rotating === 'webhook_token'
                        ? t('The address in use stops working at once. Whoever posts events to it must be given the new one.')
                        : t('The secret in use stops working at once. Whoever checks the signature of your calls must be given the new one.')
                }
                confirmLabel={t('Make a new one')}
                onConfirm={() => router.post(`/automations/${automation.id}/rotate`, { secret: rotating }, { preserveScroll: true, onFinish: () => setRotating(null) })}
            />
        </form>
    );
}
