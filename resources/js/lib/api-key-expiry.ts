import { dateFromWire } from '@/lib/date-picker';

export const DEFAULT_EXPIRY_DAYS = 90;
export const MAXIMUM_EXPIRY_DAYS = 365;

export type ApiKeyExpirySettings = {
    hasTime?: boolean;
    timeZone?: string;
    defaultDays?: number;
    maximumDays?: number;
};

/** Project an instant into the picker's locale-independent wall time. */
function expiryWallTimeFormatter(timeZone: string) {
    const format = new Intl.DateTimeFormat('en-GB', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    });

    return (instant: Date) => {
        const parts = Object.fromEntries(
            format
                .formatToParts(instant)
                .map(({ type, value }) => [type, value]),
        );

        return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
    };
}

/** Apply elapsed-day limits to instants before projecting them into the picker's wall time. */
export function apiKeyExpiryBounds(
    reference: Date,
    {
        hasTime = true,
        timeZone = 'UTC',
        defaultDays = DEFAULT_EXPIRY_DAYS,
        maximumDays = MAXIMUM_EXPIRY_DAYS,
    }: ApiKeyExpirySettings = {},
) {
    const formatWallTime = expiryWallTimeFormatter(timeZone);
    const wireValue = (instant: Date) =>
        hasTime
            ? formatWallTime(instant)
            : formatWallTime(instant).slice(0, 10);
    const expiresIn = (days: number) => {
        const instant = new Date(reference);
        instant.setUTCDate(instant.getUTCDate() + days);

        return wireValue(instant);
    };
    const nextMinute = new Date(reference);
    nextMinute.setUTCMinutes(nextMinute.getUTCMinutes() + 1);
    const tomorrow = dateFromWire(wireValue(reference).slice(0, 10));
    tomorrow?.setUTCDate(tomorrow.getUTCDate() + 1);

    return {
        initialValue: expiresIn(Math.min(defaultDays, maximumDays)),
        min: hasTime
            ? wireValue(nextMinute)
            : tomorrow?.toISOString().slice(0, 10),
        max: expiresIn(maximumDays),
    };
}
