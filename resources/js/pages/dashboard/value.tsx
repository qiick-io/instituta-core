import { Deferred } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { KpiTile, kpiDeltaOf } from '@/components/charts/kpi-tile';
import { countDeltaOf } from '@/components/dashboard/brain-stats';
import type {
    BrainStatsScope,
    GapMetrics,
    LessonImpact,
    LessonMetrics,
    ReviewMetrics,
    UsageMetrics,
} from '@/components/dashboard/brain-stats';
import {
    BrainStatsPage,
    StatsFallback,
} from '@/components/dashboard/brain-stats-page';
import {
    type AgentResponses,
    ValueAgentResponses,
} from '@/components/dashboard/value-agent-responses';
import { ValueLessonImpact } from '@/components/dashboard/value-lesson-impact';
import {
    ValueGaps,
    ValueLessons,
    ValueReviews,
} from '@/components/dashboard/value-outcomes';
import { ValueUsage } from '@/components/dashboard/value-usage';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';
import { value as valueRoute } from '@/routes/dashboard';
import gapRoutes from '@/routes/review/gaps';
import proposalRoutes from '@/routes/review/proposals';

type ValueMetrics = {
    usage: UsageMetrics | null;
    agentResponses: AgentResponses | null;
    gaps: GapMetrics | null;
    reviews: ReviewMetrics | null;
    lessons: LessonMetrics;
    lessonImpact: LessonImpact;
};

type ValueProps =
    | ({ hasPerimeter: true } & BrainStatsScope & Partial<ValueMetrics>)
    | { hasPerimeter: false };

/** Is the brain used, does it answer, do lessons help and what does review cost? Measured data only. */
export default function DashboardValue(props: ValueProps) {
    return (
        <BrainStatsPage
            view="value"
            pageUrl={valueRoute.url()}
            scope={props.hasPerimeter ? props : null}
        >
            {props.hasPerimeter ? (
                <div className="flex flex-col gap-4">
                    <Deferred
                        data={[
                            'usage',
                            'gaps',
                            'reviews',
                            'lessons',
                            'lessonImpact',
                        ]}
                        fallback={<StatsFallback tileCount={4} />}
                    >
                        <KeyNumbers
                            usage={props.usage ?? null}
                            gaps={props.gaps ?? null}
                            reviews={props.reviews ?? null}
                        />
                        {props.lessonImpact ? (
                            <ValueLessonImpact impact={props.lessonImpact} />
                        ) : null}
                        <ValueUsage usage={props.usage ?? null} />
                        {props.gaps ? <ValueGaps gaps={props.gaps} /> : null}
                        <ValueLessons lessons={props.lessons ?? []} />
                        {props.reviews ? (
                            <ValueReviews reviews={props.reviews} />
                        ) : null}
                    </Deferred>
                    <Deferred
                        data="agentResponses"
                        fallback={<StatsFallback tileCount={1} />}
                    >
                        <ValueAgentResponses
                            responses={props.agentResponses ?? null}
                        />
                    </Deferred>
                </div>
            ) : null}
        </BrainStatsPage>
    );
}

/** A tile without a number yet says so in words, never as zero. */
function MissingValue({ children }: { children: string }) {
    return <span className="text-base text-muted-foreground">{children}</span>;
}

function KeyNumbers({
    usage,
    gaps,
    reviews,
}: Pick<ValueMetrics, 'usage' | 'gaps' | 'reviews'>) {
    const { t } = useTranslation();
    const isOwner = gaps !== null && reviews !== null;
    const results = usage?.results;
    const share = results?.share ?? null;
    const shareDelta =
        share === null
            ? null
            : kpiDeltaOf(share, results?.previous_share ?? null, true);

    return (
        <section
            className={cn(
                'grid grid-cols-1 gap-4 sm:grid-cols-2',
                isOwner ? 'xl:grid-cols-4' : 'xl:grid-cols-2',
            )}
        >
            <KpiTile
                label={t('dashboard.value.governingShare')}
                value={
                    share === null ? (
                        <MissingValue>
                            {t('dashboard.stats.insufficient')}
                        </MissingValue>
                    ) : (
                        formatNumber(share / 100, {
                            style: 'percent',
                            maximumFractionDigits: 1,
                        })
                    )
                }
                delta={
                    shareDelta && {
                        ...shareDelta,
                        // A change between two rates is in points, not in percent of a percent.
                        label: t('dashboard.stats.points', {
                            value: formatNumber(
                                share! - results!.previous_share!,
                                {
                                    signDisplay: 'exceptZero',
                                    maximumFractionDigits: 1,
                                },
                            ),
                        }),
                    }
                }
                secondary={
                    results
                        ? t('dashboard.value.governingCounts', {
                              governing: formatNumber(results.governing),
                              total: formatNumber(
                                  results.governing +
                                      results.evidence +
                                      results.empty,
                              ),
                              tasks: formatNumber(usage.context.tasks),
                          })
                        : undefined
                }
            />
            <KpiTile
                label={t('dashboard.value.contextCalls')}
                value={
                    usage?.measured_since ? (
                        formatNumber(usage.context.calls)
                    ) : (
                        <MissingValue>
                            {t(
                                usage === null
                                    ? 'dashboard.value.limitedTitle'
                                    : 'dashboard.stats.notMeasured',
                            )}
                        </MissingValue>
                    )
                }
                delta={
                    usage &&
                    countDeltaOf(
                        usage.context.calls,
                        usage.context.previous,
                        null,
                    )
                }
                secondary={
                    usage?.context.previous == null
                        ? undefined
                        : t('dashboard.stats.previousPeriod')
                }
            />
            {isOwner ? (
                <>
                    <KpiTile
                        label={t('dashboard.value.openGaps')}
                        value={formatNumber(gaps.open)}
                        href={gapRoutes.index.url({
                            query: { status: 'open' },
                        })}
                    />
                    <KpiTile
                        label={t('dashboard.value.openReviews')}
                        value={formatNumber(reviews.open)}
                        href={proposalRoutes.index.url({
                            query: { status: 'open' },
                        })}
                    />
                </>
            ) : null}
        </section>
    );
}
