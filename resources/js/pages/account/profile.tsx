import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { AccountTabs } from '@/components/account-tabs';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { TimezoneSelect } from '@/components/timezone-select';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { BROWSER_ZONE, browserZone } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { localeNames } from '@/lib/locales';

export default function Profile({ timezones, organisationTimezone }: { timezones: string[]; organisationTimezone: string }) {
    const user = usePage().props.auth.user!;
    const form = useForm({ name: user.name, email: user.email, locale: user.locale, timezone: user.timezone ?? '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const languageChanged = form.data.locale !== user.locale;
        // A new language means new translations: load the page again.
        form.put('/account/profile', { preserveScroll: true, onSuccess: () => languageChanged && window.location.reload() });
    };

    return (
        <Page width="narrow" title={t('Account')} description={t('Your details and how the interface speaks to you.')}>
            <AccountTabs current="profile" />
            <form onSubmit={submit}>
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Profile')}</CardTitle>
                        <CardDescription>{t('Your name, your email address, your language and your time zone.')}</CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-5">
                        <Field label={t('Name')} htmlFor="name" error={form.errors.name}>
                            <Input id="name" required autoComplete="name" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                        </Field>
                        <Field label={t('Email')} htmlFor="email" error={form.errors.email}>
                            <Input id="email" type="email" required autoComplete="username" value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} />
                        </Field>
                        <Field label={t('Language')} htmlFor="locale" error={form.errors.locale}>
                            <Select value={form.data.locale} onValueChange={(value) => form.setData('locale', value)}>
                                <SelectTrigger id="locale" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(localeNames).map(([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field label={t('Time zone')} htmlFor="timezone" error={form.errors.timezone} hint={t('Dates and times are shown to you in this zone.')}>
                            <TimezoneSelect
                                id="timezone"
                                zones={timezones}
                                value={form.data.timezone || 'organisation'}
                                onChange={(value) => form.setData('timezone', value === 'organisation' ? '' : value)}
                                extra={[
                                    { value: 'organisation', label: t('Same as the organisation (:zone)', { zone: organisationTimezone }) },
                                    { value: BROWSER_ZONE, label: t('Same as my browser (:zone)', { zone: browserZone() }) },
                                ]}
                            />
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
