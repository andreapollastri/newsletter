/**
 * Translations come from the same `lang/*.json` files PHP uses: the key is the English text.
 */
type Dictionary = Record<string, string>;

const loaders = import.meta.glob<{ default: Dictionary }>('../../../lang/*.json');

let dictionary: Dictionary = {};
let current = 'en';

export async function loadLocale(locale: string): Promise<void> {
    const loader = loaders[`../../../lang/${locale}.json`] ?? loaders['../../../lang/en.json'];
    dictionary = loader ? (await loader()).default : {};
    current = locale;
}

export function locale(): string {
    return current;
}

export function t(key: string, replace: Record<string, string | number | null | undefined> = {}): string {
    let text = dictionary[key] ?? key;

    // Longest names first, as Laravel does: `:to` must not eat the start of `:total`.
    for (const [name, value] of Object.entries(replace).sort(([a], [b]) => b.length - a.length)) {
        text = text.replaceAll(`:${name}`, String(value ?? ''));
    }

    return text;
}

/**
 * Marks a text that is translated later, where it is used (`t(label)`), so that the check for
 * missing translations finds it.
 */
export const msg = (key: string): string => key;
