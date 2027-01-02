import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import type { ReviewKind } from '@/hooks/use-review-views';
import type { FilterDefinition } from '@/lib/filter-bar';

export type LessonQueue = {
    available: number;
    total: number;
    filters: {
        product_id: string | null;
        activity_type: string | null;
        signal: string | null;
        max_age_days: number | null;
    };
    products: Record<string, string>;
    activities: string[];
    signals: string[];
};

export type QueueRank = {
    case_count: number;
    signals: string[];
    age_days: number;
    score: number;
};

/** Filters available on the open lesson queue, in the same scope as its rows. */
function lessonQueueDefinitions(
    queue: LessonQueue | null | undefined,
    t: TFunction,
): FilterDefinition[] {
    if (!queue) {
        return [];
    }

    const all = { value: 'all', label: t('brain.proposals.type.all') };
    const options = (values: string[], label: (value: string) => string) => [
        all,
        ...values.map((value) => ({ value, label: label(value) })),
    ];

    return [
        {
            key: 'product_id',
            label: t('brain.proposals.lesson.product'),
            type: 'select',
            defaultValue: 'all',
            options: options(
                Object.keys(queue.products),
                (id) => queue.products[id],
            ),
        },
        {
            key: 'activity_type',
            label: t('brain.proposals.lesson.activity'),
            type: 'select',
            defaultValue: 'all',
            options: options(queue.activities, (value) =>
                t(`brain.proposals.lesson.activities.${value}`),
            ),
        },
        {
            key: 'signal',
            label: t('brain.proposals.lesson.queueSignal'),
            type: 'select',
            defaultValue: 'all',
            options: options(queue.signals, (value) =>
                t(`brain.proposals.lesson.signals.${value}`),
            ),
        },
        {
            key: 'max_age_days',
            label: t('brain.proposals.lesson.queueAge'),
            type: 'select',
            defaultValue: 'all',
            options: options(['7', '30', '90'], (value) =>
                t('brain.proposals.lesson.queueWithinDays', {
                    days: Number(value),
                }),
            ),
        },
    ];
}

/** Review kind is set by the tabs. Each kind exposes the statuses and filters it supports. */
export function proposalFilterDefinitions(
    lessonQueue: LessonQueue | null | undefined,
    statusFilter: string,
    reviewKind: ReviewKind,
    isOwner: boolean,
    t: TFunction,
): FilterDefinition[] {
    const proposalStatuses = ['accepted', 'rejected'].map((status) => ({
        value: status,
        label: t(`brain.proposals.status.${status}`),
    }));
    const gapStatuses = ['converted', 'dismissed', 'answered', 'resolved'].map(
        (status) => ({
            value: status,
            label: t(`brain.gaps.status.${status}`),
        }),
    );

    return [
        {
            key: 'status',
            label: t('brain.proposals.colStatus'),
            type: 'select',
            defaultValue: 'open',
            options: [
                { value: 'open', label: t('brain.proposals.status.open') },
                ...(reviewKind === 'gap' ? [] : proposalStatuses),
                ...(reviewKind === 'gap' || (reviewKind === 'all' && isOwner)
                    ? gapStatuses
                    : []),
            ],
        },
        ...lessonQueueDefinitions(lessonQueue, t),
        ...(statusFilter === 'open' &&
        (reviewKind === 'all' || reviewKind === 'proposal')
            ? [
                  {
                      key: 'risk',
                      label: t('brain.proposals.risk.label'),
                      type: 'select' as const,
                      defaultValue: 'all',
                      options: ['all', 'high', 'medium', 'low'].map((risk) => ({
                          value: risk,
                          label: t(`brain.proposals.risk.${risk}`),
                      })),
                  },
              ]
            : []),
    ];
}

/** The visible factors that put this lesson in its place in the queue. */
export function LessonQueueRank({ rank }: { rank: QueueRank }) {
    const { t } = useTranslation();

    return (
        <p className="w-full text-xs font-normal whitespace-normal text-muted-foreground">
            {[
                t('brain.proposals.lesson.occurrences', {
                    count: rank.case_count,
                }),
                t('brain.proposals.lesson.queueDaysOpen', {
                    count: rank.age_days,
                }),
                ...rank.signals.map((signal) =>
                    t(`brain.proposals.lesson.signals.${signal}`),
                ),
            ].join(' · ')}
        </p>
    );
}
