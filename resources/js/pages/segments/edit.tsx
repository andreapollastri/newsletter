import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, FolderPlus, Plus, Trash2, Users } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { SubscriberStatus, subscriberStatuses } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { useViewer } from '@/hooks/use-viewer';
import { request } from '@/lib/http';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Condition {
    field: string;
    operator: string;
    value: string | number | null;
}

interface Group {
    match: 'all' | 'any';
    rules: Array<Condition | Group>;
}

interface Definition {
    field: string;
    label: string;
    kind: string;
    group: string;
    options?: string[];
}

interface Props {
    segment: { id: number | null; name: string; description: string; rules: Group };
    catalogue: Definition[];
    operators: Record<string, string[]>;
    tags: Array<{ id: string; name: string }>;
    messages: Array<{ id: string; subject: string }>;
}

interface Preview {
    subscribers: number;
    confirmed: number;
    sample: Array<{ id: string; email: string; name: string | null; status: string }>;
}

const isGroup = (rule: Condition | Group): rule is Group => 'rules' in rule;

const WITHOUT_VALUE = ['is_empty', 'is_not_empty', 'is_true', 'is_false'];

const operatorLabels: Record<string, string> = {
    contains: msg('contains'),
    not_contains: msg('does not contain'),
    is: msg('is'),
    is_not: msg('is not'),
    starts_with: msg('starts with'),
    ends_with: msg('ends with'),
    is_empty: msg('is empty'),
    is_not_empty: msg('is not empty'),
    has: msg('has'),
    has_not: msg('does not have'),
    before: msg('is before'),
    after: msg('is after'),
    in_last_days: msg('in the last … days'),
    not_in_last_days: msg('not in the last … days'),
    eq: '=',
    neq: '≠',
    gt: '>',
    gte: '≥',
    lt: '<',
    lte: '≤',
    is_true: msg('yes'),
    is_false: msg('no'),
    includes: msg('includes'),
    excludes: msg('does not include'),
    did: msg('yes'),
    did_not: msg('no'),
};

// Labels of the built-in subjects of a rule, and of their groups, come from the server in English.
const builtIn = [
    msg('Subscriber'), msg('Activity'), msg('Custom fields'), msg('Email'), msg('Name'), msg('Status'), msg('Tag'), msg('Added'), msg('Confirmed'),
    msg('Consent given through'), msg('Has bounced'), msg('Received a message'), msg('Opened a message'), msg('Clicked a link'),
    msg('Received the message'), msg('Opened the message'), msg('Clicked in the message'),
];
const consentSources: Record<string, string> = { form: msg('the sign-up form'), admin: msg('a person of the organisation'), import: msg('an import'), api: msg('the API'), legacy: msg('before version 3') };

function label(definition: Definition): string {
    return definition.group === 'Custom fields' ? definition.label : builtIn.includes(definition.label) ? t(definition.label) : definition.label;
}

function ValueInput({ definition, condition, onChange, tags, messages }: { definition: Definition; condition: Condition; onChange: (value: Condition['value']) => void; tags: Props['tags']; messages: Props['messages'] }) {
    if (WITHOUT_VALUE.includes(condition.operator)) {
        return null;
    }

    if (condition.operator === 'in_last_days' || condition.operator === 'not_in_last_days') {
        return <Input type="number" min={1} max={3650} aria-label={t('Days')} className="w-24" value={condition.value ?? ''} onChange={(event) => onChange(event.target.value === '' ? null : Number(event.target.value))} />;
    }

    const options: Array<{ value: string; label: string }> | null =
        definition.kind === 'tag'
            ? tags.map((tag) => ({ value: tag.id, label: tag.name }))
            : definition.kind === 'message'
              ? messages.map((message) => ({ value: message.id, label: message.subject }))
              : definition.kind === 'status'
                ? subscriberStatuses.map((status) => ({ value: status.value, label: t(status.label) }))
                : definition.field === 'consent_source'
                  ? (definition.options ?? []).map((option) => ({ value: option, label: t(consentSources[option] ?? option) }))
                  : definition.options
                    ? definition.options.map((option) => ({ value: option, label: option }))
                    : null;

    if (options) {
        return (
            <Select value={condition.value === null ? '' : String(condition.value)} onValueChange={onChange}>
                <SelectTrigger className="min-w-40 flex-1" aria-label={t('Value')}>
                    <SelectValue placeholder={t('Choose…')} />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        );
    }

    return (
        <Input
            type={definition.kind === 'date' ? 'date' : definition.kind === 'number' ? 'number' : 'text'}
            step="any"
            aria-label={t('Value')}
            className="min-w-40 flex-1"
            value={condition.value ?? ''}
            onChange={(event) => onChange(event.target.value === '' ? null : event.target.value)}
        />
    );
}

