import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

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

/** Labelled Select controls for the app's stored reading preferences. */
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
                <Select
                    value={preferences.size}
                    onValueChange={(size) =>
                        onChange({
                            ...preferences,
                            size: size === 'larger' ? 'larger' : 'default',
                        })
                    }
                >
                    <SelectTrigger id={sizeId} className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="default">
                            {t('textPreferences.defaultSize')}
                        </SelectItem>
                        <SelectItem value="larger">
                            {t('textPreferences.larger')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </Field>
            <Field>
                <FieldLabel htmlFor={fontId}>
                    {t('textPreferences.font')}
                </FieldLabel>
                <Select
                    value={preferences.font}
                    onValueChange={(font) =>
                        onChange({
                            ...preferences,
                            font: font === 'verdana' ? 'verdana' : 'default',
                        })
                    }
                >
                    <SelectTrigger id={fontId} className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="default">
                            {t('textPreferences.defaultFont')}
                        </SelectItem>
                        <SelectItem value="verdana">
                            {t('textPreferences.verdana')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </Field>
        </FieldGroup>
    );
}
