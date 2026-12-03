import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { TimezoneSelect } from '@/components/timezone-select';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';

interface Props {
    settings: {
        organisation_name: string;
        organisation_timezone: string;
        require_two_factor: boolean;
        public_sign_up: boolean;
        audit_retention_days: number;
        organisation_address: string;
        organisation_privacy_url: string;
        organisation_privacy_contact: string;
        privacy_tracking: string;
        retention_tracking_days: number;
        retention_bounce_days: number;
        retention_pending_days: number;
    };
    timezones: string[];
    withoutSecondFactor: number;
    upgraded: boolean;
    trackingForcedOff: boolean;
    subscribeUrl: string;
    embedUrl: string;
}

const trackingModes: Array<[string, string, string]> = [
    ['full', msg('Full'), msg('Who opened and clicked, when, from which address and with which program.')],
    ['anonymous', msg('Without request details'), msg('Who opened and clicked and when — but no IP address, no user agent, no device.')],
    ['off', msg('Off'), msg('Nothing: emails go out without the pixel and with their links untouched. Reports show sends, bounces and unsubscribes only.')],
];

function Days({ id, label, hint, value, error, onChange }: { id: string; label: string; hint: string; value: number; error?: string; onChange: (value: number) => void }) {
    return (
        <Field label={label} htmlFor={id} error={error} hint={hint}>
            <div className="flex items-center gap-2">
                <Input id={id} type="number" min={0} max={3650} className="w-28" value={value} onChange={(event) => onChange(Number(event.target.value))} />
                <span className="text-sm text-muted-foreground">{value === 0 ? t('days — 0 keeps them for ever') : t('days')}</span>
            </div>
        </Field>
    );
}

