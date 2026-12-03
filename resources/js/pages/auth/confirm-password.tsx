import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { AuthCard } from '@/components/auth-card';
import { Field } from '@/components/field';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/lib/i18n';

export default function ConfirmPassword() {
    const form = useForm({ password: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/user/confirm-password', { onFinish: () => form.reset() });
    };

    return (
        <AuthCard title={t('Confirm your password')} description={t('This is a protected area. Confirm your password to continue.')}>
            <form onSubmit={submit} className="grid gap-4">
                <Field label={t('Password')} htmlFor="password" error={form.errors.password}>
                    <PasswordInput id="password" autoComplete="current-password" autoFocus required value={form.data.password} onChange={(event) => form.setData('password', event.target.value)} />
                </Field>
                <Button type="submit" className="w-full" disabled={form.processing}>
                    {form.processing && <Spinner />}
                    {t('Confirm')}
                </Button>
            </form>
        </AuthCard>
    );
}
