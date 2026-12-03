import { msg, t } from '@/lib/i18n';

const systemRoles: Record<string, string> = {
    Administrator: msg('Administrator'),
    Manager: msg('Manager'),
    Editor: msg('Editor'),
    Analyst: msg('Analyst'),
};

/**
 * Built-in roles are shown in the language of the reader; custom roles keep the name they were given.
 */
export function roleName(name: string): string {
    return name in systemRoles ? t(systemRoles[name]) : name;
}
