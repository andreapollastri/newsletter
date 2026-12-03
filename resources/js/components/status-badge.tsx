import { Badge } from '@/components/ui/badge';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

const tones = {
    neutral: 'border-transparent bg-muted text-muted-foreground',
    success: 'border-transparent bg-success/12 text-success',
    warning: 'border-transparent bg-warning/15 text-warning',
    danger: 'border-transparent bg-destructive/12 text-destructive',
    info: 'border-transparent bg-chart-1/12 text-chart-1',
} as const;

export type Tone = keyof typeof tones;

export function ToneBadge({ tone = 'neutral', children, className }: { tone?: Tone; children: React.ReactNode; className?: string }) {
    return (
        <Badge variant="outline" className={cn('font-medium', tones[tone], className)}>
            {children}
        </Badge>
    );
}

const subscriber: Record<string, [string, Tone]> = {
    pending: [msg('Pending'), 'warning'],
    confirmed: [msg('Confirmed'), 'success'],
    unsubscribed: [msg('Unsubscribed'), 'neutral'],
    bounced: [msg('Bounced'), 'danger'],
};

const message: Record<string, [string, Tone]> = {
    draft: [msg('Draft'), 'neutral'],
    ready: [msg('Ready'), 'warning'],
    sending: [msg('Sending'), 'info'],
    paused: [msg('Paused'), 'warning'],
    sent: [msg('Sent'), 'success'],
};

const automation: Record<string, [string, Tone]> = {
    draft: [msg('Draft'), 'neutral'],
    active: [msg('Switched on'), 'success'],
    paused: [msg('Paused'), 'warning'],
};

export function AutomationStatus({ status }: { status: string }) {
    const [label, tone] = automation[status] ?? [status, 'neutral'];

    return <ToneBadge tone={tone}>{t(label)}</ToneBadge>;
}

export function SubscriberStatus({ status }: { status: string }) {
    const [label, tone] = subscriber[status] ?? [status, 'neutral'];

    return <ToneBadge tone={tone}>{t(label)}</ToneBadge>;
}

export function MessageStatus({ status }: { status: string }) {
    const [label, tone] = message[status] ?? [status, 'neutral'];

    return <ToneBadge tone={tone}>{t(label)}</ToneBadge>;
}

export const subscriberStatuses = Object.entries(subscriber).map(([value, [label]]) => ({ value, label }));
export const messageStatuses = Object.entries(message).map(([value, [label]]) => ({ value, label }));
