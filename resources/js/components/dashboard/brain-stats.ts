import { kpiDeltaOf } from '@/components/charts/kpi-tile';
import type { KpiDelta } from '@/components/charts/kpi-tile';
import type { TimeSeriesRow } from '@/components/charts/time-series-chart';
import { formatDateTime, formatNumber } from '@/lib/format';

export const ACTIVITY_MEASURES = [
    'served',
    'context',
    'search',
    'read',
    'lessons',
] as const;

export type ActivityMeasure = (typeof ACTIVITY_MEASURES)[number];

export type BrainStatsScope = {
    period: number;
    product: string | null;
    products: { id: string; name: string }[];
};

export type UsageMetrics = {
    measured_since: string | null;
    context: { calls: number; previous: number | null; tasks: number };
    results: {
        governing: number;
        evidence: number;
        empty: number;
        share: number | null;
        previous_share: number | null;
    };
    series: { key: string; label: string | null }[];
    rows: Record<'context' | 'search' | 'read', TimeSeriesRow[]>;
    client_types: { key: string; calls: number }[] | null;
};

export type GapMetrics = {
    open: number;
    kinds: {
        kind: 'missing' | 'contradiction' | 'unclear' | 'outdated';
        open: number;
        found: number;
        dismissed: number;
        answered: number;
        fixed: number;
        decision_hours: number | null;
        fix_hours: number | null;
    }[];
};

export type ReviewMetrics = {
    open: number;
    kinds: {
        kind: 'change' | 'lesson';
        open: number;
        median_age_hours: number | null;
        oldest_age_hours: number | null;
        decided: number;
        rejected: number;
        rejection_rate: number | null;
        decision_hours: number | null;
    }[];
};

export type LessonMetrics = {
    activity: string;
    active: number;
    expired: number;
    suspended: number;
    mistake_deliveries: number;
    success_deliveries: number;
}[];

export type LessonRepeatErrors = {
    count: number;
    counted: number;
    tasks: number | null;
    rate: number | null;
    insufficient_data: boolean;
    is_available: boolean;
};

export type LessonRecalls = {
    deliveries: number;
    helped: number;
    applied: number;
    not_helped: {
        total: number;
        not_helped: number;
        repeated: number;
        new_mistake: number;
    };
    tasks_with_outcome: number;
    useful_tasks: number;
    useful_share: number | null;
    reported_share: number | null;
    insufficient_data: boolean;
};

export type LessonImpactWindow = {
    repeat_errors: LessonRepeatErrors;
    recalls: LessonRecalls;
    graduation: {
        ready_to_end: number;
        covered_by_rule: number;
        fixed_at_source: number;
        ended_within_days: number;
        eligible: number;
        ended_share: number | null;
        insufficient_data: boolean;
        median_days: number | null;
    };
};

export type LessonOutcomeReport = {
    id: string;
    recorded_on: string;
    outcome: string;
    reason: string | null;
    task_stable_key: string | null;
    task_title: string | null;
};

export type LessonOutcomeReports = {
    helped: LessonOutcomeReport[];
    applied: LessonOutcomeReport[];
    not_helped: LessonOutcomeReport[];
};

export type LessonImpactRow = {
    lesson_id: string;
    proposal_id: string;
    title: string;
    activity_type: string;
    outcome_kind: string;
    repeat_errors: LessonRepeatErrors;
    recalls: LessonRecalls;
    outcome_reports: LessonOutcomeReports;
};

/** Do lessons work: the lessons view of instituta_stats, for this period and the previous one. */
export type LessonImpact = {
    current: LessonImpactWindow;
    previous: LessonImpactWindow;
    lessons: LessonImpactRow[];
    next_cursor: string | null;
};

/** Counts by the position of their day; a position without a count is zero. */
export type DayCounts = Record<number, number>;

export type ActivityItem = {
    id: string;
    title: string;
    total: number;
    previous: number | null;
    counts: DayCounts;
    sections: { heading: string; total: number; counts: DayCounts }[];
};

export type ActivityMetrics = {
    measured_since: string | null;
    days: string[];
    first_measured: number;
    items_total: number;
    items_shown: number;
    areas_total: number;
    areas: {
        area: string;
        total: number;
        counts: DayCounts;
        items: ActivityItem[];
    }[];
    top_sections: {
        item_id: string;
        item: string;
        heading: string;
        area: string;
        total: number;
        last_used_on: string;
    }[];
};

export type UnusedItems = {
    measured_since: string | null;
    total: number;
    items: { id: string; title: string; area: string }[] | null;
};

/** The days are whole UTC days, so the reader's time zone must not move them. */
export function formatDay(day: string): string {
    return formatDateTime(`${day}T00:00:00Z`, {
        month: 'short',
        day: 'numeric',
        timeZone: 'UTC',
    });
}

export function formatDayRange(from: string, to: string): string {
    return from === to
        ? formatDay(from)
        : `${formatDay(from)} – ${formatDay(to)}`;
}

/** The change since the previous period, with the reader's decimal separator. */
export function countDeltaOf(
    value: number,
    previous: number | null,
    isIncreaseGood: boolean | null,
): KpiDelta | null {
    const delta = kpiDeltaOf(value, previous, isIncreaseGood);

    if (delta === null || !previous) {
        return delta;
    }

    return {
        ...delta,
        label: formatNumber((value - previous) / previous, {
            style: 'percent',
            signDisplay: 'exceptZero',
            maximumFractionDigits: 1,
        }),
    };
}

/** One value per day: null before measuring started, zero for a day without a hit. */
export function dayValues(
    dayCount: number,
    firstMeasured: number,
    counts: DayCounts,
): (number | null)[] {
    return Array.from({ length: dayCount }, (_, position) =>
        position < firstMeasured ? null : (counts[position] ?? 0),
    );
}
