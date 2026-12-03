import { Link, router, useForm } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import type { FormEvent } from 'react';
import { AuthCard } from '@/components/auth-card';
import { Field } from '@/components/field';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/lib/i18n';

export default function Login({ status, passwordSignIn }: { status?: string; passwordSignIn: boolean }) {
    const form = useForm({ email: '', password: '', remember: false });
    const passkey = usePasskeyVerify({
        onSuccess: (response) => router.visit((response as { redirect?: string }).redirect ?? '/'),
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/login', { onFinish: () => form.reset('password') });
    };

    return (
        <AuthCard title={t('Sign in')} description={t('Enter your email and password to continue.')}>
            {status && <p className="rounded-md bg-success/10 px-3 py-2 text-center text-sm text-success">{status}</p>}

            {passkey.isSupported && (
                <div className="grid gap-2">
                    <Button type="button" variant="outline" className="w-full" onClick={passkey.verify} disabled={passkey.isLoading}>
                        {passkey.isLoading ? <Spinner /> : <KeyRound className="size-4" />}
                        {t('Sign in with a passkey')}
                    </Button>
                    {passkey.error && <p className="text-center text-xs font-medium text-destructive">{passkey.error}</p>}
                </div>
            )}

            {passwordSignIn && (
                <>
                    {passkey.isSupported && (
                        <div className="flex items-center gap-3 text-xs text-muted-foreground uppercase">
                            <span className="h-px flex-1 bg-border" />
                            {t('or')}
                            <span className="h-px flex-1 bg-border" />
                        </div>
                    )}
                    <form onSubmit={submit} className="grid gap-4">
                        <Field label={t('Email')} htmlFor="email" error={form.errors.email}>
                            <Input
                                id="email"
                                type="email"
                                autoComplete="username webauthn"
                                autoFocus
                                required
                                value={form.data.email}
                                onChange={(event) => form.setData('email', event.target.value)}
                            />
                        </Field>
                        <Field
                            label={
                                <span className="flex items-center justify-between">
                                    {t('Password')}
                                    <Link href="/forgot-password" className="text-xs font-normal text-muted-foreground underline-offset-4 hover:underline" tabIndex={-1}>
                                        {t('Forgot your password?')}
                                    </Link>
                                </span>
                            }
                            htmlFor="password"
                            error={form.errors.password}
                        >
                            <PasswordInput
                                id="password"
                                autoComplete="current-password"
                                required
                                value={form.data.password}
                                onChange={(event) => form.setData('password', event.target.value)}
                            />
                        </Field>
                        <div className="flex items-center gap-2">
                            <Checkbox id="remember" checked={form.data.remember} onCheckedChange={(checked) => form.setData('remember', checked === true)} />
                            <Label htmlFor="remember" className="font-normal">
                                {t('Remember me')}
                            </Label>
                        </div>
                        <Button type="submit" className="w-full" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('Sign in')}
                        </Button>
                    </form>
                </>
            )}
        </AuthCard>
    );
}
