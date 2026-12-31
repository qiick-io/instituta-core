/**
 * Shared display formatters (locale, dates, numbers, bytes, names and local timestamps).
 */
import i18n from 'i18next';
import { scalarToString } from '@/lib/scalar-to-string';

const FLEET_LANGUAGES = ['en', 'it', 'de'];

/**
 * Resolve the active app locale for Intl formatters (falls back to English).
 *
 * The app language only says `en`, `it` or `de`; the browser's preferred languages carry the
 * user's region. The first preferred tag with the same base wins, so an English interface in a
 * British browser writes 24/11/2026 instead of the US 11/24/2026. Date pickers use the same
 * locale, so a typed value, its format example and every displayed date agree.
 */
export function appLocale(
    language = i18n.language,
    preferredLanguages: readonly string[] = globalThis.navigator?.languages ??
        [],
): string {
    const baseLanguage =
        (language || 'en').split('-')[0]?.toLowerCase() ?? 'en';
    const fleetLanguage = FLEET_LANGUAGES.includes(baseLanguage)
        ? baseLanguage
        : 'en';
    const regionalLanguage = preferredLanguages.find(
        (preferredLanguage) =>
            preferredLanguage.split('-')[0]?.toLowerCase() === fleetLanguage,
    );

    return regionalLanguage ?? fleetLanguage;
}

/**
 * BCP 47 tag for Web Speech Recognition from the app UI locale.
 */
export function speechRecognitionLang(language = i18n.language): string {
    const locale = appLocale(language);

    // A regional tag from the browser (en-GB, it-CH) is already what recognition needs.
    if (locale.includes('-')) {
        return locale;
    }

    switch (locale) {
        case 'it':
            return 'it-IT';
        case 'de':
            return 'de-DE';
        default:
            return 'en-US';
    }
}

/** Account display preferences for the default date/time format. */
export type DateTimePreferences = Pick<
    Intl.DateTimeFormatOptions,
    'dateStyle' | 'timeStyle' | 'hourCycle'
>;

/** Ignore an unset or obsolete account zone so it cannot break rendering. */
export function resolveAccountTimeZone(
    timeZone?: string | null,
): string | undefined {
    if (!timeZone || /^[+-]/.test(timeZone)) {
        return undefined;
    }

    try {
        return new Intl.DateTimeFormat('en', { timeZone }).resolvedOptions()
            .timeZone;
    } catch (error) {
        if (!(error instanceof RangeError)) {
            throw error;
        }

        return undefined;
    }
}

const DEFAULT_DATE_TIME_FIELDS = {
    year: 'numeric',
    month: 'numeric',
    day: 'numeric',
    hour: 'numeric',
    minute: 'numeric',
    second: 'numeric',
} as const;

/**
 * Format an instant in the account's IANA zone (browser zone when unset).
 * Explicit fields/styles win over account defaults, so date-only callers stay date-only.
 */
export function formatDateTime(
    value: Date | string | number,
    options?: Intl.DateTimeFormatOptions,
    language = i18n.language,
    timeZone?: string | null,
    preferences?: DateTimePreferences,
): string {
    const date = value instanceof Date ? value : new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const hasExplicitFields = [
        ...Object.keys(DEFAULT_DATE_TIME_FIELDS),
        'weekday',
        'era',
        'dayPeriod',
        'fractionalSecondDigits',
        'dateStyle',
        'timeStyle',
    ].some(
        (field) =>
            options?.[field as keyof Intl.DateTimeFormatOptions] !== undefined,
    );
    const accountDefaults =
        preferences?.dateStyle || preferences?.timeStyle
            ? {
                  dateStyle: preferences.dateStyle ?? 'short',
                  timeStyle: preferences.timeStyle ?? 'medium',
              }
            : DEFAULT_DATE_TIME_FIELDS;

    return new Intl.DateTimeFormat(appLocale(language), {
        ...(hasExplicitFields ? {} : accountDefaults),
        hourCycle: preferences?.hourCycle,
        ...options,
        timeZone: options?.timeZone ?? resolveAccountTimeZone(timeZone),
    }).format(date);
}

