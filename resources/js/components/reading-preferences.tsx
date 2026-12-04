import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import './open-dyslexic.css';

const textSizes = {
    standard: '100%',
    larger: '112.5%',
    largest: '125%',
} as const;

const readingFonts = {
    standard: '',
    openDyslexic: '"OpenDyslexic 3", system-ui, sans-serif',
} as const;

type TextSize = keyof typeof textSizes;
type ReadingFont = keyof typeof readingFonts;

const textSizeKey = 'qiick.text-size';
const readingFontKey = 'qiick.reading-font';

function isOption<Options extends Record<string, string>>(
    options: Options,
    value: unknown,
): value is keyof Options {
    return typeof value === 'string' && Object.hasOwn(options, value);
}

function getPreference<Options extends Record<'standard', string>>(
    storageKey: string,
    options: Options,
): keyof Options {
    if (typeof window !== 'undefined') {
        try {
            const value = window.localStorage.getItem(storageKey);

            if (isOption(options, value)) {
                return value;
            }
        } catch {
            // The setting can still apply for this visit when storage is unavailable.
        }
    }

    return 'standard';
}

function rememberPreference(storageKey: string, value: string): void {
    try {
        window.localStorage.setItem(storageKey, value);
    } catch {
        // The preference is already applied even when it cannot be saved.
    }
}

function applyTextSize(size: TextSize): void {
    document.documentElement.style.fontSize =
        size === 'standard' ? '' : textSizes[size];
}

function applyReadingFont(font: ReadingFont): void {
    document.documentElement.style.setProperty(
        '--font-sans',
        readingFonts[font],
    );
}

/** Applies the stored preferences on startup, including on pages outside Settings. */
export function initializeReadingPreferences(): void {
    if (typeof document !== 'undefined') {
        applyTextSize(getPreference(textSizeKey, textSizes));
        applyReadingFont(getPreference(readingFontKey, readingFonts));
    }
}

/** Personal type settings keep text zoom relative to the browser's base font size. */
export function ReadingPreferences() {
    const { t } = useTranslation();
    const textSizeId = useId();
    const readingFontId = useId();
    const [size, setSize] = useState(() =>
        getPreference(textSizeKey, textSizes),
    );
    const [font, setFont] = useState(() =>
        getPreference(readingFontKey, readingFonts),
    );

    return (
        <FieldGroup>
            <Field>
                <FieldLabel htmlFor={textSizeId}>
                    {t('a11y.textSize')}
                </FieldLabel>
                <Select
                    value={size}
                    onValueChange={(nextSize) => {
                        if (isOption(textSizes, nextSize)) {
                            setSize(nextSize);
                            applyTextSize(nextSize);
                            rememberPreference(textSizeKey, nextSize);
                        }
                    }}
                >
                    <SelectTrigger id={textSizeId}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="standard">
                            {t('a11y.textSizeStandard')}
                        </SelectItem>
                        <SelectItem value="larger">
                            {t('a11y.textSizeLarger')}
                        </SelectItem>
                        <SelectItem value="largest">
                            {t('a11y.textSizeLargest')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </Field>
            <Field>
                <FieldLabel htmlFor={readingFontId}>
                    {t('a11y.readingFont')}
                </FieldLabel>
                <Select
                    value={font}
                    onValueChange={(nextFont) => {
                        if (isOption(readingFonts, nextFont)) {
                            setFont(nextFont);
                            applyReadingFont(nextFont);
                            rememberPreference(readingFontKey, nextFont);
                        }
                    }}
                >
                    <SelectTrigger id={readingFontId}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="standard">
                            {t('a11y.readingFontStandard')}
                        </SelectItem>
                        <SelectItem value="openDyslexic">
                            {t('a11y.openDyslexic')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </Field>
        </FieldGroup>
    );
}