function GroupEditor({ group, onChange, onRemove, depth, options }: { group: Group; onChange: (group: Group) => void; onRemove?: () => void; depth: number; options: Pick<Props, 'catalogue' | 'operators' | 'tags' | 'messages'> }) {
    const { catalogue, operators } = options;
    const definitions = Object.fromEntries(catalogue.map((definition) => [definition.field, definition]));
    const groups = [...new Set(catalogue.map((definition) => definition.group))];

    const setRule = (index: number, rule: Condition | Group) => onChange({ ...group, rules: group.rules.map((current, position) => (position === index ? rule : current)) });
    const removeRule = (index: number) => onChange({ ...group, rules: group.rules.filter((_, position) => position !== index) });
    const firstOperator = (field: string) => operators[definitions[field].kind][0];

    return (
        <div className={cn('grid gap-3', depth > 1 && 'rounded-md border bg-muted/30 p-3')}>
            <div className="flex flex-wrap items-center gap-2 text-sm">
                <Select value={group.match} onValueChange={(value) => onChange({ ...group, match: value as Group['match'] })}>
                    <SelectTrigger className="w-auto" aria-label={t('How the rules combine')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('All of these are true')}</SelectItem>
                        <SelectItem value="any">{t('At least one of these is true')}</SelectItem>
                    </SelectContent>
                </Select>
                {onRemove && (
                    <Button type="button" variant="ghost" size="sm" className="ml-auto text-destructive" onClick={onRemove}>
                        <Trash2 className="size-4" />
                        {t('Remove the group')}
                    </Button>
                )}
            </div>

            {group.rules.length === 0 && <p className="text-sm text-muted-foreground">{depth === 1 ? t('No rules yet: the segment matches everybody.') : t('An empty group changes nothing.')}</p>}

            {group.rules.map((rule, index) =>
                isGroup(rule) ? (
                    <GroupEditor key={index} group={rule} onChange={(next) => setRule(index, next)} onRemove={() => removeRule(index)} depth={depth + 1} options={options} />
                ) : (
                    <div key={index} className="flex flex-wrap items-center gap-2">
                        <Select value={rule.field} onValueChange={(field) => setRule(index, { field, operator: firstOperator(field), value: null })}>
                            <SelectTrigger className="w-56" aria-label={t('What the rule is about')}>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {groups.map((name) => (
                                    <SelectGroup key={name}>
                                        <SelectLabel>{t(name)}</SelectLabel>
                                        {catalogue
                                            .filter((definition) => definition.group === name)
                                            .map((definition) => (
                                                <SelectItem key={definition.field} value={definition.field}>
                                                    {label(definition)}
                                                </SelectItem>
                                            ))}
                                    </SelectGroup>
                                ))}
                            </SelectContent>
                        </Select>
                        {definitions[rule.field] ? (
                            <>
                                <Select value={rule.operator} onValueChange={(operator) => setRule(index, { ...rule, operator, value: WITHOUT_VALUE.includes(operator) ? null : rule.value })}>
                                    <SelectTrigger className="w-48" aria-label={t('Condition')}>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {operators[definitions[rule.field].kind].map((operator) => (
                                            <SelectItem key={operator} value={operator}>
                                                {t(operatorLabels[operator] ?? operator)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <ValueInput definition={definitions[rule.field]} condition={rule} onChange={(value) => setRule(index, { ...rule, value })} tags={options.tags} messages={options.messages} />
                            </>
                        ) : (
                            <span className="text-sm text-destructive">{t('This field no longer exists: remove the rule.')}</span>
                        )}
                        <Button type="button" variant="ghost" size="icon" className="ml-auto size-8 shrink-0" aria-label={t('Remove')} onClick={() => removeRule(index)}>
                            <Trash2 className="size-4" />
                        </Button>
                    </div>
                ),
            )}

            <div className="flex flex-wrap gap-2">
                <Button type="button" variant="outline" size="sm" onClick={() => onChange({ ...group, rules: [...group.rules, { field: catalogue[0].field, operator: firstOperator(catalogue[0].field), value: null }] })}>
                    <Plus className="size-4" />
                    {t('Add a rule')}
                </Button>
                {depth < 2 && (
                    <Button type="button" variant="outline" size="sm" onClick={() => onChange({ ...group, rules: [...group.rules, { match: group.match === 'all' ? 'any' : 'all', rules: [] }] })}>
                        <FolderPlus className="size-4" />
                        {t('Add a group')}
                    </Button>
                )}
            </div>
        </div>
    );
}

/** Rules that are still being filled in are left out of the live count. */
function complete(group: Group): Group {
    return {
        match: group.match,
        rules: group.rules
            .map((rule) => (isGroup(rule) ? complete(rule) : rule))
            .filter((rule) => isGroup(rule) || WITHOUT_VALUE.includes(rule.operator) || (rule.value !== null && rule.value !== '')),
    };
}

export default function SegmentEdit({ segment, catalogue, operators, tags, messages }: Props) {
    const viewer = useViewer();
    // The rules are a tree: they are kept beside the form and joined to it when it is sent.
    const form = useForm({ name: segment.name, description: segment.description });
    const [rules, setRules] = useState<Group>(segment.rules);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [deleting, setDeleting] = useState(false);
    const exists = segment.id !== null;
    const errors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        let cancelled = false;
        const timer = setTimeout(() => {
            request<Preview>('/segments/preview', { method: 'POST', body: { rules: complete(rules) } })
                .then((data) => !cancelled && setPreview(data))
                .catch(() => !cancelled && setPreview(null));
        }, 400);

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [rules]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, rules: JSON.parse(JSON.stringify(rules)) }));
        if (exists) {
            form.put(`/segments/${segment.id}`, { preserveScroll: true });
        } else {
            form.post('/segments');
        }
    };

    return (
        <form onSubmit={submit} className="@container/editor">
            <Page
                title={exists ? form.data.name || t('Segment') : t('New segment')}
                description={t('Say who belongs to the segment. The count on the right follows the rules as you write them.')}
                actions={
                    <>
                        <Button type="button" variant="outline" asChild>
                            <Link href="/segments">
                                <ArrowLeft className="size-4" />
                                {t('Segments')}
                            </Link>
                        </Button>
                        {exists && (
                            <Button type="button" variant="outline" className="text-destructive" onClick={() => setDeleting(true)}>
                                <Trash2 className="size-4" />
                                {t('Delete')}
                            </Button>
                        )}
                        <Button type="submit" disabled={form.processing}>
                            {exists ? t('Save') : t('Create')}
                        </Button>
                    </>
                }
            >
                <div className="grid grid-cols-1 items-start gap-6 @5xl/editor:grid-cols-3">
                    <div className="grid min-w-0 grid-cols-1 gap-6 @5xl/editor:col-span-2">
                        <Card>
                            <CardContent className="grid gap-5 sm:grid-cols-2">
                                <Field label={t('Name')} htmlFor="segment-name" error={errors.name}>
                                    <Input id="segment-name" required maxLength={120} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                                </Field>
                                <Field label={t('Description')} htmlFor="segment-description" error={errors.description}>
                                    <Input id="segment-description" maxLength={255} value={form.data.description} onChange={(event) => form.setData('description', event.target.value)} />
                                </Field>
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Rules')}</CardTitle>
                                <CardDescription>{t('A message sent to a segment always goes to confirmed subscribers only, whatever the rules say.')}</CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-3">
                                <GroupEditor group={rules} onChange={setRules} depth={1} options={{ catalogue, operators, tags, messages }} />
                                {errors.rules && (
                                    <p className="text-sm font-medium text-destructive" role="alert">
                                        {errors.rules}
                                    </p>
                                )}
                            </CardContent>
                        </Card>
                    </div>

                    <Card className="@5xl/editor:sticky @5xl/editor:top-20">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2">
                                <Users className="size-4" />
                                {t('Who matches now')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            {preview === null ? (
                                <Skeleton className="h-24" />
                            ) : (
                                <>
                                    <div className="flex flex-wrap gap-6">
                                        <div>
                                            <p className="text-3xl font-semibold tabular-nums">{viewer.number(preview.subscribers)}</p>
                                            <p className="text-xs text-muted-foreground">{t('subscribers')}</p>
                                        </div>
                                        <div>
                                            <p className="text-3xl font-semibold tabular-nums">{viewer.number(preview.confirmed)}</p>
                                            <p className="text-xs text-muted-foreground">{t('can receive messages')}</p>
                                        </div>
                                    </div>
                                    <ul className="grid gap-2 text-sm">
                                        {preview.sample.map((subscriber) => (
                                            <li key={subscriber.id} className="flex items-center justify-between gap-3">
                                                <Link href={`/subscribers/${subscriber.id}`} className="min-w-0 truncate hover:underline">
                                                    {subscriber.email}
                                                </Link>
                                                <SubscriberStatus status={subscriber.status} />
                                            </li>
                                        ))}
                                    </ul>
                                    {preview.subscribers > preview.sample.length && <p className="text-xs text-muted-foreground">{t('…and :count more.', { count: viewer.number(preview.subscribers - preview.sample.length) })}</p>}
                                </>
                            )}
                            <p className="border-t pt-4 text-sm text-pretty text-muted-foreground">
                                {exists
                                    ? t('To send to this segment, choose it under Audience when you write a message. It is worked out again when the message goes out.')
                                    : t('Once created, the segment can be chosen under Audience when you write a message.')}
                            </p>
                            {exists && (
                                <div className="flex flex-wrap gap-2">
                                    {viewer.can('messages.create') && (
                                        <Button type="button" variant="outline" size="sm" asChild>
                                            <Link href={`/messages/create?segment=${segment.id}`}>{t('Write a message for this segment')}</Link>
                                        </Button>
                                    )}
                                    {viewer.can('subscribers.view') && (
                                        <Button type="button" variant="outline" size="sm" asChild>
                                            <Link href={`/subscribers?segment=${segment.id}`}>{t('See who matches')}</Link>
                                        </Button>
                                    )}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <Confirm
                    open={deleting}
                    onOpenChange={setDeleting}
                    title={t('Delete :name?', { name: segment.name })}
                    description={t('Draft messages that use this segment go back to all subscribers, within their tags.')}
                    confirmLabel={t('Delete')}
                    destructive
                    onConfirm={() => router.delete(`/segments/${segment.id}`)}
                />
            </Page>
        </form>
    );
}
