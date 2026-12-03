import { Link } from '@inertiajs/react';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export function AccountTabs({ current }: { current: 'profile' | 'security' }) {
    const tabs: Array<[typeof current, string, string]> = [
        ['profile', msg('Profile'), '/account/profile'],
        ['security', msg('Security'), '/account/security'],
    ];

    return (
        <nav className="flex gap-1 border-b" aria-label={t('Account')}>
            {tabs.map(([key, label, href]) => (
                <Link
                    key={key}
                    href={href}
                    className={cn('-mb-px border-b-2 px-3 py-2 text-sm font-medium', current === key ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground')}
                    aria-current={current === key ? 'page' : undefined}
                >
                    {t(label)}
                </Link>
            ))}
        </nav>
    );
}
