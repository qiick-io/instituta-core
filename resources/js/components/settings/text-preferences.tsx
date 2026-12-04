import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field';
import {
    NativeSelect,
    NativeSelectOption,
} from '@/components/ui/native-select';

export type TextDisplayPreferences = {
    size: 'default' | 'larger';
    font: 'default' | 'verdana';
};

/** Applies text preferences at boot and after a settings change. */
export function applyTextPreferences(
    preferences: TextDisplayPreferences,
    root = typeof document === 'undefined'
        ? undefined
        : document.documentElement,
): void {
    root?.toggleAttribute('data-larger-text', preferences.size === 'larger');
    root?.toggleAttribute('data-verdana-font', preferences.font === 'verdana');
}

/** Labelled native controls for the app's stored reading preferences. */
export function TextPreferences({
    preferences,
    onChange,
}: {
    preferences: TextDisplayPreferences;
    onChange: (preferences: TextDisplayPreferences) => void;
}) {
    const { t } = useTranslation();
    const sizeId = useId();
    const fontId = useId();

    return (
        <FieldGroup>
            <Field>
                <FieldLabel htmlFor={sizeId}>
                    {t('textPreferences.size')}
                </FieldLabel>
                <NativeSelect
                    id={sizeId}
                    value={preferences.size}
                    onChange={(event) =>
                        onChange({
                            ...preferences,
                            size:
                                event.target.value === 'larger'
                                    ? 'larger'
                                    : 'default',
                        })
                    }
                >
                    <NativeSelectOption value="default">
                        {t('textPreferences.defaultSize')}
                    </NativeSelectOption>
                    <NativeSelectOption value="larger">
                        {t('textPreferences.larger')}
                    </NativeSelectOption>
                </NativeSelect>
            </Field>
            <Field>
                <FieldLabel htmlFor={fontId}>
                    {t('textPreferences.font')}
                </FieldLabel>
                <NativeSelect
                    id={fontId}
                    value={preferences.font}
                    onChange={(event) =>
                        onChange({
                            ...preferences,
                            font:
                                event.target.value === 'verdana'
                                    ? 'verdana'
                                    : 'default',
                        })
                    }
                >
                    <NativeSelectOption value="default">
                        {t('textPreferences.defaultFont')}
                    </NativeSelectOption>
                    <NativeSelectOption value="verdana">
                        {t('textPreferences.verdana')}
                    </NativeSelectOption>
                </NativeSelect>
            </Field>
        </FieldGroup>
    );
}