export default function Settings({ settings, timezones, withoutSecondFactor, upgraded, trackingForcedOff, subscribeUrl, embedUrl }: Props) {
    const snippet = `<form action="${embedUrl}" method="post">\n  <input type="email" name="email" placeholder="you@example.com" required>\n  <input type="text" name="name" placeholder="Name">\n  <input type="text" name="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">\n  <button type="submit">Subscribe</button>\n</form>`;

    const viewer = useViewer();
    const form = useForm(settings);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put('/settings', { preserveScroll: true });
    };

    return (
        <Page
            width="narrow"
            title={t('Settings')}
            description={t('What applies to the whole organisation.')}
            actions={
                <>
                    {viewer.can('data.backup') && (
                        <Button variant="outline" asChild>
                            <Link href="/settings/transfer">{t('Move the set-up')}</Link>
                        </Button>
                    )}
                    {upgraded && (
                        <Button variant="outline" asChild>
                            <Link href="/settings/upgrade">{t('What changed in version 3')}</Link>
                        </Button>
                    )}
                </>
            }
        >
            <form onSubmit={submit} className="grid gap-6">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Organisation')}</CardTitle>
                        <CardDescription>{t('The name shown in the interface and in system emails, and the clock everyone shares.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-5">
                        <Field label={t('Name')} htmlFor="organisation-name" error={form.errors.organisation_name}>
                            <Input id="organisation-name" required maxLength={120} value={form.data.organisation_name} onChange={(event) => form.setData('organisation_name', event.target.value)} />
                        </Field>
                        <Field
                            label={t('Time zone')}
                            htmlFor="organisation-zone"
                            error={form.errors.organisation_timezone}
                            hint={t('Times are stored in UTC and shown in this zone, unless a person chooses their own. The nightly update and the backups follow it too.')}
                        >
                            <TimezoneSelect id="organisation-zone" zones={timezones} value={form.data.organisation_timezone} onChange={(value) => form.setData('organisation_timezone', value)} />
                        </Field>
                        <Field
                            label={t('Postal address')}
                            htmlFor="organisation-address"
                            error={form.errors.organisation_address}
                            hint={t('On one line. Shown on the public pages and available in templates as {{organisation_address}}: marketing emails must say who sends them and where they are.')}
                        >
                            <Input id="organisation-address" maxLength={255} value={form.data.organisation_address} onChange={(event) => form.setData('organisation_address', event.target.value)} />
                        </Field>
                        <div className="grid gap-5 sm:grid-cols-2">
                            <Field label={t('Privacy policy')} htmlFor="organisation-privacy" error={form.errors.organisation_privacy_url} hint={t('Its address, linked from the public pages.')}>
                                <Input id="organisation-privacy" type="url" maxLength={255} placeholder="https://" value={form.data.organisation_privacy_url} onChange={(event) => form.setData('organisation_privacy_url', event.target.value)} />
                            </Field>
                            <Field label={t('Privacy contact')} htmlFor="organisation-contact" error={form.errors.organisation_privacy_contact} hint={t('Whom to write to about personal data.')}>
                                <Input id="organisation-contact" maxLength={255} value={form.data.organisation_privacy_contact} onChange={(event) => form.setData('organisation_privacy_contact', event.target.value)} />
                            </Field>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Privacy')}</CardTitle>
                        <CardDescription>{t('How much is recorded about opens and clicks, and how long what is no longer needed is kept.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-5">
                        <Field label={t('Tracking of opens and clicks')} error={form.errors.privacy_tracking} hint={trackingForcedOff ? t('Switched off by NEWSLETTER_TRACKING_ENABLED in the environment: this choice applies when that is removed.') : undefined}>
                            <RadioGroup value={form.data.privacy_tracking} onValueChange={(value) => form.setData('privacy_tracking', value)} className="grid gap-2">
                                {trackingModes.map(([value, label, description]) => (
                                    <label key={value} htmlFor={`tracking-${value}`} className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-[[data-state=checked]]:border-primary">
                                        <RadioGroupItem id={`tracking-${value}`} value={value} className="mt-0.5" />
                                        <span className="grid gap-0.5">
                                            <span className="text-sm font-medium">{t(label)}</span>
                                            <span className="text-sm text-muted-foreground">{t(description)}</span>
                                        </span>
                                    </label>
                                ))}
                            </RadioGroup>
                        </Field>
                        <p className="text-sm text-muted-foreground">{t('A subscriber can also be marked "do not track" on their page: their emails carry no pixel and untouched links, whatever is chosen here.')}</p>
                        <Days
                            id="retention-tracking"
                            label={t('Forget where opens and clicks came from after')}
                            hint={t('IP address and user agent are deleted; the open, the click and the counts stay.')}
                            value={form.data.retention_tracking_days}
                            error={form.errors.retention_tracking_days}
                            onChange={(value) => form.setData('retention_tracking_days', value)}
                        />
                        <Days
                            id="retention-bounces"
                            label={t('Empty the returned message of a bounce after')}
                            hint={t('The bounce and its type stay; the text the mail server sent back goes.')}
                            value={form.data.retention_bounce_days}
                            error={form.errors.retention_bounce_days}
                            onChange={(value) => form.setData('retention_bounce_days', value)}
                        />
                        <Days
                            id="retention-pending"
                            label={t('Remove sign-ups never confirmed after')}
                            hint={t('People who did not follow the confirmation link and never received a message.')}
                            value={form.data.retention_pending_days}
                            error={form.errors.retention_pending_days}
                            onChange={(value) => form.setData('retention_pending_days', value)}
                        />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Sign-up form')}</CardTitle>
                        <CardDescription>{t('Whether people can subscribe by themselves. Either way they receive a link and are subscribed only after following it.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-5">
                        <div className="flex items-start justify-between gap-6">
                            <div className="space-y-1">
                                <label htmlFor="public-sign-up" className="text-sm font-medium">
                                    {t('Public sign-up')}
                                </label>
                                <p className="text-sm text-muted-foreground">
                                    {form.data.public_sign_up
                                        ? t('The sign-up page and the form for your site are open to everyone.')
                                        : t('Off: the sign-up page answers "not found" and forms on other sites are refused. You add subscribers yourself, by hand, by import or through the API. Leaving and the preference centre keep working.')}
                                </p>
                            </div>
                            <Switch id="public-sign-up" checked={form.data.public_sign_up} onCheckedChange={(checked) => form.setData('public_sign_up', checked)} />
                        </div>
                        {form.data.public_sign_up && (
                            <>
                                <Field label={t('Public page')} htmlFor="subscribe-url" hint={settings.public_sign_up ? t('It takes the colours and the logo of the brand kit.') : t('Save to open it.')}>
                                    <Input id="subscribe-url" readOnly value={subscribeUrl} onFocus={(event) => event.target.select()} />
                                </Field>
                                <Field label={t('Form for your site')} htmlFor="embed" hint={t('Style it as you like; keep the names of the fields. The hidden "website" field catches programs that fill in every field.')}>
                                    <Textarea id="embed" readOnly rows={7} className="font-mono text-xs" value={snippet} onFocus={(event) => event.target.select()} />
                                </Field>
                            </>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Security')}</CardTitle>
                        <CardDescription>{t('Rules for everyone who signs in.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-5">
                        <div className="flex items-start justify-between gap-6">
                            <div className="space-y-1">
                                <label htmlFor="require-2fa" className="text-sm font-medium">
                                    {t('Require a second factor')}
                                </label>
                                <p className="text-sm text-muted-foreground">
                                    {t('Everyone must have an authenticator app, a passkey or codes by email before using the application. Off: each person chooses.')}
                                    {withoutSecondFactor > 0 && <> {t(':count people do not have one yet.', { count: withoutSecondFactor })}</>}
                                </p>
                            </div>
                            <Switch id="require-2fa" checked={form.data.require_two_factor} onCheckedChange={(checked) => form.setData('require_two_factor', checked)} />
                        </div>
                        <Field label={t('Keep the audit log for')} htmlFor="retention" error={form.errors.audit_retention_days} hint={t('Days. Older entries are deleted every night.')}>
                            <Input id="retention" type="number" min={30} max={3650} className="w-32" value={form.data.audit_retention_days} onChange={(event) => form.setData('audit_retention_days', Number(event.target.value))} />
                        </Field>
                    </CardContent>
                    <CardFooter className="justify-end">
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </CardFooter>
                </Card>
            </form>
        </Page>
    );
}
