import { Form, Head, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import AppearanceSettingsController from '@/actions/App/Http/Controllers/Settings/AppearanceSettingsController';
import Heading from '@/components/heading';
import { AppearanceSettingsFields } from '@/components/settings/appearance-settings-fields';
import { applyThemeCss, buildPreviewThemeCss } from '@/lib/theme-css';
import { brandPassesAa } from '@/lib/brand-contrast';
import { edit as editAppearance } from '@/routes/appearance';
import type {
    AppearanceSettings,
    ProjectAppearance,
    ThemePresetSlug,
} from '@/types';
import AppLayout from '@/layouts/app-layout';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';

/**
 * Re-apply the saved theme CSS (shared Inertia props) over the live preview.
 */
function restoreThemeFromAppearance(
    appearance: ProjectAppearance | undefined,
): void {
    if (appearance?.themeCss) {
        applyThemeCss(appearance.themeCss);
    }
}

/**
 * Instance Appearance: theme presets, brand colours and the default colour scheme.
 */
export default function Appearance({
    appearance,
}: {
    appearance: AppearanceSettings;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.appearance');
    const layoutProps = {
        breadcrumbs: [
            { title: t('settingsNavigation.title'), href: editProfile() },
            {
                title,
                href: editAppearance(),
            },
        ],
    };
    const { projectAppearance } = usePage().props;

    const initialThemePreset = appearance.theme_preset ?? 'salvia';
    const initialColor = appearance.project_color ?? null;
    const initialColorDark = appearance.project_color_dark ?? null;
    const initialAppearance = appearance.default_appearance ?? 'system';
    const themePresets = appearance.theme_presets ?? [];

    const [themePreset, setThemePresetState] =
        useState<ThemePresetSlug>(initialThemePreset);
    const [projectColor, setProjectColor] = useState<string | null>(
        initialColor,
    );
    const [projectColorDark, setProjectColorDark] = useState<string | null>(
        initialColorDark,
    );
    const [defaultAppearance, setDefaultAppearance] =
        useState(initialAppearance);

    const selectedPreset =
        themePresets.find((preset) => preset.slug === themePreset) ??
        themePresets[0];
    const displayColor =
        projectColor ?? selectedPreset?.swatchLight ?? '#0E7C86';
    const displayColorDark =
        projectColorDark ??
        projectColor ??
        selectedPreset?.swatchDark ??
        '#2CB1BC';
    const hasCustomColor = Boolean(projectColor || projectColorDark);
    const showsContrastWarning =
        hasCustomColor && !brandPassesAa(projectColor, projectColorDark);

    const setThemePreset = (value: ThemePresetSlug): void => {
        setThemePresetState(value);
        setProjectColor(null);
        setProjectColorDark(null);
    };

    useEffect(() => {
        if (!selectedPreset) {
            return;
        }

        applyThemeCss(
            buildPreviewThemeCss(
                selectedPreset,
                projectColor,
                projectColorDark,
            ),
        );

        return () => {
            restoreThemeFromAppearance(projectAppearance);
        };
    }, [selectedPreset, projectColor, projectColorDark, projectAppearance]);

    return (
        <AppLayout {...layoutProps}>
            <SettingsLayout>
                <Head title={title} />

                <h1 className="sr-only">{title}</h1>

                <Heading
                    variant="small"
                    title={title}
                    description={t('settings.appearance.description')}
                />

                {selectedPreset ? (
                    <Form
                        {...AppearanceSettingsController.update.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-12"
                        noValidate
                    >
                        {({ processing, recentlySuccessful, errors }) => (
                            <AppearanceSettingsFields
                                appearance={appearance}
                                themePreset={themePreset}
                                projectColor={projectColor}
                                projectColorDark={projectColorDark}
                                defaultAppearance={defaultAppearance}
                                displayColor={displayColor}
                                displayColorDark={displayColorDark}
                                hasCustomColor={hasCustomColor}
                                showsContrastWarning={showsContrastWarning}
                                swatchLight={selectedPreset.swatchLight}
                                swatchDark={selectedPreset.swatchDark}
                                errors={errors}
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                onThemePresetChange={setThemePreset}
                                onProjectColorChange={setProjectColor}
                                onProjectColorDarkChange={setProjectColorDark}
                                onDefaultAppearanceChange={setDefaultAppearance}
                                onClearCustomColor={() => {
                                    setProjectColor(null);
                                    setProjectColorDark(null);
                                }}
                            />
                        )}
                    </Form>
                ) : null}
            </SettingsLayout>
        </AppLayout>
    );
}
