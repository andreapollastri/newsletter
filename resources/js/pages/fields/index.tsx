import { router, useForm } from '@inertiajs/react';
import { MoreHorizontal, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import type { CustomFieldDefinition } from '@/components/custom-field-input';
import { EmptyRow } from '@/components/data-table';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';

type FieldRow = CustomFieldDefinition & { values_count: number };

export const fieldTypes: Record<string, string> = {
    text: msg('Text'),
    number: msg('Number'),
    date: msg('Date'),
    boolean: msg('Yes or no'),
    choice: msg('One choice'),
    choices: msg('Several choices'),
};

function FieldDialog({ field, open, onOpenChange }: { field: FieldRow | null; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ label: field?.label ?? '', type: field?.type ?? 'text', options: field?.options ?? ([] as string[]) });
    const errors = form.errors as Record<string, string | undefined>;
    const hasOptions = form.data.type === 'choice' || form.data.type === 'choices';

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onOpenChange(false) };
        if (field) {
            form.put(`/fields/${field.id}`, options);
        } else {
            form.post('/fields', options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>{field ? t('Edit field') : t('New field')}</DialogTitle>
                        <DialogDescription>{field ? t('The type and the key of a field cannot change: values and merge tags depend on them.') : t('Something you want to know about subscribers: a city, a plan, a birthday.')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('Name')} htmlFor="field-label" error={errors.label}>
                        <Input id="field-label" autoFocus required maxLength={120} value={form.data.label} onChange={(event) => form.setData('label', event.target.value)} />
                    </Field>
                    {!field && (
                        <Field label={t('Type')} htmlFor="field-type" error={errors.type}>
                            <Select value={form.data.type} onValueChange={(value) => form.setData('type', value as CustomFieldDefinition['type'])}>
                                <SelectTrigger id="field-type" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(fieldTypes).map(([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            {t(label)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    )}
                    {hasOptions && (
                        <Field label={t('Options')} error={errors.options}>
                            <div className="grid gap-2">
                                {form.data.options.map((option, index) => (
                                    <div key={index} className="grid gap-1">
                                        <div className="flex gap-2">
                                            <Input
                                                aria-label={t('Option :number', { number: index + 1 })}
                                                required
                                                maxLength={120}
                                                value={option}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'options',
                                                        form.data.options.map((current, position) => (position === index ? event.target.value : current)),
                                                    )
                                                }
                                            />
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('Remove')}
                                                onClick={() =>
                                                    form.setData(
                                                        'options',
                                                        form.data.options.filter((_, position) => position !== index),
                                                    )
                                                }
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        </div>
                                        {errors[`options.${index}`] && <p className="text-xs font-medium text-destructive">{errors[`options.${index}`]}</p>}
                                    </div>
                                ))}
                                <Button type="button" variant="outline" size="sm" className="w-fit" onClick={() => form.setData('options', [...form.data.options, ''])}>
                                    <Plus className="size-4" />
                                    {t('Add an option')}
                                </Button>
                            </div>
                        </Field>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function FieldsIndex({ fields }: { fields: FieldRow[] }) {
    const viewer = useViewer();
    const [editing, setEditing] = useState<FieldRow | null | undefined>(undefined);
    const [deleting, setDeleting] = useState<FieldRow | null>(null);

    return (
        <Page
            title={t('Custom fields')}
            description={t('What you keep about subscribers besides name and address. Use them in segments and in messages, as merge tags.')}
            actions={
                <Button onClick={() => setEditing(null)}>
                    <Plus className="size-4" />
                    {t('New field')}
                </Button>
            }
        >
            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Name')}</TableHead>
                            <TableHead>{t('Type')}</TableHead>
                            <TableHead className="hidden md:table-cell">{t('Merge tag')}</TableHead>
                            <TableHead className="text-right">{t('Subscribers with a value')}</TableHead>
                            <TableHead className="w-12" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {fields.length === 0 && <EmptyRow colSpan={5} title={t('No custom fields yet')} description={t('Add the first one, then fill it by hand, with an import or through the API.')} />}
                        {fields.map((field) => (
                            <TableRow key={field.id}>
                                <TableCell>
                                    <span className="font-medium">{field.label}</span>
                                    {field.options.length > 0 && <p className="max-w-md truncate text-xs text-muted-foreground">{field.options.join(' · ')}</p>}
                                </TableCell>
                                <TableCell>
                                    <Badge variant="secondary">{t(fieldTypes[field.type] ?? field.type)}</Badge>
                                </TableCell>
                                <TableCell className="hidden font-mono text-xs md:table-cell">{`{{field.${field.key}}}`}</TableCell>
                                <TableCell className="text-right tabular-nums">{viewer.number(field.values_count)}</TableCell>
                                <TableCell>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="ghost" size="icon" className="size-8" aria-label={t('Actions')}>
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem onClick={() => setEditing(field)}>{t('Edit')}</DropdownMenuItem>
                                            <DropdownMenuItem variant="destructive" onClick={() => setDeleting(field)}>
                                                {t('Delete')}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>

            {editing !== undefined && <FieldDialog key={editing?.id ?? 'new'} field={editing} open onOpenChange={(open) => !open && setEditing(undefined)} />}
            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete :name?', { name: deleting?.label })}
                description={t('The field and the values of :count subscribers are deleted for good. Segments that use it will match nobody for that rule.', { count: deleting?.values_count ?? 0 })}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/fields/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}
