import { Check, ChevronsUpDown, X } from 'lucide-react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { TagOption } from '@/types';

export function TagsSelect({
    options,
    value,
    onChange,
    placeholder,
    id,
}: {
    options: TagOption[];
    value: string[];
    onChange: (value: string[]) => void;
    placeholder?: string;
    id?: string;
}) {
    const [open, setOpen] = useState(false);
    const selected = options.filter((option) => value.includes(option.id));
    const toggle = (optionId: string) => onChange(value.includes(optionId) ? value.filter((v) => v !== optionId) : [...value, optionId]);

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button id={id} type="button" variant="outline" role="combobox" aria-expanded={open} className="h-auto min-h-9 w-full justify-between px-3 py-1.5 font-normal">
                    <span className="flex min-w-0 flex-wrap gap-1">
                        {selected.length === 0 && <span className="text-muted-foreground">{placeholder ?? t('Select tags…')}</span>}
                        {selected.map((option) => (
                            <Badge key={option.id} variant="secondary" className="max-w-full gap-1">
                                <span className="truncate">{option.name}</span>
                                <span
                                    role="button"
                                    tabIndex={0}
                                    aria-label={t('Remove :name', { name: option.name })}
                                    className="rounded-sm opacity-60 hover:opacity-100"
                                    onClick={(event) => {
                                        event.stopPropagation();
                                        toggle(option.id);
                                    }}
                                    onKeyDown={(event) => {
                                        if (event.key === 'Enter' || event.key === ' ') {
                                            event.preventDefault();
                                            event.stopPropagation();
                                            toggle(option.id);
                                        }
                                    }}
                                >
                                    <X className="size-3" />
                                </span>
                            </Badge>
                        ))}
                    </span>
                    <ChevronsUpDown className="size-4 shrink-0 opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-(--radix-popover-trigger-width) min-w-64 p-0" align="start">
                <Command>
                    <CommandInput placeholder={t('Search…')} />
                    <CommandList>
                        <CommandEmpty>{t('Nothing found.')}</CommandEmpty>
                        <CommandGroup>
                            {options.map((option) => (
                                <CommandItem key={option.id} value={option.name} onSelect={() => toggle(option.id)}>
                                    <Check className={cn('size-4', value.includes(option.id) ? 'opacity-100' : 'opacity-0')} />
                                    <span className="truncate">{option.name}</span>
                                    {option.is_testing && <span className="ml-auto text-xs text-muted-foreground">{t('testing')}</span>}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}
