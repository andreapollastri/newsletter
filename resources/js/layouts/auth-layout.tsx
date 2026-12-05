import { usePage } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import type { ReactNode } from 'react';
import { DoorArt } from '@/components/door/door-art';
import { t } from '@/lib/i18n';

/**
 * The door: the form on one side, an abstract composition in Newsletter's colours on the other (from 1024px) — the
 * sign-in of every product of the family looks like this.
 */
export default function AuthLayout({ children }: { children: ReactNode }) {
    const { app } = usePage().props;

    return (
        <div className="grid min-h-svh lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]">
            <div className="flex min-w-0 flex-col gap-4 p-6 md:p-10">
                <header className="flex items-center gap-2 font-semibold tracking-tight">
                    <div className="flex size-8 items-center justify-center rounded-lg bg-primary text-primary-foreground">
                        <Mail className="size-4" />
                    </div>
                    {app.name}
                </header>
                <main className="flex flex-1 items-center justify-center">
                    <div className="flex w-full max-w-sm flex-col gap-6">{children}</div>
                </main>
                <footer className="text-center text-xs text-muted-foreground">
                    Newsletter {app.version} · {t('A newsletter system you host yourself.')}
                </footer>
            </div>
            <DoorArt />
        </div>
    );
}
