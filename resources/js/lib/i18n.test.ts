import { beforeAll, describe, expect, it } from 'vitest';
import { loadLocale, locale, msg, t } from '@/lib/i18n';
import { roleName } from '@/lib/roles';

describe('translations', () => {
    beforeAll(async () => {
        await loadLocale('it');
    });

    it('translates with the texts of the chosen language', () => {
        expect(locale()).toBe('it');
        expect(t('Subscribers')).toBe('Iscritti');
    });

    it('returns the text itself when no translation exists', () => {
        expect(t('A text nobody translated')).toBe('A text nobody translated');
        expect(msg('Subscribers')).toBe('Subscribers');
    });

    it('fills placeholders, longest name first', () => {
        expect(t(':from–:to of :total', { from: 1, to: 3, total: '3' })).toBe('1–3 di 3');
        expect(t('Invitation sent to :email.', { email: 'ada@example.test' })).toBe('Invito inviato a ada@example.test.');
        expect(t('Hello :name', { name: null })).toBe('Hello ');
    });

    it('falls back to English for a language that is not shipped', async () => {
        await loadLocale('xx');
        expect(t('Subscribers')).toBe('Subscribers');
        await loadLocale('it');
    });

    it('translates built-in role names and leaves custom ones alone', () => {
        expect(roleName('Administrator')).toBe('Amministratore');
        expect(roleName('Analyst')).toBe('Analista');
        expect(roleName('Subscribers')).toBe('Subscribers');
    });
});
