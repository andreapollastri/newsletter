import { router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Copy, Inbox, Mails, MoreHorizontal, Plus, Webhook } from 'lucide-react';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { toast } from 'sonner';
import { Confirm } from '@/components/confirm';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { PasswordInput } from '@/components/password-input';
import { ToneBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardAction, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Empty, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { Input } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { useViewer } from '@/hooks/use-viewer';
import { request } from '@/lib/http';
import { msg, t } from '@/lib/i18n';

interface DriverField {
    key: string;
    label: string;
    type: 'text' | 'number' | 'secret' | 'select';
    required?: boolean;
    placeholder?: string;
    hint?: string;
    default?: string | number;
    options?: Array<{ value: string; label: string }>;
}

interface Driver {
    id: string;
    name: string;
    description: string;
    docs: string | null;
    fields: DriverField[];
    webhook: { field: DriverField | null; hint: string } | null;
    testing: boolean;
}

type Values = Record<string, string | number | null | undefined>;

interface Provider {
    id: number;
    name: string;
    driver: string;
    driver_name: string;
    supports_usage: boolean;
    position: number;
    sends: boolean;
    settings: Values;
    saved_secrets: string[];
    credits: number | null;
    credits_period: 'total' | 'day' | 'month';
    credits_used: number;
    credits_left: number | null;
    credits_reset_at: string | null;
    paused_until: string | null;
    available: boolean;
    consecutive_failures: number;
    last_error: string | null;
    last_error_at: string | null;
    last_sent_at: string | null;
    sent_30_days: number;
    bounces: 'none' | 'webhook' | 'mailbox';
    bounce: Values;
    mailbox_password_saved: boolean;
    webhook_secret_saved: boolean;
    webhook_url: string | null;
    bounces_checked_at: string | null;
    bounces_error: string | null;
}

interface Options {
    strategy: 'failover' | 'round_robin';
    pause_after: number;
    pause_minutes: number;
    environment_fallback: boolean;
    system_emails: boolean;
}

interface Props {
    providers: Provider[];
    drivers: Driver[];
    options: Options;
    environment: { mailer: string | null; transport: string | null; sends: boolean };
    waiting: number | null;
    availableAgainAt: string | null;
}

const periods: Array<[Provider['credits_period'], string]> = [
    ['total', msg('in total')],
    ['day', msg('a day')],
    ['month', msg('a month')],
];

const strategies: Array<[Options['strategy'], string, string]> = [
    ['failover', msg('In order'), msg('The first provider takes every email until it runs out of credits or fails; then the next one takes over. Use it to spend free credits first, or to keep a fallback behind your main provider.')],
    ['round_robin', msg('Taking turns'), msg('Each email goes to the next provider in the list, to spread the load. A provider out of credits or failing is skipped.')],
];

const MAILBOX_DEFAULTS: Values = { protocol: 'imap', host: '', port: 993, encryption: 'ssl', validate_cert: 'yes', username: '', folder: 'INBOX', after: 'seen', move_to: '' };

function copy(text: string): void {
    void navigator.clipboard?.writeText(text).then(() => toast.success(t('Copied to clipboard')));
}

function Toggle({ id, label, description, checked, onChange, disabled }: { id: string; label: string; description: ReactNode; checked: boolean; onChange: (checked: boolean) => void; disabled?: boolean }) {
    return (
        <div className="flex items-start justify-between gap-6">
            <div className="space-y-1">
                <label htmlFor={id} className="text-sm font-medium">
                    {label}
                </label>
                <p className="text-sm text-muted-foreground">{description}</p>
            </div>
            <Switch id={id} checked={checked} onCheckedChange={onChange} disabled={disabled} />
        </div>
    );
}

/** One field of a driver, as the catalogue describes it. */
function DriverInput({ field, value, saved, error, onChange, prefix }: { field: DriverField; value: string | number | null | undefined; saved: boolean; error?: string; onChange: (value: string) => void; prefix: string }) {
    const id = `${prefix}-${field.key}`;
    const hint = field.type === 'secret' && saved ? t('Leave empty to keep the saved one.') : field.hint;

    return (
        <Field label={field.label} htmlFor={id} error={error} hint={hint}>
            {field.type === 'select' ? (
                <Select value={String(value ?? field.default ?? '')} onValueChange={onChange}>
                    <SelectTrigger id={id} className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {field.options?.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            ) : field.type === 'secret' ? (
                <PasswordInput id={id} autoComplete="new-password" required={field.required && !saved} placeholder={field.placeholder} value={String(value ?? '')} onChange={(event) => onChange(event.target.value)} />
            ) : (
                <Input
                    id={id}
                    type={field.type === 'number' ? 'number' : 'text'}
                    autoComplete="off"
                    spellCheck={false}
                    required={field.required}
                    placeholder={field.placeholder}
                    value={String(value ?? '')}
                    onChange={(event) => onChange(event.target.value)}
                />
            )}
        </Field>
    );
}

function ProviderSheet({ provider, drivers, onClose }: { provider: Provider | null; drivers: Driver[]; onClose: () => void }) {
    const initialDriver = provider?.driver ?? 'smtp';
    const defaults = (driver: Driver | undefined): Values => Object.fromEntries((driver?.fields ?? []).map((field) => [field.key, field.type === 'secret' ? '' : (field.default ?? '')]));
    const form = useForm({
        name: provider?.name ?? '',
        driver: initialDriver,
        sends: provider?.sends ?? true,
        settings: { ...defaults(drivers.find((driver) => driver.id === initialDriver)), ...(provider?.settings ?? {}) } as Values,
        credits: provider?.credits === null || provider?.credits === undefined ? '' : String(provider.credits),
        credits_period: provider?.credits_period ?? 'total',
        bounces: provider?.bounces ?? 'none',
        bounce: { ...MAILBOX_DEFAULTS, ...(provider?.bounce ?? {}) } as Values,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const driver = drivers.find((candidate) => candidate.id === form.data.driver);
    const pop3 = form.data.bounce.protocol === 'pop3';

    const chooseDriver = (id: string) => {
        const next = drivers.find((candidate) => candidate.id === id);
        form.setData((data) => ({
            ...data,
            driver: id,
            name: data.name === '' || drivers.some((candidate) => candidate.name === data.name) ? (next?.name ?? '') : data.name,
            settings: defaults(next),
            bounces: data.bounces === 'webhook' && !next?.webhook ? 'none' : data.bounces,
        }));
    };

    const setSetting = (key: string, value: string) => form.setData('settings', { ...form.data.settings, [key]: value });
    const setBounce = (patch: Values) => form.setData('bounce', { ...form.data.bounce, ...patch });

    const chooseProtocol = (protocol: string) =>
        setBounce({
            protocol,
            port: protocol === 'pop3' ? (form.data.bounce.encryption === 'ssl' ? 995 : 110) : form.data.bounce.encryption === 'ssl' ? 993 : 143,
            after: protocol === 'pop3' ? 'delete' : 'seen',
        });

    const chooseEncryption = (encryption: string) =>
        setBounce({
            encryption,
            port: pop3 ? (encryption === 'ssl' ? 995 : 110) : encryption === 'ssl' ? 993 : 143,
        });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, credits: data.credits === '' ? null : Number(data.credits) }));
        const options = { preserveScroll: true, onSuccess: onClose };
        if (provider) {
            form.put(`/settings/sending/providers/${provider.id}`, options);
        } else {
            form.post('/settings/sending/providers', options);
        }
    };

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-xl">
                <form onSubmit={submit} className="flex min-h-full flex-col">
                    <SheetHeader>
                        <SheetTitle>{provider ? t('Edit provider') : t('Add a provider')}</SheetTitle>
                        <SheetDescription>{t('Credentials are stored encrypted with the key of the application, and never shown again.')}</SheetDescription>
                    </SheetHeader>

                    <div className="grid flex-1 content-start gap-8 px-4 pb-6">
                        <section className="grid gap-5">
                            <div className="grid items-start gap-5 sm:grid-cols-2">
                                <Field label={t('Service')} htmlFor="provider-driver" error={errors.driver}>
                                    <Select value={form.data.driver} onValueChange={chooseDriver} disabled={provider !== null}>
                                        <SelectTrigger id="provider-driver" className="w-full">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {drivers.map((candidate) => (
                                                <SelectItem key={candidate.id} value={candidate.id}>
                                                    {candidate.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </Field>
                                <Field label={t('Name')} htmlFor="provider-name" error={errors.name} hint={t('Yours, to tell providers apart.')}>
                                    <Input id="provider-name" required maxLength={120} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                                </Field>
                            </div>
                            {driver && (
                                <p className="text-sm text-pretty text-muted-foreground">
                                    {driver.description}{' '}
                                    {driver.docs && (
                                        <a href={driver.docs} target="_blank" rel="noreferrer" className="font-medium text-foreground underline-offset-4 hover:underline">
                                            {t('Documentation')}
                                        </a>
                                    )}
                                </p>
                            )}
                            <div className="grid items-start gap-5 sm:grid-cols-2">
                                {driver?.fields.map((field) => (
                                    <DriverInput
                                        key={field.key}
                                        prefix="settings"
                                        field={field}
                                        value={form.data.settings[field.key]}
                                        saved={provider?.saved_secrets.includes(field.key) ?? false}
                                        error={errors[`settings.${field.key}`]}
                                        onChange={(value) => setSetting(field.key, value)}
                                    />
                                ))}
                            </div>
                        </section>

                        <section className="grid gap-5">
                            <h3 className="text-sm font-semibold">{t('Outgoing')}</h3>
                            <Toggle
                                id="provider-sends"
                                label={t('Newsletters leave through it')}
                                description={t('Off: it is only used to read bounces, or kept aside for later.')}
                                checked={form.data.sends}
                                onChange={(checked) => form.setData('sends', checked)}
                            />
                            {form.data.sends && (
                                <Field label={t('Credits')} error={errors.credits ?? errors.credits_period} hint={t('Empty: no limit, the provider is used until it fails. When the credits run out the next provider takes over; a day starts at midnight and a month on the first, in the time zone of the organisation.')}>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Input
                                            type="number"
                                            min={1}
                                            className="w-36"
                                            aria-label={t('Credits')}
                                            placeholder={t('no limit')}
                                            value={form.data.credits}
                                            onChange={(event) => form.setData('credits', event.target.value)}
                                        />
                                        <Select value={form.data.credits_period} onValueChange={(value) => form.setData('credits_period', value as Provider['credits_period'])}>
                                            <SelectTrigger className="w-36" aria-label={t('Period')}>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {periods.map(([value, label]) => (
                                                    <SelectItem key={value} value={value}>
                                                        {t(label)}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                </Field>
                            )}
                        </section>

                        <section className="grid gap-5">
                            <div className="grid gap-1">
                                <h3 className="text-sm font-semibold">{t('Bounces and complaints')}</h3>
                                <p className="text-sm text-muted-foreground">{t('How the provider tells which addresses do not exist and who marked an email as spam. Those addresses stop receiving emails.')}</p>
                            </div>
                            <RadioGroup value={form.data.bounces} onValueChange={(value) => form.setData('bounces', value as Provider['bounces'])} className="grid gap-2">
                                {(
                                    [
                                        ['none', t('Not collected'), t('Bounces are not recorded for this provider.')],
                                        ...(driver?.webhook ? [['webhook', t('By webhook'), t('The provider calls an address of this application for every bounce, complaint and delivery.')]] : []),
                                        ['mailbox', t('From a mailbox (IMAP or POP3)'), t('Bounce reports arrive in a mailbox, which is read every 15 minutes. Only bounces and complaints are taken; every other message is left as it was.')],
                                    ] as Array<[string, string, string]>
                                ).map(([value, label, description]) => (
                                    <label key={value} htmlFor={`bounces-${value}`} className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-[[data-state=checked]]:border-primary">
                                        <RadioGroupItem id={`bounces-${value}`} value={value} className="mt-0.5" />
                                        <span className="grid gap-0.5">
                                            <span className="text-sm font-medium">{label}</span>
                                            <span className="text-sm text-muted-foreground">{description}</span>
                                        </span>
                                    </label>
                                ))}
                            </RadioGroup>
                            {errors.bounces && (
                                <p className="text-xs font-medium text-destructive" role="alert">
                                    {errors.bounces}
                                </p>
                            )}

                            {form.data.bounces === 'webhook' && driver?.webhook && (
                                <div className="grid gap-4 rounded-lg border border-dashed p-3">
                                    <div className="grid gap-1.5">
                                        <span className="text-xs font-medium text-muted-foreground">{t('Address to give to the provider')}</span>
                                        {provider?.webhook_url ? (
                                            <div className="flex items-center gap-2">
                                                <code className="min-w-0 flex-1 truncate rounded-md border bg-muted/40 px-3 py-2 font-mono text-xs">{provider.webhook_url}</code>
                                                <Button type="button" variant="outline" size="icon" className="size-8 shrink-0" aria-label={t('Copy')} onClick={() => copy(provider.webhook_url ?? '')}>
                                                    <Copy className="size-4" />
                                                </Button>
                                            </div>
                                        ) : (
                                            <p className="text-sm text-muted-foreground">{t('The provider gets its own address when it is saved.')}</p>
                                        )}
                                        <p className="text-xs text-pretty text-muted-foreground">{driver.webhook.hint}</p>
                                    </div>
                                    {driver.webhook.field && (
                                        <DriverInput
                                            prefix="bounce"
                                            field={driver.webhook.field}
                                            value={form.data.bounce[driver.webhook.field.key]}
                                            saved={provider?.webhook_secret_saved ?? false}
                                            error={errors[`bounce.${driver.webhook.field.key}`]}
                                            onChange={(value) => setBounce({ [driver.webhook?.field?.key ?? 'secret']: value })}
                                        />
                                    )}
                                </div>
                            )}

                            {form.data.bounces === 'mailbox' && (
                                <div className="grid gap-5 rounded-lg border border-dashed p-3">
                                    <div className="grid items-start gap-5 sm:grid-cols-3">
                                        <Field label={t('Protocol')} htmlFor="bounce-protocol" error={errors['bounce.protocol']}>
                                            <Select value={String(form.data.bounce.protocol)} onValueChange={chooseProtocol}>
                                                <SelectTrigger id="bounce-protocol" className="w-full">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="imap">IMAP</SelectItem>
                                                    <SelectItem value="pop3">POP3</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </Field>
                                        <Field label={t('Encryption')} htmlFor="bounce-encryption" error={errors['bounce.encryption']}>
                                            <Select value={String(form.data.bounce.encryption)} onValueChange={chooseEncryption}>
                                                <SelectTrigger id="bounce-encryption" className="w-full">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="ssl">SSL/TLS</SelectItem>
                                                    <SelectItem value="starttls">STARTTLS</SelectItem>
                                                    <SelectItem value="none">{t('None')}</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </Field>
                                        <Field label={t('Port')} htmlFor="bounce-port" error={errors['bounce.port']}>
                                            <Input id="bounce-port" type="number" min={1} max={65535} required value={String(form.data.bounce.port ?? '')} onChange={(event) => setBounce({ port: event.target.value })} />
                                        </Field>
                                    </div>
                                    <div className="grid items-start gap-5 sm:grid-cols-2">
                                        <Field label={t('Server')} htmlFor="bounce-host" error={errors['bounce.host']}>
                                            <Input id="bounce-host" required spellCheck={false} placeholder={pop3 ? 'pop.example.com' : 'imap.example.com'} value={String(form.data.bounce.host ?? '')} onChange={(event) => setBounce({ host: event.target.value })} />
                                        </Field>
                                        {form.data.bounce.encryption !== 'none' && (
                                            <Field label={t('Certificate of the server')} htmlFor="bounce-certificate" error={errors['bounce.validate_cert']}>
                                                <Select value={String(form.data.bounce.validate_cert ?? 'yes')} onValueChange={(value) => setBounce({ validate_cert: value })}>
                                                    <SelectTrigger id="bounce-certificate" className="w-full">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="yes">{t('Checked (recommended)')}</SelectItem>
                                                        <SelectItem value="no">{t('Not checked: for a self-signed certificate')}</SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </Field>
                                        )}
                                    </div>
                                    <div className="grid items-start gap-5 sm:grid-cols-2">
                                        <Field label={t('Username')} htmlFor="bounce-username" error={errors['bounce.username']}>
                                            <Input id="bounce-username" required autoComplete="off" spellCheck={false} value={String(form.data.bounce.username ?? '')} onChange={(event) => setBounce({ username: event.target.value })} />
                                        </Field>
                                        <Field label={t('Password')} htmlFor="bounce-password" error={errors['bounce.password']} hint={provider?.mailbox_password_saved ? t('Leave empty to keep the saved one.') : undefined}>
                                            <PasswordInput id="bounce-password" autoComplete="new-password" required={!provider?.mailbox_password_saved} value={String(form.data.bounce.password ?? '')} onChange={(event) => setBounce({ password: event.target.value })} />
                                        </Field>
                                    </div>
                                    <div className="grid items-start gap-5 sm:grid-cols-2">
                                        {!pop3 && (
                                            <Field label={t('Folder')} htmlFor="bounce-folder" error={errors['bounce.folder']}>
                                                <Input id="bounce-folder" spellCheck={false} placeholder="INBOX" value={String(form.data.bounce.folder ?? '')} onChange={(event) => setBounce({ folder: event.target.value })} />
                                            </Field>
                                        )}
                                        <Field label={t('After a bounce is recorded')} htmlFor="bounce-after" error={errors['bounce.after']}>
                                            <Select value={String(form.data.bounce.after)} onValueChange={(value) => setBounce({ after: value })}>
                                                <SelectTrigger id="bounce-after" className="w-full">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {!pop3 && <SelectItem value="seen">{t('Mark it as read')}</SelectItem>}
                                                    {!pop3 && <SelectItem value="move">{t('Move it to a folder')}</SelectItem>}
                                                    <SelectItem value="delete">{t('Delete it')}</SelectItem>
                                                    <SelectItem value="keep">{t('Leave it as it is')}</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </Field>
                                    </div>
                                    {!pop3 && form.data.bounce.after === 'move' && (
                                        <Field label={t('Folder to move bounces to')} htmlFor="bounce-move-to" error={errors['bounce.move_to']} hint={t('Created if it does not exist.')}>
                                            <Input id="bounce-move-to" required spellCheck={false} placeholder={t('Bounces')} value={String(form.data.bounce.move_to ?? '')} onChange={(event) => setBounce({ move_to: event.target.value })} />
                                        </Field>
                                    )}
                                    <p className="text-xs text-pretty text-muted-foreground">
                                        {t('Use the mailbox the bounces go to: the Return-Path of your emails, as the provider sets it. Of each new message only the headers are read; the body is downloaded only when they say it is a bounce. The first read looks back one week.')}
                                    </p>
                                </div>
                            )}
                        </section>
                    </div>

                    <SheetFooter className="sticky bottom-0 flex-row justify-end border-t bg-background">
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </SheetFooter>
                </form>
            </SheetContent>
        </Sheet>
    );
}

interface ResendQuota {
    used: number;
    limit: number | null;
    sent: number;
    received: number;
    resets_at: string;
}

const metricLabels = {
    free: msg('Email credits left · Free plan'),
    subscription: msg('Email credits left · Subscription'),
    payAsYouGo: msg('Email credits left · Pay as you go'),
    regional: msg('Sent in this region · Last 24 hours'),
    monthlyLimit: msg('Custom monthly sending limit'),
    accepted: msg('Outgoing emails accepted this month (UTC)'),
    stream: msg('Sent by this stream this month'),
    delivered: msg('Delivered this month (UTC)'),
};

type Usage =
    | { status: 'ok'; emails: Record<'daily' | 'monthly', ResendQuota> }
    | { status: 'ok'; metrics: { kind: keyof typeof metricLabels; value: number; limit?: number | null }[] }
    | { status: 'denied' | 'unavailable' };

function ProviderUsage({ provider }: { provider: Provider }) {
    const viewer = useViewer();
    const [usage, setUsage] = useState<Usage | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        setUsage(null);
        request<Usage>(`/settings/sending/providers/${provider.id}/usage`, { signal: controller.signal })
            .then(setUsage)
            .catch(() => {
                if (!controller.signal.aborted) setUsage({ status: 'unavailable' });
            });
        return () => controller.abort();
    }, [provider]);

    return (
        <section className="@container/usage grid gap-3 rounded-lg border bg-muted/30 p-4" aria-live="polite">
            <h3 className="font-medium">{provider.driver === 'resend' ? t('Resend account usage') : t('Usage reported by :provider', { provider: provider.driver_name })}</h3>
            {!usage ? (
                <span>…</span>
            ) : usage.status !== 'ok' ? (
                <p className="text-muted-foreground">{usage.status === 'denied' ? t('Check the API key and its permission to read account usage.') : t('Usage is temporarily unavailable.')}</p>
            ) : 'metrics' in usage ? (
                <div className="grid gap-3">
                    {usage.metrics.map(({ kind, value, limit }, index) => (
                        <div key={index} className="grid gap-2">
                            <dl className="grid gap-1 @sm/usage:grid-cols-[minmax(0,1fr)_auto] @sm/usage:gap-3">
                                <dt>{t(metricLabels[kind])}</dt>
                                <dd className="font-semibold tabular-nums">
                                    {viewer.number(value)}
                                    {limit != null && ` / ${viewer.number(limit)}`}
                                    {kind === 'regional' && limit === null && ` / ${t('No limit.')}`}
                                </dd>
                            </dl>
                            {limit != null && limit > 0 && <Progress aria-label={t(metricLabels[kind])} value={Math.min(100, (value / limit) * 100)} />}
                        </div>
                    ))}
                </div>
            ) : (
                <div className="grid gap-5 sm:grid-cols-2">
                    {(['daily', 'monthly'] as const).map((period) => {
                        const quota = usage.emails[period];
                        const label = period === 'daily' ? t('Today (UTC)') : t('This month');
                        return (
                            <div key={period} className="grid content-start gap-2">
                                <div className="flex flex-wrap justify-between gap-2">
                                    <span>{label}</span>
                                    <strong className="tabular-nums">{viewer.number(quota.used)} / {quota.limit === null ? t('No limit.') : viewer.number(quota.limit)}</strong>
                                </div>
                                {quota.limit !== null && <Progress aria-label={label} value={Math.min(100, (quota.used / Math.max(1, quota.limit)) * 100)} />}
                                <div className="text-xs text-muted-foreground">
                                    <p>{t(':sent sent · :received received', { sent: viewer.number(quota.sent), received: viewer.number(quota.received) })}</p>
                                    <p>{t('Starts again')} <DateTime value={quota.resets_at} /></p>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </section>
    );
}

function Credits({ provider }: { provider: Provider }) {
    const viewer = useViewer();

    if (provider.credits === null) {
        return (
            <p className="text-muted-foreground">
                {t('No limit.')} {t(':count emails in the last 30 days.', { count: viewer.number(provider.sent_30_days) })}
            </p>
        );
    }

    const period = periods.find(([value]) => value === provider.credits_period)?.[1] ?? '';

    return (
        <div className="grid gap-1.5">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <span className="tabular-nums">
                    {t(':used of :credits credits used', { used: viewer.number(provider.credits_used), credits: viewer.number(provider.credits) })} <span className="text-muted-foreground">({t(period)})</span>
                </span>
                {provider.credits_reset_at && (
                    <span className="text-xs text-muted-foreground">
                        {t('Starts again')} <DateTime value={provider.credits_reset_at} />
                    </span>
                )}
            </div>
            <Progress value={Math.min(100, (provider.credits_used / Math.max(1, provider.credits)) * 100)} aria-label={t('Credits used')} />
        </div>
    );
}

function Bounces({ provider }: { provider: Provider }) {
    if (provider.bounces === 'webhook') {
        return (
            <div className="grid grid-cols-1 gap-1.5">
                <span className="flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
                    <Webhook className="size-3.5" />
                    {t('Bounces arrive by webhook at')}
                </span>
                <div className="flex items-center gap-2">
                    <code className="min-w-0 flex-1 truncate rounded-md border bg-muted/40 px-3 py-2 font-mono text-xs">{provider.webhook_url}</code>
                    <Button type="button" variant="outline" size="icon" className="size-8 shrink-0" aria-label={t('Copy')} onClick={() => copy(provider.webhook_url ?? '')}>
                        <Copy className="size-4" />
                    </Button>
                </div>
            </div>
        );
    }

    if (provider.bounces === 'mailbox') {
        return (
            <div className="grid gap-1">
                <span className="flex items-center gap-1.5">
                    <Inbox className="size-3.5 text-muted-foreground" />
                    {t('Bounces are read from :mailbox', { mailbox: `${provider.bounce.username} (${String(provider.bounce.protocol).toUpperCase()} · ${provider.bounce.host})` })}
                </span>
                <span className="text-xs text-muted-foreground">
                    {t('Last read')} <DateTime value={provider.bounces_checked_at} relative />
                </span>
                {provider.bounces_error && <span className="text-xs break-words text-destructive">{provider.bounces_error}</span>}
            </div>
        );
    }

    return <p className="text-muted-foreground">{t('Bounces are not collected.')}</p>;
}

function State({ provider }: { provider: Provider }) {
    if (!provider.sends) {
        return <ToneBadge tone="neutral">{t('bounces only')}</ToneBadge>;
    }

    if (provider.paused_until) {
        return <ToneBadge tone="warning">{t('paused')}</ToneBadge>;
    }

    if (provider.credits_left === 0) {
        return <ToneBadge tone="danger">{t('out of credits')}</ToneBadge>;
    }

    return <ToneBadge tone="success">{t('ready')}</ToneBadge>;
}

export default function Sending({ providers, drivers, options, environment, waiting, availableAgainAt }: Props) {
    const viewer = useViewer();
    const [editing, setEditing] = useState<Provider | null | undefined>(undefined);
    const [deleting, setDeleting] = useState<Provider | null>(null);
    const form = useForm(options);
    const sending = providers.filter((provider) => provider.sends);

    const move = (index: number, by: -1 | 1) => {
        const ids = providers.map((provider) => provider.id);
        [ids[index], ids[index + by]] = [ids[index + by], ids[index]];
        router.put('/settings/sending/order', { ids }, { preserveScroll: true });
    };

    const post = (provider: Provider, action: string) => router.post(`/settings/sending/providers/${provider.id}/${action}`, {}, { preserveScroll: true });

    const saveOptions = (event: FormEvent) => {
        event.preventDefault();
        form.put('/settings/sending', { preserveScroll: true });
    };

    return (
        <Page
            width="narrow"
            title={t('Mail providers')}
            description={t('The services newsletters leave through, in the order they are tried, with their credits and the way they report bounces.')}
            actions={
                <Button onClick={() => setEditing(null)}>
                    <Plus className="size-4" />
                    {t('Add a provider')}
                </Button>
            }
        >
            {waiting !== null && (
                <p className="rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm" role="status">
                    {availableAgainAt
                        ? t('No provider can send right now: :count emails wait. Sending starts again by itself on :time, or as soon as you resume a provider or add credits.', { count: viewer.number(waiting), time: viewer.dateTime(availableAgainAt) })
                        : t('No provider can send right now: :count emails wait until you resume a provider, add credits or add a provider.', { count: viewer.number(waiting) })}
                </p>
            )}

            {providers.length === 0 ? (
                <Card>
                    <CardContent>
                        <Empty>
                            <EmptyHeader>
                                <EmptyMedia variant="icon">
                                    <Mails />
                                </EmptyMedia>
                                <EmptyTitle>{t('No provider yet')}</EmptyTitle>
                                <EmptyDescription>
                                    {environment.mailer
                                        ? t('Newsletters leave through the mailer of the environment (.env): :mailer. Add providers to use several, in order, with their credits and a fallback.', { mailer: `${environment.mailer} (${environment.transport})` })
                                        : t('Add providers to use several, in order, with their credits and a fallback.')}
                                </EmptyDescription>
                            </EmptyHeader>
                        </Empty>
                    </CardContent>
                </Card>
            ) : (
                <ol className="grid list-none grid-cols-1 gap-4">
                    {providers.map((provider, index) => (
                        <li key={provider.id}>
                            <Card>
                                <CardHeader>
                                    <CardTitle className="flex flex-wrap items-center gap-2">
                                        {provider.sends && <span className="flex size-6 items-center justify-center rounded-full bg-muted text-xs tabular-nums">{sending.indexOf(provider) + 1}</span>}
                                        {provider.name}
                                        <State provider={provider} />
                                    </CardTitle>
                                    <CardDescription>{provider.driver_name}</CardDescription>
                                    <CardAction className="flex items-center gap-1">
                                        <Button type="button" variant="ghost" size="icon" className="size-8" disabled={index === 0} aria-label={t('Move up')} onClick={() => move(index, -1)}>
                                            <ArrowUp className="size-4" />
                                        </Button>
                                        <Button type="button" variant="ghost" size="icon" className="size-8" disabled={index === providers.length - 1} aria-label={t('Move down')} onClick={() => move(index, 1)}>
                                            <ArrowDown className="size-4" />
                                        </Button>
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button variant="ghost" size="icon" className="size-8" aria-label={t('Actions')}>
                                                    <MoreHorizontal className="size-4" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                <DropdownMenuItem onClick={() => setEditing(provider)}>{t('Edit')}</DropdownMenuItem>
                                                <DropdownMenuItem onClick={() => post(provider, 'test')}>{t('Send me a test email')}</DropdownMenuItem>
                                                {provider.bounces === 'mailbox' && <DropdownMenuItem onClick={() => post(provider, 'mailbox')}>{t('Check the mailbox now')}</DropdownMenuItem>}
                                                {provider.paused_until && <DropdownMenuItem onClick={() => post(provider, 'resume')}>{t('Resume now')}</DropdownMenuItem>}
                                                {provider.credits !== null && <DropdownMenuItem onClick={() => post(provider, 'credits')}>{t('Start the count again')}</DropdownMenuItem>}
                                                {provider.bounces === 'webhook' && <DropdownMenuItem onClick={() => post(provider, 'webhook')}>{t('New webhook address')}</DropdownMenuItem>}
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem variant="destructive" onClick={() => setDeleting(provider)}>
                                                    {t('Remove')}
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </CardAction>
                                </CardHeader>
                                <CardContent className="grid grid-cols-1 gap-4 text-sm">
                                    {provider.sends && (
                                        <div className="grid gap-2">
                                            {provider.supports_usage && <h3 className="font-medium">{t('Local usage')}</h3>}
                                            <Credits provider={provider} />
                                        </div>
                                    )}
                                    {provider.supports_usage && <ProviderUsage provider={provider} />}
                                    {provider.paused_until && (
                                        <p className="text-sm">
                                            {t('Paused after failing several times in a row; tried again')} <DateTime value={provider.paused_until} />.
                                        </p>
                                    )}
                                    {provider.last_error && (
                                        <div className="grid gap-0.5 rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2">
                                            <span className="text-xs font-medium text-destructive">
                                                {t('Last failure')} <DateTime value={provider.last_error_at} relative />
                                            </span>
                                            <span className="font-mono text-xs break-words text-muted-foreground">{provider.last_error}</span>
                                        </div>
                                    )}
                                    <Bounces provider={provider} />
                                </CardContent>
                            </Card>
                        </li>
                    ))}
                </ol>
            )}

            <form onSubmit={saveOptions}>
                <Card>
                    <CardHeader>
                        <CardTitle>{t('How providers are used')}</CardTitle>
                        <CardDescription>{t('When a provider fails, the same email is tried at once on the next one, and when none can send the emails wait: nothing is lost.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-6">
                        <RadioGroup value={form.data.strategy} onValueChange={(value) => form.setData('strategy', value as Options['strategy'])} className="grid gap-2">
                            {strategies.map(([value, label, description]) => (
                                <label key={value} htmlFor={`strategy-${value}`} className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-[[data-state=checked]]:border-primary">
                                    <RadioGroupItem id={`strategy-${value}`} value={value} className="mt-0.5" />
                                    <span className="grid gap-0.5">
                                        <span className="text-sm font-medium">{t(label)}</span>
                                        <span className="text-sm text-muted-foreground">{t(description)}</span>
                                    </span>
                                </label>
                            ))}
                        </RadioGroup>
                        <Field label={t('When a provider keeps failing')} error={form.errors.pause_after ?? form.errors.pause_minutes} hint={t('A paused provider is skipped, so that the next emails do not wait for it; after the pause it is tried again.')}>
                            <div className="flex flex-wrap items-center gap-2 text-sm">
                                <span>{t('after')}</span>
                                <Input type="number" min={1} max={50} className="w-20" aria-label={t('Failures in a row')} value={form.data.pause_after} onChange={(event) => form.setData('pause_after', Number(event.target.value))} />
                                <span>{t('failures in a row, pause it for')}</span>
                                <Input type="number" min={1} max={1440} className="w-24" aria-label={t('Minutes')} value={form.data.pause_minutes} onChange={(event) => form.setData('pause_minutes', Number(event.target.value))} />
                                <span>{t('minutes')}</span>
                            </div>
                        </Field>
                        <Toggle
                            id="environment-fallback"
                            label={t('Last resort: the mailer of the environment')}
                            description={
                                environment.sends
                                    ? t('When every provider has failed or is out of credits, newsletters leave through :mailer, set in .env.', { mailer: `${environment.mailer} (${environment.transport})` })
                                    : t('The environment (.env) has no mailer that really sends: it writes emails to the log or keeps them in memory.')
                            }
                            checked={form.data.environment_fallback && environment.sends}
                            disabled={!environment.sends}
                            onChange={(checked) => form.setData('environment_fallback', checked)}
                        />
                        <Toggle
                            id="system-emails"
                            label={t('Also for the emails of the application')}
                            description={t('Confirmations of subscriptions, sign-in codes, invitations and reports leave through the providers too. They always keep the mailer of the environment as last resort, so that nobody is locked out when the credits run out.')}
                            checked={form.data.system_emails}
                            onChange={(checked) => form.setData('system_emails', checked)}
                        />
                    </CardContent>
                    <CardFooter className="justify-end">
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </CardFooter>
                </Card>
            </form>

            {editing !== undefined && <ProviderSheet key={editing?.id ?? 'new'} provider={editing} drivers={drivers} onClose={() => setEditing(undefined)} />}
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Remove :name?', { name: deleting?.name })}
                description={t('Newsletters no longer leave through it, and its bounces are no longer read. The emails it sent stay in the reports.')}
                confirmLabel={t('Remove')}
                destructive
                onConfirm={() => deleting && router.delete(`/settings/sending/providers/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
