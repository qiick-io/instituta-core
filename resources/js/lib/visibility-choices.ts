import type { TFunction } from 'i18next';
import type { ChoiceCardOption } from '@/components/choice-cards';

/** Visibility levels offered on sources, API keys and native stores. */
export const VISIBILITY_VALUES = [
    'public',
    'internal',
    'restricted',
] as const;

/**
 * Radio-card options for who can read content, with one-line meanings from locales.
 */
export function visibilityChoiceCards(t: TFunction): ChoiceCardOption[] {
    return VISIBILITY_VALUES.map((value) => ({
        value,
        label: t(`brain.sources.visibilities.${value}`),
        description: t(`brain.sources.visibilityMeanings.${value}`),
    }));
}

/** Compact (?) help that matches the per-option meanings and pick examples. */
export function visibilityFieldHelp(t: TFunction): {
    label: string;
    text: string;
} {
    return {
        label: t('brain.sources.visibilityHelp.label'),
        text: t('brain.sources.visibilityHelp.text'),
    };
}
