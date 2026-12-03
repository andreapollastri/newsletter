import { Link, router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowLeft, ArrowUp, Clock, Mail, Pause, Play, Tag as TagIcon, Trash2, UserPlus, X } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { Confirm } from '@/components/confirm';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Kpi } from '@/components/report-parts';
import { AutomationStatus } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type Step =
    | { type: 'send'; message_id: string | null }
    | { type: 'wait'; amount: number; unit: 'hours' | 'days' }
    | { type: 'tag'; action: 'add' | 'remove'; tag_id: string | null };

interface Automation {
    id: number | null;
    name: string;
    status: string;
    trigger: 'subscribed' | 'tag_added';
    trigger_tag_id: string | null;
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
}

interface Props {
    automation: Automation;
    statistics: Statistics | null;
    tags: Array<{ id: string; name: string }>;
    messages: Array<{ id: string; subject: string; campaign: string | null }>;
    can: { manage: boolean; activate: boolean };
}

/** One stop of the sequence: an icon on the line, the card beside it. */
function Stop({ icon, tone, last, children }: { icon: ReactNode; tone: 'start' | 'send' | 'wait' | 'tag'; last?: boolean; children: ReactNode }) {
    const tones = {
        start: 'bg-foreground text-background',
        send: 'bg-chart-1/15 text-chart-1',
        wait: 'bg-muted text-muted-foreground',
        tag: 'bg-chart-2/15 text-chart-2',
    };

    return (
        <li className="relative flex gap-4 pb-4 last:pb-0">
            {!last && <span className="absolute top-9 bottom-0 left-[1.0625rem] w-px bg-border" aria-hidden />}
            <span className={cn('relative z-10 flex size-9 shrink-0 items-center justify-center rounded-full', tones[tone])}>{icon}</span>
            <div className="min-w-0 flex-1 rounded-xl border bg-card p-4 shadow-xs">{children}</div>
        </li>
    );
}

export default function AutomationEdit({ automation, statistics, tags, messages, can }: Props) {
    const viewer = useViewer();
    const exists = automation.id !== null;
    const active = automation.status === 'active';
    const locked = active || !can.manage;
    const form = useForm({ name: automation.name, trigger: automation.trigger, trigger_tag_id: automation.trigger_tag_id, steps: automation.steps });
    const [deleting, setDeleting] = useState(false);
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

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (exists) {
            form.put(`/automations/${automation.id}`, { preserveScroll: true });
        } else {
            form.post('/automations');
        }
    };

    return (
        <form onSubmit={submit}>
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
                <div className="grid items-start gap-6 lg:grid-cols-3">
                    <div className="grid gap-6 lg:col-span-2">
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
                                        </SelectContent>
                                    </Select>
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
                                {errors.trigger_tag_id && (
                                    <p className="mt-2 text-sm font-medium text-destructive" role="alert">
                                        {errors.trigger_tag_id}
                                    </p>
                                )}
                                <p className="mt-2 text-xs text-muted-foreground">{t('Only people who arrive after the automation is switched on enter it, and each person goes through it once.')}</p>
                            </Stop>

                            {steps.map((step, index) => {
                                const waiting = statistics?.waiting[String(index + 1)] ?? 0;
                                const email = step.type === 'send' && step.message_id ? statistics?.emails[step.message_id] : undefined;

                                return (
                                    <Stop
                                        key={index}
                                        tone={step.type}
                                        last={index === steps.length - 1 && locked}
                                        icon={step.type === 'send' ? <Mail className="size-4" /> : step.type === 'wait' ? <Clock className="size-4" /> : <TagIcon className="size-4" />}
                                    >
                                        <div className="flex items-start justify-between gap-3">
                                            <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                                {step.type === 'send' ? t('Send an email') : step.type === 'wait' ? t('Wait') : t('Change a tag')}
                                            </p>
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

                    <div className="grid gap-6">
                        {statistics && (
                            <div className="grid grid-cols-2 gap-4">
                                <Kpi label={t('Entered')} value={viewer.number(statistics.entered)} />
                                <Kpi label={t('Inside now')} value={viewer.number(statistics.inside)} />
                                <Kpi label={t('Finished')} value={viewer.number(statistics.finished)} />
                                <Kpi label={t('Left before the end')} value={viewer.number(statistics.left)} />
                            </div>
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
        </form>
    );
}