/**
 * Formats a UTC calendar date (`YYYY-MM-DD`) for display without a time component.
 */
export function formatDate(
    value: string,
    options?: Pick<Intl.DateTimeFormatOptions, 'dateStyle' | 'weekday' | 'era'>,
    language = i18n.language,
): string {
    const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

    if (parts === null) {
        return formatDateTime(value, {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            ...options,
        });
    }

    const date = new Date(
        Date.UTC(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3])),
    );

    return new Intl.DateTimeFormat(appLocale(language), {
        timeZone: 'UTC',
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        ...options,
    }).format(date);
}

/**
 * Locale-aware number formatting using the active i18n language.
 */
export function formatNumber(
    value: number,
    options?: Intl.NumberFormatOptions,
    language = i18n.language,
): string {
    return new Intl.NumberFormat(appLocale(language), options).format(value);
}

/**
 * Joins a user's given and family name into a display name.
 *
 * @param firstName - Given name
 * @param lastName - Optional family name
 * @returns Trimmed full name (empty when both parts are blank)
 */
export function formatUserDisplayName(
    firstName: string,
    lastName?: string | null,
): string {
    return [firstName, lastName].filter(Boolean).join(' ').trim();
}

/**
 * Derives avatar initials from a display name: the first letter of the first
 * and last word ("Maria Grazia Rossi" → "MR"), the first two letters of a
 * single word. The app's only initials helper (users, groups, chat faces).
 *
 * @param name - Full display name
 * @returns Uppercase initials, or `'?'` when blank
 */
export function initialsFromName(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);

    if (parts.length === 0) {
        return '?';
    }

    if (parts.length === 1) {
        return parts[0]!.slice(0, 2).toUpperCase();
    }

    return `${parts[0]!.charAt(0)}${parts.at(-1)!.charAt(0)}`.toUpperCase();
}

type DatetimeLocalInput =
    | string
    | number
    | boolean
    | string[]
    | number[]
    | Array<Record<string, unknown>>
    | Record<string, unknown>
    | null
    | undefined;

/**
 * Converts an ISO/date value to the local datetime string used in stored field values.
 *
 * @param value - ISO string, date-only string, or other scalar
 * @param shouldIncludeSeconds - When true, include `:ss` (default false)
 * @returns Local datetime string, or empty when unset/invalid
 */
export function toDatetimeLocalValue(
    value: DatetimeLocalInput,
    shouldIncludeSeconds = false,
): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const stringValue = scalarToString(value);

    if (/^\d{4}-\d{2}-\d{2}T/.test(stringValue)) {
        return shouldIncludeSeconds
            ? stringValue.slice(0, 19)
            : stringValue.slice(0, 16);
    }

    if (/^\d{4}-\d{2}-\d{2}$/.test(stringValue)) {
        return `${stringValue}T00:00${shouldIncludeSeconds ? ':00' : ''}`;
    }

    const parsedDate = new Date(stringValue);

    if (Number.isNaN(parsedDate.getTime())) {
        return stringValue;
    }

    const pad = (part: number) => String(part).padStart(2, '0');

    const formatted = `${parsedDate.getFullYear()}-${pad(parsedDate.getMonth() + 1)}-${pad(parsedDate.getDate())}T${pad(parsedDate.getHours())}:${pad(parsedDate.getMinutes())}`;

    return shouldIncludeSeconds
        ? `${formatted}:${pad(parsedDate.getSeconds())}`
        : formatted;
}

/**
 * Formats a byte count using binary units (B through TB).
 *
 * @param bytes - Raw byte count; null/undefined yield `empty`
 * @param empty - Placeholder when bytes are null/undefined (default `'—'`)
 * @returns Human-readable size string
 */
export function formatBytes(
    bytes: number | null | undefined,
    empty = '—',
): string {
    if (bytes === null || bytes === undefined) {
        return empty;
    }

    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let unitIndex = 0;
    let value = bytes;

    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }

    const fractionDigits = unitIndex === 0 ? 0 : 1;
    const rounded = formatNumber(value, {
        useGrouping: false,
        minimumFractionDigits: fractionDigits,
        maximumFractionDigits: fractionDigits,
    });

    return `${rounded} ${units[unitIndex]}`;
}

