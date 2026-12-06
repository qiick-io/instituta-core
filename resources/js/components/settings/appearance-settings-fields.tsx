import { useTranslation } from 'react-i18next';
import { BrandColorField } from '@/components/settings/brand-color-field';
import { BrandingFileField } from '@/components/settings/branding-file-field';
import { ThemePresetField } from '@/components/settings/theme-preset-field';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import Heading from '@/components/heading';
import type {
    AppearanceSettings,
    DefaultAppearance,
    ThemePresetSlug,
} from '@/types';

type FormErrors = Record<string, string | undefined>;

type AppearanceSettingsFieldsProps = {
    appearance: AppearanceSettings;
    themePreset: ThemePresetSlug;
    projectColor: string | null;
    projectColorDark: string | null;
    defaultAppearance: DefaultAppearance;
    displayColor: string;
    displayColorDark: string;
    hasCustomColor: boolean;
    showsContrastWarning: boolean;
    swatchLight: string;
    swatchDark: string;
    errors: FormErrors;
    processing: boolean;
    recentlySuccessful: boolean;
    onThemePresetChange: (value: ThemePresetSlug) => void;
    onProjectColorChange: (value: string | null) => void;
    onProjectColorDarkChange: (value: string | null) => void;
    onDefaultAppearanceChange: (value: DefaultAppearance) => void;
    onClearCustomColor: () => void;
};

const BRANDING_FILES = [
    [
        'project_logo',
        'settings.appearance.projectLogo',
        'image/png,image/jpeg,image/webp,image/svg+xml',
        'logoUrl',
    ],
    [
        'project_logo_dark',
        'settings.appearance.projectLogoDark',
        'image/png,image/jpeg,image/webp,image/svg+xml',
        'logoDarkUrl',
    ],
    [
        'public_favicon',
        'settings.appearance.publicFavicon',
        'image/x-icon,image/vnd.microsoft.icon,image/png,image/svg+xml,.ico',
        'faviconUrl',
    ],
] as const;

/**
 * Theme, brand colour, logo and default-scheme fields for Instance → Appearance.
 */
export function AppearanceSettingsFields({
    appearance,
    themePreset,
    projectColor,
    projectColorDark,
    defaultAppearance,
    displayColor,
    displayColorDark,
    hasCustomColor,
    showsContrastWarning,
    swatchLight,
    swatchDark,
    errors,
    processing,
    recentlySuccessful,
    onThemePresetChange,
    onProjectColorChange,
    onProjectColorDarkChange,
    onDefaultAppearanceChange,
    onClearCustomColor,
}: AppearanceSettingsFieldsProps) {
    const { t } = useTranslation();

    return (
        <>
            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('settings.appearance.themePresetTitle')}
                    description={t(
                        'settings.appearance.themePresetDescription',
                    )}
                />

                <ThemePresetField
                    catalog={appearance.theme_presets}
                    value={themePreset}
                    onChange={onThemePresetChange}
                    error={errors.theme_preset}
                />
            </div>

            <Separator />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('settings.appearance.brandingTitle')}
                    description={t('settings.appearance.brandingDescription')}
                />

                <FieldGroup className="gap-6">
                    <div className="space-y-2">
                        <p className="text-sm font-medium">
                            {t('settings.appearance.customColorTitle')}
                        </p>
                        <FieldDescription>
                            {t('settings.appearance.customColorDescription')}
                        </FieldDescription>
                    </div>

                    <BrandColorField
                        name="project_color"
                        label={t('settings.appearance.projectColor')}
                        pickerLabel={t(
                            'settings.appearance.projectColorPicker',
                        )}
                        value={projectColor}
                        swatch={displayColor}
                        fallback={swatchLight}
                        error={errors.project_color}
                        onChange={onProjectColorChange}
                    />
                    <BrandColorField
                        name="project_color_dark"
                        label={t('settings.appearance.projectColorDark')}
                        pickerLabel={t(
                            'settings.appearance.projectColorDarkPicker',
                        )}
                        value={projectColorDark}
                        swatch={displayColorDark}
                        fallback={swatchDark}
                        error={errors.project_color_dark}
                        onChange={onProjectColorDarkChange}
                    />

                    {hasCustomColor ? (
                        <Button
                            type="button"
                            variant="ghost"
                            className="w-fit"
                            onClick={onClearCustomColor}
                        >
                            {t('settings.appearance.clearCustomColor')}
                        </Button>
                    ) : null}

                    {showsContrastWarning ? (
                        <p
                            id="brand-contrast-warning"
                            role="status"
                            className="text-sm text-warning"
                        >
                            {t('settings.appearance.brandContrastWarning')}
                        </p>
                    ) : null}

                    {BRANDING_FILES.map(([field, labelKey, accept, urlKey]) => {
                        const savedUrl = appearance.branding?.[urlKey] ?? null;

                        return (
                            <BrandingFileField
                                key={`${field}-${savedUrl ?? 'none'}`}
                                name={field}
                                label={t(labelKey)}
                                accept={accept}
                                savedUrl={savedUrl}
                                error={errors[field]}
                            />
                        );
                    })}
                </FieldGroup>
            </div>

            <Separator />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('settings.appearance.defaultThemeTitle')}
                    description={t(
                        'settings.appearance.defaultThemeDescription',
                    )}
                />

                <FieldGroup>
                    <Field
                        data-invalid={
                            errors.default_appearance ? true : undefined
                        }
                    >
                        <FieldLabel htmlFor="default_appearance">
                            {t('settings.appearance.defaultAppearance')}
                        </FieldLabel>
                        <input
                            type="hidden"
                            name="default_appearance"
                            value={defaultAppearance}
                        />
                        <Select
                            value={defaultAppearance}
                            onValueChange={(value) => {
                                if (
                                    value === 'system' ||
                                    value === 'light' ||
                                    value === 'dark'
                                ) {
                                    onDefaultAppearanceChange(value);
                                }
                            }}
                        >
                            <SelectTrigger
                                id="default_appearance"
                                className="w-full"
                                aria-invalid={
                                    errors.default_appearance ? true : undefined
                                }
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="system">
                                    {t('settings.appearance.system')}
                                </SelectItem>
                                <SelectItem value="light">
                                    {t('settings.appearance.light')}
                                </SelectItem>
                                <SelectItem value="dark">
                                    {t('settings.appearance.dark')}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <FieldError id="default-appearance-error">
                            {errors.default_appearance}
                        </FieldError>
                    </Field>
                </FieldGroup>
            </div>

            <SettingsFormActions
                processing={processing}
                recentlySuccessful={recentlySuccessful}
                data-test="appearance-save"
            />
        </>
    );
}
