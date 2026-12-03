import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { DateTime } from '@/components/date-time';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';
import { roleName } from '@/lib/roles';

interface Props {
    upgradedAt: string | null;
    timezone: { from: string; mode: string; tables: number; rows: number; skipped: string[]; converted_at: string } | null;
    organisationTimezone: string;
    roles: Record<string, number>;
    twoFactor: { moved: string[]; setup_required: string[] };
    queue: string | null;
}

function Section({ title, description, children }: { title: string; description: string; children: ReactNode }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-3 text-sm">{children}</CardContent>
        </Card>
    );
}

export default function UpgradeNotice({ upgradedAt, timezone, organisationTimezone, roles, twoFactor, queue }: Props) {
    const viewer = useViewer();

    return (
        <Page
            width="narrow"
            title={t('What changed in version 3')}
            description={
                <>
                    {t('This installation was upgraded from Newsletter 2.')} {upgradedAt && <DateTime value={upgradedAt} />}
                </>
            }
            actions={
                <Button variant="outline" asChild>
                    <Link href="/settings">
                        <ArrowLeft className="size-4" />
                        {t('Settings')}
                    </Link>
                </Button>
            }
        >
            <Section title={t('Roles and permissions')} description={t('The three roles of version 2 are now built from permissions, and you can create your own.')}>
                <ul className="grid gap-1">
                    {Object.entries(roles).map(([role, count]) => (
                        <li key={role} className="flex justify-between">
                            <span>{roleName(role)}</span>
                            <span className="text-muted-foreground tabular-nums">{t(':count people', { count })}</span>
                        </li>
                    ))}
                </ul>
                <p className="text-muted-foreground">{t('Everyone kept exactly what they could do before.')}</p>
            </Section>

            <Section title={t('Second factor')} description={t('Sign-in now uses an authenticator app or a passkey. Codes by email are gone.')}>
                {twoFactor.moved.length > 0 && (
                    <p>
                        {t('These people keep using the same authenticator app. Their recovery codes were replaced: they should save the new ones from Account → Security.')}
                        <span className="mt-1 block text-muted-foreground">{twoFactor.moved.join(', ')}</span>
                    </p>
                )}
                {twoFactor.setup_required.length > 0 && (
                    <p>
                        {t('These people used codes by email: at their next sign-in they must set up an authenticator app or a passkey.')}
                        <span className="mt-1 block text-muted-foreground">{twoFactor.setup_required.join(', ')}</span>
                    </p>
                )}
                {twoFactor.moved.length === 0 && twoFactor.setup_required.length === 0 && <p className="text-muted-foreground">{t('Nobody had a second factor: nothing to do.')}</p>}
            </Section>

            <Section title={t('Dates and times')} description={t('Times are now stored in UTC and shown to each person in their own time zone.')}>
                {timezone && (
                    <p>
                        {t(':rows values in :tables tables were converted from :zone to UTC.', { rows: viewer.number(timezone.rows), tables: timezone.tables, zone: timezone.from })}
                    </p>
                )}
                <p>{t('The organisation zone is set to :zone, so everything reads as it did before. Each person can choose their own in Account → Profile.', { zone: organisationTimezone })}</p>
                <p className="text-muted-foreground">
                    {t('One limit: for the hour that is repeated when clocks go back (the last Sunday of October, 02:00–02:59), version 2 did not record which of the two it was. Those times are read as the first one, so they can be one hour off.')}
                </p>
            </Section>

            <Section title={t('Sending queue')} description={t('Version 3 sends on the default queue of Laravel.')}>
                <p>
                    {queue
                        ? t('This installation still sends on the ":queue" queue, where its workers were listening. Make sure a worker also listens on the default queue: sending will move there by itself.', { queue })
                        : t('This installation sends on the default queue.')}
                </p>
                {queue && <pre className="overflow-x-auto rounded-md border bg-muted/40 p-3 text-xs">php artisan queue:work --queue=default,{queue}</pre>}
            </Section>
        </Page>
    );
}