/**
 * Formats a file-manager size; treats `0` and `null` as empty.
 *
 * @param bytes - File size in bytes, or null
 * @returns Human-readable size, or `'—'` when empty
 */
export function formatFileSize(bytes: number | null): string {
    if (bytes === null || bytes === 0) {
        return '—';
    }

    return formatBytes(bytes);
}

/**
 * Relative phrasing for dense feeds (notifications, activity). Pair with an absolute
 * `dateTime` attribute or tooltip from `formatDateTime`. Uses numeric units
 * (`"1 day ago"`, never `"yesterday"`) so calendar words cannot disagree with the
 * user's IANA zone.
 *
 * @param value - Instant as Date, ISO string or epoch milliseconds
 * @param language - Active UI language (defaults to i18n)
 * @param now - Reference instant for tests (defaults to Date.now())
 * @returns Relative string, or empty when the value is invalid
 */
export function formatRelativeTime(
    value: Date | string | number,
    language = i18n.language,
    now: number = Date.now(),
): string {
    const date = value instanceof Date ? value : new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const seconds = Math.round((date.getTime() - now) / 1000);
    const absoluteSeconds = Math.abs(seconds);
    const formatter = new Intl.RelativeTimeFormat(appLocale(language), {
        numeric: 'always',
    });

    if (absoluteSeconds < 60) {
        return formatter.format(seconds, 'second');
    }

    const minutes = Math.round(seconds / 60);

    if (Math.abs(minutes) < 60) {
        return formatter.format(minutes, 'minute');
    }

    const hours = Math.round(minutes / 60);

    if (Math.abs(hours) < 24) {
        return formatter.format(hours, 'hour');
    }

    const days = Math.round(hours / 24);

    if (Math.abs(days) < 30) {
        return formatter.format(days, 'day');
    }

    const months = Math.round(days / 30);

    if (Math.abs(months) < 12) {
        return formatter.format(months, 'month');
    }

    return formatter.format(Math.round(months / 12), 'year');
}

/** Whole major-unit decimal from the API (`12.50`, `-3`); rejects junk suffixes. */
const MONEY_AMOUNT_PATTERN = /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/;

/**
 * Parse a money amount without accepting `parseFloat` junk (`12.50xyz`).
 * Prefer `formatMoney` with a decimal string so cents stay exact past the
 * safe-integer range; this helper still returns a `number` when that is safe.
 *
 * @param amount - Major units as a decimal string or finite number
 * @returns The numeric amount, or null when invalid / unsafe for `Number`
 */
export function parseMoneyAmount(amount: string | number): number | null {
    if (typeof amount === 'number') {
        return Number.isFinite(amount) ? amount : null;
    }

    const trimmedAmount = amount.trim();

    if (!MONEY_AMOUNT_PATTERN.test(trimmedAmount)) {
        return null;
    }

    const absoluteWhole = trimmedAmount.replace(/^-/, '').split('.')[0] ?? '';

    if (absoluteWhole.length > 15) {
        return null;
    }

    const numericAmount = Number(trimmedAmount);

    if (!Number.isFinite(numericAmount)) {
        return null;
    }

    if (!trimmedAmount.includes('.') && !Number.isSafeInteger(numericAmount)) {
        return null;
    }

    return numericAmount;
}

/**
 * Round a major-unit decimal string to the currency's fraction digits with
 * half-up (away from zero), matching `Intl.NumberFormat` currency rounding,
 * without converting through `Number`.
 *
 * @returns Absolute whole and fraction digit strings after rounding
 */
