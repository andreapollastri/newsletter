import { t } from '@/lib/i18n';
import art from './door-art.svg?raw';

/**
 * The other half of the door, from 1024px: an abstract composition in Newsletter's colours, its motto and what it is.
 */
export function DoorArt() {
    return (
        <aside className="door-art" aria-hidden="true">
            <div className="door-figure" dangerouslySetInnerHTML={{ __html: art }} />
            <div className="door-copy">
                <p className="door-eyebrow">{t('Self-hosted newsletter')}</p>
                <h2 className="door-motto">
                    {t('Send it.')} <span>{t('Keep the list.')}</span>
                </h2>
                <p className="door-caption">{t('Lists, campaigns and automations — and the subscribers stay yours.')}</p>
            </div>
        </aside>
    );
}
