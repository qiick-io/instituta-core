/**
 * Shared date presets of list pages with a time-range control. Keeping this outside the
 * registry's filter-bar helper lets every page map the same bounds to `date_from` / `date_to`
 * without changing an installed upstream file.
 */
import type { FilterBarTimePreset } from '@/components/admin/filter-bar';
import type { TFunction } from 'i18next';

/** The presets offered by each time-range control. */
export type TimeRangePreset =
    | 'all'
    | 'today'
    | 'last7Days'
    | 'last30Days'
    | 'custom';

/** A local calendar day as the `YYYY-MM-DD` wire value the queries expect. */
export function toDateWireValue(date: Date): string {
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
}

/** Today minus whole days, so "last 7 days" keeps its lower bound stable within a day. */
export function daysAgoWireValue(days: number): string {
    const date = new Date();

    date.setDate(date.getDate() - days);

    return toDateWireValue(date);
}

/** The preset matching two bounds, or `custom` when neither preset fits. */
export function dateRangePreset(from: string, to: string): TimeRangePreset {
    const today = daysAgoWireValue(0);

    if (from === '' && to === '') {
        return 'all';
    }

    if (from === today && to === today) {
        return 'today';
    }

    if (from === daysAgoWireValue(6) && to === today) {
        return 'last7Days';
    }

    if (from === daysAgoWireValue(29) && to === today) {
        return 'last30Days';
    }

    return 'custom';
}

/** The translated presets shared by the activity and agent-call time ranges. */
export function activityTimeRangePresets(
    translate: TFunction,
): FilterBarTimePreset[] {
    return [
        { value: 'all', label: translate('activity.filters.allTime') },
        { value: 'today', label: translate('activity.filters.today') },
        {
            value: 'last7Days',
            label: translate('activity.filters.lastSevenDays'),
        },
        {
            value: 'last30Days',
            label: translate('activity.filters.lastThirtyDays'),
        },
    ];
}

/** The bounds of a preset, or `null` for "all" and "custom". */
export function presetDateRange(
    preset: string,
): { from: string; to: string } | null {
    if (preset === 'today') {
        const today = daysAgoWireValue(0);

        return { from: today, to: today };
    }

    if (preset === 'last7Days') {
        return { from: daysAgoWireValue(6), to: daysAgoWireValue(0) };
    }

    if (preset === 'last30Days') {
        return { from: daysAgoWireValue(29), to: daysAgoWireValue(0) };
    }

    return null;
}