function roundMoneyDecimalParts(
    absoluteAmount: string,
    fractionDigits: number,
): { wholePart: string; fractionPart: string } {
    const [wholePartRaw, fractionPartRaw = ''] = absoluteAmount.split('.');
    const wholePart = wholePartRaw.replace(/^0+(?=\d)/, '') || '0';
    const scale = BigInt(fractionDigits);
    const power = 10n ** scale;
    const paddedFraction = fractionPartRaw.padEnd(fractionDigits + 1, '0');
    const keptFraction = paddedFraction.slice(0, fractionDigits);
    const remainder = paddedFraction.slice(fractionDigits);
    let minorUnits =
        BigInt(wholePart) * power +
        BigInt(keptFraction === '' ? '0' : keptFraction);

    if (remainder !== '' && remainder[0]! >= '5') {
        minorUnits += 1n;
    }

    if (fractionDigits === 0) {
        return { wholePart: minorUnits.toString(), fractionPart: '' };
    }

    const roundedWhole = minorUnits / power;
    const roundedFraction = minorUnits % power;

    return {
        wholePart: roundedWhole.toString(),
        fractionPart: roundedFraction.toString().padStart(fractionDigits, '0'),
    };
}

/**
 * Format a validated major-unit decimal string as currency without `Number`
 * conversion, so amounts past `Number.MAX_SAFE_INTEGER` keep their cents while
 * still applying the currency's Intl rounding for extra fractional digits.
 */
function formatMoneyDecimalString(
    amount: string,
    currencyCode: string,
    locale: string,
): string {
    let formatter: Intl.NumberFormat;

    try {
        formatter = new Intl.NumberFormat(locale, {
            style: 'currency',
            currency: currencyCode,
        });
    } catch {
        return '';
    }

    const maximumFractionDigits =
        formatter.resolvedOptions().maximumFractionDigits ?? 2;
    const minimumFractionDigits =
        formatter.resolvedOptions().minimumFractionDigits ??
        maximumFractionDigits;
    const isNegative = amount.startsWith('-');
    const absoluteAmount = isNegative ? amount.slice(1) : amount;
    const { wholePart, fractionPart: roundedFraction } = roundMoneyDecimalParts(
        absoluteAmount,
        maximumFractionDigits,
    );
    const fractionPart = roundedFraction.padEnd(minimumFractionDigits, '0');

    let groupedWhole: string;

    try {
        groupedWhole = new Intl.NumberFormat(
            formatter.resolvedOptions().locale,
            {
                maximumFractionDigits: 0,
                useGrouping: true,
            },
        ).format(BigInt(wholePart));
    } catch {
        groupedWhole = wholePart;
    }

    const currencyParts = formatter.formatToParts(isNegative ? -1.1 : 1.1);
    const decimalSeparator =
        currencyParts.find((part) => part.type === 'decimal')?.value ?? '.';
    const formattedAmount =
        fractionPart.length > 0
            ? `${groupedWhole}${decimalSeparator}${fractionPart}`
            : groupedWhole;

    let result = '';
    let hasEmittedAmount = false;

    for (const part of currencyParts) {
        if (
            part.type === 'integer' ||
            part.type === 'group' ||
            part.type === 'decimal' ||
            part.type === 'fraction'
        ) {
            if (!hasEmittedAmount) {
                result += formattedAmount;
                hasEmittedAmount = true;
            }

            continue;
        }

        result += part.value;
    }

    return result;
}

/**
 * Money display from a major-unit decimal string or number and an ISO 4217 code.
 * Never hard-code currency symbols in copy; the server supplies the code.
 * Decimal strings keep exact cents (no `Number` conversion).
 *
 * @param amount - Major units (for example `"12.50"` or `12.5`)
 * @param currencyCode - ISO 4217 code from the server (`EUR`, `USD`, …)
 * @param language - Active UI language (defaults to i18n)
 * @returns Locale currency string, or empty when the amount is invalid
 */
export function formatMoney(
    amount: string | number,
    currencyCode: string,
    language = i18n.language,
): string {
    if (currencyCode.trim() === '') {
        return '';
    }

    const locale = appLocale(language);

    if (typeof amount === 'string') {
        const trimmedAmount = amount.trim();

        if (!MONEY_AMOUNT_PATTERN.test(trimmedAmount)) {
            return '';
        }

        return formatMoneyDecimalString(trimmedAmount, currencyCode, locale);
    }

    if (!Number.isFinite(amount)) {
        return '';
    }

    try {
        return new Intl.NumberFormat(locale, {
            style: 'currency',
            currency: currencyCode,
        }).format(amount);
    } catch {
        return '';
    }
}
