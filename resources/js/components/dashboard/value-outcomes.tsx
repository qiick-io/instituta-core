import { GraduationCap } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import type {
    GapMetrics,
    LessonMetrics,
    ReviewMetrics,
} from '@/components/dashboard/brain-stats';
import { StatsCard } from '@/components/dashboard/brain-stats-page';
import { BrainStatsTable } from '@/components/dashboard/brain-stats-table';
import { formatNumber } from '@/lib/format';

const HOURS_PER_DAY = 24;
const DAYS_FROM_HOURS = 48;

/** A median duration in hours, in days from two days on, or a dash without a sample. */
function useDuration() {
    const { t } = useTranslation();

    return (hours: number | null) => {
        if (hours === null) {
            return '—';
        }

        const isInDays = hours >= DAYS_FROM_HOURS;

        return t(isInDays ? 'dashboard.stats.days' : 'dashboard.stats.hours', {
            value: formatNumber(isInDays ? hours / HOURS_PER_DAY : hours, {
                maximumFractionDigits: 1,
            }),
        });
    };
}

/** Open gaps and how fast they close, by kind. Owners only. */
export function ValueGaps({ gaps }: { gaps: GapMetrics }) {
    const { t } = useTranslation();
    const formatDuration = useDuration();
    const title = t('dashboard.value.gapsTitle');

    return (
        <StatsCard title={title} help={t('dashboard.value.gapsHelp')}>
            <BrainStatsTable
                label={title}
                rows={gaps.kinds}
                rowKey={(row) => row.kind}
                columns={[
                    {
                        label: t('dashboard.value.colKind'),
                        isText: true,
                        cell: (row) => t(`brain.gaps.kind.${row.kind}`),
                    },
                    {
                        label: t('dashboard.value.colOpen'),
                        cell: (row) => formatNumber(row.open),
                    },
                    {
                        label: t('dashboard.value.colFound'),
                        cell: (row) => formatNumber(row.found),
                    },
                    {
                        label: t('dashboard.value.colDismissed'),
                        cell: (row) => formatNumber(row.dismissed),
                    },
                    {
                        label: t('brain.gaps.status.answered'),
                        cell: (row) => formatNumber(row.answered),
                    },
                    {
                        label: t('dashboard.value.colFixed'),
                        cell: (row) => formatNumber(row.fixed),
                    },
                    {
                        label: t('dashboard.value.colDecisionTime'),
                        cell: (row) => formatDuration(row.decision_hours),
                    },
                    {
                        label: t('dashboard.value.colFixTime'),
                        cell: (row) => formatDuration(row.fix_hours),
                    },
                ]}
            />
        </StatsCard>
    );
}

/** Active lessons, how they ended and how often they were delivered, by activity. */
export function ValueLessons({ lessons }: { lessons: LessonMetrics }) {
    const { t } = useTranslation();
    const title = t('dashboard.value.lessonsTitle');
    const count = (key: Exclude<keyof LessonMetrics[number], 'activity'>) => ({
        cell: (row: LessonMetrics[number]) => formatNumber(row[key]),
    });

    return (
        <StatsCard title={title} help={t('dashboard.value.lessonsHelp')}>
            {lessons.length === 0 ? (
                <PageEmptyState
                    compact
                    className="border-0"
                    icon={GraduationCap}
                    title={t('dashboard.value.lessonsEmptyTitle')}
                    description={t('dashboard.value.lessonsEmptyDescription')}
                />
            ) : (
                <BrainStatsTable
                    label={title}
                    rows={lessons}
                    rowKey={(row) => row.activity}
                    columns={[
                        {
                            label: t('dashboard.value.colActivity'),
                            isText: true,
                            cell: (row) =>
                                t(
                                    `brain.proposals.lesson.activities.${row.activity}`,
                                    { defaultValue: row.activity },
                                ),
                        },
                        {
                            label: t('dashboard.value.colActive'),
                            ...count('active'),
                        },
                        {
                            label: t('dashboard.value.colExpired'),
                            ...count('expired'),
                        },
                        {
                            label: t('dashboard.value.colSuspended'),
                            ...count('suspended'),
                        },
                        {
                            label: t('dashboard.value.colMistakeDeliveries'),
                            ...count('mistake_deliveries'),
                        },
                        {
                            label: t('dashboard.value.colSuccessDeliveries'),
                            ...count('success_deliveries'),
                        },
                    ]}
                />
            )}
        </StatsCard>
    );
}

/** What review costs: the queue, its age and the rejection rate. Owners only. */
export function ValueReviews({ reviews }: { reviews: ReviewMetrics }) {
    const { t } = useTranslation();
    const formatDuration = useDuration();
    const title = t('dashboard.value.reviewsTitle');

    return (
        <StatsCard title={title} help={t('dashboard.value.reviewsHelp')}>
            <BrainStatsTable
                label={title}
                rows={reviews.kinds}
                rowKey={(row) => row.kind}
                columns={[
                    {
                        label: t('dashboard.value.colKind'),
                        isText: true,
                        cell: (row) =>
                            t(
                                row.kind === 'lesson'
                                    ? 'dashboard.value.kindLesson'
                                    : 'dashboard.value.kindChange',
                            ),
                    },
                    {
                        label: t('dashboard.value.colOpen'),
                        cell: (row) => formatNumber(row.open),
                    },
                    {
                        label: t('dashboard.value.colMedianAge'),
                        cell: (row) => formatDuration(row.median_age_hours),
                    },
                    {
                        label: t('dashboard.value.colOldest'),
                        cell: (row) => formatDuration(row.oldest_age_hours),
                    },
                    {
                        label: t('dashboard.value.colDecided'),
                        cell: (row) => formatNumber(row.decided),
                    },
                    {
                        label: t('dashboard.value.colRejected'),
                        cell: (row) => formatNumber(row.rejected),
                    },
                    {
                        label: t('dashboard.value.colRejectionRate'),
                        cell: (row) =>
                            row.rejection_rate === null
                                ? t('dashboard.stats.insufficient')
                                : formatNumber(row.rejection_rate / 100, {
                                      style: 'percent',
                                      maximumFractionDigits: 1,
                                  }),
                    },
                    {
                        label: t('dashboard.value.colDecisionTime'),
                        cell: (row) => formatDuration(row.decision_hours),
                    },
                ]}
            />
        </StatsCard>
    );
}
