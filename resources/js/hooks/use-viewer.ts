import { usePage } from '@inertiajs/react';
import { useMemo } from 'react';
import { formatDate, formatDateTime, formatRelative, resolveZone, zoneLabel } from '@/lib/dates';

/**
 * Who is looking: their permissions, language and time zone.
 */
export function useViewer() {
    const { auth, locale, timezone } = usePage().props;

    return useMemo(() => {
        const zone = resolveZone(auth.user?.timezone, timezone);
        const permissions = new Set(auth.permissions);

        return {
            user: auth.user,
            locale,
            zone,
            organisationZone: timezone,
            zoneName: zoneLabel(zone, locale),
            can: (permission: string | string[]): boolean =>
                Array.isArray(permission) ? permission.some((p) => permissions.has(p)) : permissions.has(permission),
            dateTime: (iso: string | null | undefined) => formatDateTime(iso, locale, zone),
            date: (iso: string | null | undefined) => formatDate(iso, locale, zone),
            relative: (iso: string | null | undefined) => formatRelative(iso, locale),
            number: (value: number) => new Intl.NumberFormat(locale).format(value),
        };
    }, [auth, locale, timezone]);
}
