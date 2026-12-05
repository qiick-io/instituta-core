import { useTranslation } from 'react-i18next';
import AppearanceTabs from '@/components/appearance-tabs';
import Heading from '@/components/heading';
import { TextPreferences } from '@/components/settings/text-preferences';
import { useTextDisplayPreferences } from '@/hooks/use-text-display-preferences';

/** Per-browser theme and reading preferences for the signed-in person. */
export function PersonalAppearance() {
    const { t } = useTranslation();
    const { preferences, updateTextPreferences } = useTextDisplayPreferences();

    return (
        <div id="appearance" className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.appearance.personalTitle')}
                description={t('settings.appearance.personalDescription')}
            />
            <AppearanceTabs />
            <TextPreferences
                preferences={preferences}
                onChange={updateTextPreferences}
            />
        </div>
    );
}
