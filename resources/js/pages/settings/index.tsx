import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { TimezoneSelect } from '@/components/timezone-select';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { t } from '@/lib/i18n';

interface Props {
    settings: { organisation_name: string; organisation_timezone: string; require_two_factor: boolean; audit_retention_days: number };
    timezones: string[];
    withoutSecondFactor: number;
    upgraded: boolean;
}

export default function Settings({ settings, timezones, withoutSecondFactor, upgraded }: Props) {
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
                upgraded && (
                    <Button variant="outline" asChild>
                        <Link href="/settings/upgrade">{t('What changed in version 3')}</Link>
                    </Button>
                )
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
                                    {t('Everyone must set up an authenticator app or a passkey before using the application.')}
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
