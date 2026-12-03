import type { ComponentType } from 'react';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    locale: string;
    timezone: string | null;
    role: string | null;
    two_factor_enabled: boolean;
}

export interface SharedProps {
    app: { name: string; version: string };
    auth: { user: AuthUser | null; permissions: string[] };
    locale: string;
    locales: string[];
    timezone: string;
    flash: { success?: string | null; error?: string | null; warning?: string | null; shared_link?: string | null };
    unreadNotifications: number;
    sidebarOpen: boolean;
    errors: Record<string, string>;
    [key: string]: unknown;
}

export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

export interface Option {
    id: string;
    name: string;
}

export interface TagOption extends Option {
    is_testing: boolean;
}

export interface NavItem {
    title: string;
    href: string;
    icon: ComponentType<{ className?: string }>;
    permission?: string | string[];
    match?: string;
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: SharedProps;
    }
}

declare module 'react' {
    interface InputHTMLAttributes<T> {
        /** Hint for password managers (Safari, 1Password): the rules a new password must follow. */
        passwordrules?: string;
    }
}
