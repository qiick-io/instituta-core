import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { KpiTile, kpiDeltaOf } from '@/components/charts/kpi-tile';
import type { KpiDelta } from '@/components/charts/kpi-tile';
import type { LessonImpact } from '@/components/dashboard/brain-stats';
import { StatsCard } from '@/components/dashboard/brain-stats-page';
import { BrainStatsTable } from '@/components/dashboard/brain-stats-table';
import { formatNumber } from '@/lib/format';

const LESSON_ID_LENGTH = 8;

function percent(value: number) {
    return formatNumber(value / 100, {
        style: 'percent',
        maximumFractionDigits: 1,
    });
}

/** A change between two rates is in points, not in percent of a percent. */
function pointsDelta(
    t: TFunction,
    value: number | null,
    previous: number | null,
    isIncreaseGood: boolean,
): KpiDelta | null {
    if (value === null || previous === null) {
        return null;
    }

    const delta = kpiDeltaOf(value, previous, isIncreaseGood);

    return (
        delta && {
            ...delta,
            label: t('dashboard.stats.points', {
                value: formatNumber(value - previous, {
                    signDisplay: 'exceptZero',
                    maximumFractionDigits: 1,
                }),
            }),
        }
    );
}

/** Do lessons work? Repeat errors after approval, useful recalls and graduation, with the previous period. */
export function ValueLessonImpact({ impact }: { impact: LessonImpact }) {
    const { t } = useTranslation();
    const { current, previous } = impact;
    const insufficient = (
        <span className="text-base text-muted-foreground">
            {t('dashboard.stats.insufficient')}
        </span>
    );
    const title = t('dashboard.value.impactTitle');

    return (
        <section className="flex flex-col gap-4" aria-label={title}>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <KpiTile
                    label={t('dashboard.value.repeatErrors')}
                    value={
                        !current.repeat_errors.is_available ? (
                            <span className="text-base text-muted-foreground">
                                {t('dashboard.value.limitedTitle')}
                            </span>
                        ) : current.repeat_errors.rate === null ? (
                            insufficient
                        ) : (
                            t('dashboard.value.perHundredTasks', {
                                value: formatNumber(
                                    current.repeat_errors.rate,
                                    { maximumFractionDigits: 2 },
                                ),
                            })
                        )
                    }
                    delta={pointsDelta(
                        t,
                        current.repeat_errors.rate,
                        previous.repeat_errors.rate,
                        false,
                    )}
                    secondary={
                        current.repeat_errors.tasks === null
                            ? undefined
                            : t('dashboard.value.repeatErrorsCounts', {
                                  repeats: formatNumber(
                                      current.repeat_errors.count,
                                  ),
                                  tasks: formatNumber(
                                      current.repeat_errors.tasks,
                                  ),
                                  previous: formatNumber(
                                      previous.repeat_errors.count,
                                  ),
                              })
                    }
                />
                <KpiTile
                    label={t('dashboard.value.usefulRecalls')}
                    value={
                        current.recalls.useful_share === null
                            ? insufficient
                            : percent(current.recalls.useful_share)
                    }
                    delta={pointsDelta(
                        t,
                        current.recalls.useful_share,
                        previous.recalls.useful_share,
                        true,
                    )}
                    secondary={t('dashboard.value.usefulRecallsCounts', {
                        useful: formatNumber(current.recalls.useful_tasks),
                        tasks: formatNumber(current.recalls.tasks_with_outcome),
                        deliveries: formatNumber(current.recalls.deliveries),
                    })}
                />
                <KpiTile
                    label={t('dashboard.value.graduation')}
                    value={
                        current.graduation.ended_share === null
                            ? insufficient
                            : percent(current.graduation.ended_share)
                    }
                    delta={pointsDelta(
                        t,
                        current.graduation.ended_share,
                        previous.graduation.ended_share,
                        true,
                    )}
                    secondary={t('dashboard.value.graduationCounts', {
                        ended: formatNumber(
                            current.graduation.ended_within_days,
                        ),
                        eligible: formatNumber(current.graduation.eligible),
                        rules: formatNumber(current.graduation.covered_by_rule),
                        fixes: formatNumber(current.graduation.fixed_at_source),
                    })}
                />
            </div>
            {impact.lessons.length > 0 ? (
                <StatsCard title={title} help={t('dashboard.value.impactHelp')}>
                    <BrainStatsTable
                        label={title}
                        rows={impact.lessons}
                        rowKey={(row) => row.lesson_id}
                        columns={[
                            {
                                label: t('dashboard.value.colLesson'),
                                isText: true,
                                cell: (row) => (
                                    <span
                                        className="font-mono"
                                        title={row.lesson_id}
                                    >
                                        {row.lesson_id.slice(-LESSON_ID_LENGTH)}
                                    </span>
                                ),
                            },
                            {
                                label: t('dashboard.value.colActivity'),
                                isText: true,
                                cell: (row) =>
                                    t(
                                        `brain.proposals.lesson.activities.${row.activity_type}`,
                                        { defaultValue: row.activity_type },
                                    ),
                            },
                            {
                                label: t('dashboard.value.colRepeats'),
                                cell: (row) =>
                                    formatNumber(row.repeat_errors.count),
                            },
                            {
                                label: t('dashboard.value.colRepeatRate'),
                                cell: (row) =>
                                    !row.repeat_errors.is_available
                                        ? '—'
                                        : row.repeat_errors.rate === null
                                          ? t('dashboard.stats.insufficient')
                                          : formatNumber(
                                                row.repeat_errors.rate,
                                                {
                                                    maximumFractionDigits: 2,
                                                },
                                            ),
                            },
                            {
                                label: t('dashboard.value.colDeliveries'),
                                cell: (row) =>
                                    formatNumber(row.recalls.deliveries),
                            },
                            {
                                label: t('dashboard.value.colHelped'),
                                cell: (row) => formatNumber(row.recalls.helped),
                            },
                            {
                                label: t('dashboard.value.colApplied'),
                                cell: (row) =>
                                    formatNumber(row.recalls.applied),
                            },
                            {
                                label: t('dashboard.value.colNotHelped'),
                                cell: (row) =>
                                    formatNumber(row.recalls.not_helped.total),
                            },
                        ]}
                    />
                </StatsCard>
            ) : null}
        </section>
    );
}
