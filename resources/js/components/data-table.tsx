import { Link, router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ChevronLeft, ChevronRight, ChevronsUpDown, Search } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types';

/** Reloads the current page with new query parameters, keeping scroll and local state. */
export function applyFilters(params: Record<string, string | number | null | undefined>): void {
    const query: Record<string, string | number> = {};
    const current = new URLSearchParams(window.location.search);

    current.forEach((value, key) => {
        if (key !== 'page') {
            query[key] = value;
        }
    });

    for (const [key, value] of Object.entries(params)) {
        if (value === null || value === undefined || value === '') {
            delete query[key];
        } else {
            query[key] = value;
        }
    }

    router.get(window.location.pathname, query, { preserveState: true, preserveScroll: true, replace: true });
}

export function SearchInput({ value, placeholder, name = 'search' }: { value: string; placeholder?: string; name?: string }) {
    const [text, setText] = useState(value);
    const first = useRef(true);

    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }
        const timer = setTimeout(() => applyFilters({ [name]: text }), 300);

        return () => clearTimeout(timer);
    }, [text, name]);

    return (
        <div className="relative w-full sm:w-72">
            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
            <Input
                type="search"
                value={text}
                onChange={(event) => setText(event.target.value)}
                placeholder={placeholder ?? t('Search…')}
                className="pl-8"
                aria-label={placeholder ?? t('Search…')}
            />
        </div>
    );
}

export function SortHeader({ column, sort, direction, children }: { column: string; sort: string; direction: string; children: ReactNode }) {
    const active = sort === column;
    const Icon = !active ? ChevronsUpDown : direction === 'asc' ? ArrowUp : ArrowDown;

    return (
        <button
            type="button"
            className={cn('-ml-2 inline-flex items-center gap-1 rounded-md px-2 py-1 hover:bg-accent', active && 'text-foreground')}
            onClick={() => applyFilters({ sort: column, direction: active && direction === 'asc' ? 'desc' : 'asc' })}
        >
            {children}
            <Icon className="size-3.5 opacity-60" />
        </button>
    );
}

export function Toolbar({ children }: { children: ReactNode }) {
    return <div className="flex flex-wrap items-center gap-2">{children}</div>;
}

export function TablePagination<T>({ page }: { page: Paginated<T> }) {
    if (page.total === 0) {
        return null;
    }

    const previous = page.links[0]?.url;
    const next = page.links[page.links.length - 1]?.url;

    return (
        <div className="flex items-center justify-between gap-4 px-1 text-sm text-muted-foreground">
            <span>{t(':from–:to of :total', { from: page.from ?? 0, to: page.to ?? 0, total: new Intl.NumberFormat().format(page.total) })}</span>
            {page.last_page > 1 && (
                <div className="flex items-center gap-2">
                    <span className="hidden sm:inline">{t('Page :page of :pages', { page: page.current_page, pages: page.last_page })}</span>
                    <Button variant="outline" size="icon" className="size-8" disabled={!previous} asChild={!!previous} aria-label={t('Previous page')}>
                        {previous ? (
                            <Link href={previous} preserveScroll preserveState>
                                <ChevronLeft className="size-4" />
                            </Link>
                        ) : (
                            <ChevronLeft className="size-4" />
                        )}
                    </Button>
                    <Button variant="outline" size="icon" className="size-8" disabled={!next} asChild={!!next} aria-label={t('Next page')}>
                        {next ? (
                            <Link href={next} preserveScroll preserveState>
                                <ChevronRight className="size-4" />
                            </Link>
                        ) : (
                            <ChevronRight className="size-4" />
                        )}
                    </Button>
                </div>
            )}
        </div>
    );
}

export function EmptyRow({ colSpan, title, description, action }: { colSpan: number; title: string; description?: string; action?: ReactNode }) {
    return (
        <tr>
            <td colSpan={colSpan} className="px-6 py-14 text-center">
                <p className="text-sm font-medium">{title}</p>
                {description && <p className="mx-auto mt-1 max-w-sm text-sm text-muted-foreground">{description}</p>}
                {action && <div className="mt-4 flex justify-center">{action}</div>}
            </td>
        </tr>
    );
}
