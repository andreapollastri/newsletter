import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { t } from '@/lib/i18n';

export interface CustomFieldDefinition {
    id: number;
    key: string;
    label: string;
    type: 'text' | 'number' | 'date' | 'boolean' | 'choice' | 'choices';
    options: string[];
}

export type CustomFieldValue = string | number | boolean | string[] | null;

const EMPTY = '__empty__';

/**
 * The input that fits the type of a custom field. An empty value clears the field.
 */
export function CustomFieldInput({ field, id, value, onChange }: { field: CustomFieldDefinition; id: string; value: CustomFieldValue; onChange: (value: CustomFieldValue) => void }) {
    switch (field.type) {
        case 'number':
            return <Input id={id} type="number" step="any" value={value === null ? '' : String(value)} onChange={(event) => onChange(event.target.value === '' ? null : event.target.value)} />;
        case 'date':
            return <Input id={id} type="date" value={typeof value === 'string' ? value : ''} onChange={(event) => onChange(event.target.value || null)} />;
        case 'boolean':
            return (
                <Select value={value === null ? EMPTY : value ? '1' : '0'} onValueChange={(next) => onChange(next === EMPTY ? null : next === '1')}>
                    <SelectTrigger id={id} className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value={EMPTY}>—</SelectItem>
                        <SelectItem value="1">{t('Yes')}</SelectItem>
                        <SelectItem value="0">{t('No')}</SelectItem>
                    </SelectContent>
                </Select>
            );
        case 'choice':
            return (
                <Select value={typeof value === 'string' && value !== '' ? value : EMPTY} onValueChange={(next) => onChange(next === EMPTY ? null : next)}>
                    <SelectTrigger id={id} className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value={EMPTY}>—</SelectItem>
                        {field.options.map((option) => (
                            <SelectItem key={option} value={option}>
                                {option}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            );
        case 'choices': {
            const selected = Array.isArray(value) ? value : [];

            return (
                <div id={id} className="grid gap-2 rounded-md border p-3">
                    {field.options.map((option) => (
                        <label key={option} className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={selected.includes(option)}
                                onCheckedChange={(checked) => {
                                    const next = checked === true ? [...selected, option] : selected.filter((item) => item !== option);
                                    onChange(next.length === 0 ? null : next);
                                }}
                            />
                            {option}
                        </label>
                    ))}
                </div>
            );
        }
        default:
            return <Input id={id} maxLength={2000} value={typeof value === 'string' ? value : ''} onChange={(event) => onChange(event.target.value || null)} />;
    }
}

/**
 * A value of a custom field as text, for lists and detail pages.
 */
export function customFieldText(value: CustomFieldValue | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? t('Yes') : t('No');
    }

    return Array.isArray(value) ? value.join(', ') : String(value);
}
