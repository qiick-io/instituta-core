import { Deferred, Link, router } from '@inertiajs/react';
import { Archive, Clock, Flame } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ActivityHeatmap } from '@/components/charts/activity-heatmap';
import {
    ACTIVITY_MEASURES,
    countDeltaOf,
    dayValues,
    formatDay,
    formatDayRange,
} from '@/components/dashboard/brain-stats';
import type {
    ActivityItem,
    ActivityMeasure,
    ActivityMetrics,
    BrainStatsScope,
    UnusedItems,
} from '@/components/dashboard/brain-stats';
import {
    BrainStatsPage,
    StatsCard,
    StatsFallback,
} from '@/components/dashboard/brain-stats-page';
import { BrainStatsTable } from '@/components/dashboard/brain-stats-table';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useAreaLabel } from '@/hooks/use-area-label';
import { formatNumber } from '@/lib/format';
import { activity as activityRoute } from '@/routes/dashboard';
import { show as explorerShow } from '@/routes/explorer';

const TOP_ITEMS = 10;
const DEFAULT_MEASURE: ActivityMeasure = 'served';

type ActivityProps =
    | ({
          hasPerimeter: true;
          measure: ActivityMeasure;
          activity?: ActivityMetrics;
          unused?: UnusedItems;
      } & BrainStatsScope)
    | { hasPerimeter: false };

/** Which parts of the brain are used: a heatmap that opens from areas to items and sections. */
export default function DashboardActivity(props: ActivityProps) {
    const { t } = useTranslation();
    const measure = props.hasPerimeter ? props.measure : DEFAULT_MEASURE;

    const changeMeasure = (next: string) =>
        router.get(
            window.location.pathname,
            {
                ...Object.fromEntries(
                    new URLSearchParams(window.location.search),
                ),
                measure: next,
            },
            { preserveScroll: true, preserveState: true, replace: true },
        );

    return (
        <BrainStatsPage
            view="activity"
            pageUrl={activityRoute.url()}
            scope={props.hasPerimeter ? props : null}
            query={{
                measure: measure === DEFAULT_MEASURE ? undefined : measure,
            }}
            filters={
                <Select value={measure} onValueChange={changeMeasure}>
                    <SelectTrigger
                        className="w-full sm:w-48"
                        aria-label={t('dashboard.brainActivity.measure')}
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {ACTIVITY_MEASURES.map((option) => (
                            <SelectItem key={option} value={option}>
                                {t(
                                    `dashboard.brainActivity.measures.${option}`,
                                )}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            }
        >
            <div className="flex flex-col gap-4">
                <Deferred data="activity" fallback={<StatsFallback />}>
                    {props.hasPerimeter && props.activity ? (
                        <UsedParts
                            // Opened rows belong to one measure, period and product.
                            key={`${measure}-${props.period}-${props.product}`}
                            activity={props.activity}
                            measure={measure}
                        />
                    ) : null}
                </Deferred>
                <Deferred data="unused" fallback={<StatsFallback />}>
                    {props.hasPerimeter && props.unused ? (
                        <UnusedParts unused={props.unused} />
                    ) : null}
                </Deferred>
            </div>
        </BrainStatsPage>
    );
}

function ItemLink({ id, title }: { id: string; title: string }) {
    return (
        <Link
            href={explorerShow.url(id)}
            title={title}
            className="font-medium hover:underline"
        >
            {title}
        </Link>
    );
}

function UsedParts({
    activity,
    measure,
}: {
    activity: ActivityMetrics;
    measure: ActivityMeasure;
}) {
    const { t } = useTranslation();
    const areaName = useAreaLabel();
    const title = t('dashboard.brainActivity.heatmapTitle');
    const measuredSince =
        activity.measured_since === null
            ? ''
            : t('dashboard.stats.measuredSince', {
                  date: formatDay(activity.measured_since),
              });

    if (activity.items_shown === 0) {
        return (
            <PageEmptyState
                compact
                icon={Flame}
                title={t('dashboard.stats.emptyTitle')}
                description={`${t('dashboard.stats.emptyDescription')} ${measuredSince}`.trim()}
            />
        );
    }

    const { days, first_measured: firstMeasured } = activity;
    const items = activity.areas
        .flatMap((area) =>
            area.items.map((item) => ({ ...item, area: area.area })),
        )
        .sort((left, right) => right.total - left.total)
        .slice(0, TOP_ITEMS);
    const itemsTitle = t('dashboard.brainActivity.itemsTitle');
    const sectionsTitle = t('dashboard.brainActivity.sectionsTitle');

    return (
        <>
            <StatsCard
                title={title}
                help={`${t('dashboard.brainActivity.help')} ${measuredSince}`}
                action={
                    <span className="text-xs text-muted-foreground">
                        {t('dashboard.brainActivity.showing', {
                            shown: formatNumber(activity.items_shown),
                            total: formatNumber(activity.items_total),
                        })}
                    </span>
                }
            >
                {activity.areas.length < activity.areas_total ? (
                    <p className="text-sm text-muted-foreground">
                        {t('common.showingCount', {
                            shown: formatNumber(activity.areas.length),
                            total: formatNumber(activity.areas_total),
                        })}
                    </p>
                ) : null}
                <ActivityHeatmap
                    title={`${title}: ${t(`dashboard.brainActivity.measures.${measure}`)}`}
                    days={days}
                    rowHeader={t('dashboard.stats.colArea')}
                    totalHeader={t('dashboard.brainActivity.total')}
                    formatPeriod={formatDayRange}
                    formatValue={(value) =>
                        t(`dashboard.brainActivity.units.${measure}`, {
                            count: value,
                            formatted: formatNumber(value),
                        })
                    }
                    labels={{
                        scale: t('dashboard.brainActivity.scale'),
                        notMeasured: t('dashboard.brainActivity.noData'),
                        hint: t('dashboard.brainActivity.hint'),
                        toggle: (name) =>
                            t('dashboard.brainActivity.toggle', { name }),
                    }}
                    rows={activity.areas
                        .filter((area) => area.total > 0)
                        .map((area) => ({
                            key: area.area,
                            label: areaName(area.area),
                            total: area.total,
                            values: dayValues(
                                days.length,
                                firstMeasured,
                                area.counts,
                            ),
                            children: area.items.map((item) =>
                                itemRow(item, days.length, firstMeasured),
                            ),
                        }))}
                />
            </StatsCard>
            <section className="grid grid-cols-1 gap-4 xl:grid-cols-2">
                <StatsCard title={itemsTitle}>
                    <BrainStatsTable
                        label={itemsTitle}
                        rows={items}
                        rowKey={(row) => row.id}
                        columns={[
                            {
                                label: t('dashboard.brainActivity.colItem'),
                                isText: true,
                                cell: (row) => (
                                    <ItemLink id={row.id} title={row.title} />
                                ),
                            },
                            {
                                label: t('dashboard.stats.colArea'),
                                isText: true,
                                cell: (row) => areaName(row.area),
                            },
                            {
                                label: t('dashboard.brainActivity.colPeriod'),
                                cell: (row) => formatNumber(row.total),
                            },
                            {
                                label: t('dashboard.brainActivity.colPrevious'),
                                cell: (row) =>
                                    row.previous === null
                                        ? '—'
                                        : formatNumber(row.previous),
                            },
                            {
                                label: t('dashboard.brainActivity.colChange'),
                                cell: (row) =>
                                    row.previous === 0
                                        ? t('dashboard.brainActivity.new')
                                        : (countDeltaOf(
                                              row.total,
                                              row.previous,
                                              null,
                                          )?.label ?? '—'),
                            },
                        ]}
                    />
                </StatsCard>
                <StatsCard title={sectionsTitle}>
                    {activity.top_sections.length === 0 ? (
                        <PageEmptyState
                            compact
                            className="border-0"
                            icon={Flame}
                            title={t('dashboard.stats.emptyTitle')}
                            description={t('dashboard.stats.emptyDescription')}
                        />
                    ) : (
                        <BrainStatsTable
                            label={sectionsTitle}
                            rows={activity.top_sections}
                            rowKey={(row) => `${row.item_id}-${row.heading}`}
                            columns={[
                                {
                                    label: t(
                                        'dashboard.brainActivity.colSection',
                                    ),
                                    isText: true,
                                    cell: (row) => (
                                        <>
                                            <ItemLink
                                                id={row.item_id}
                                                title={row.heading}
                                            />
                                            <span className="block truncate text-xs text-muted-foreground">
                                                {row.item}
                                            </span>
                                        </>
                                    ),
                                },
                                {
                                    label: t('dashboard.stats.colArea'),
                                    isText: true,
                                    cell: (row) => areaName(row.area),
                                },
                                {
                                    label: t(
                                        'dashboard.brainActivity.colPeriod',
                                    ),
                                    cell: (row) => formatNumber(row.total),
                                },
                                {
                                    label: t(
                                        'dashboard.brainActivity.colLastUsed',
                                    ),
                                    cell: (row) => formatDay(row.last_used_on),
                                },
                            ]}
                        />
                    )}
                </StatsCard>
            </section>
        </>
    );
}

function itemRow(item: ActivityItem, dayCount: number, firstMeasured: number) {
    return {
        key: item.id,
        label: item.title,
        href: explorerShow.url(item.id),
        total: item.total,
        values: dayValues(dayCount, firstMeasured, item.counts),
        children: item.sections.map((section, sectionIndex) => ({
            key: `${item.id}-${sectionIndex}`,
            label: section.heading,
            total: section.total,
            // Section history can restart under a new key, so days before its first hit are unknown.
            values: dayValues(
                dayCount,
                Math.min(...Object.keys(section.counts).map(Number)),
                section.counts,
            ),
        })),
    };
}

function UnusedParts({ unused }: { unused: UnusedItems }) {
    const { t } = useTranslation();
    const areaName = useAreaLabel();
    const title = t('dashboard.brainActivity.unusedTitle');

    return (
        <StatsCard
            title={title}
            help={t('dashboard.brainActivity.unusedHelp')}
            action={
                unused.items?.length ? (
                    <span className="text-xs text-muted-foreground">
                        {t('dashboard.brainActivity.unusedShowing', {
                            shown: formatNumber(unused.items.length),
                            total: formatNumber(unused.total),
                        })}
                    </span>
                ) : null
            }
        >
            {unused.items?.length ? (
                <BrainStatsTable
                    label={title}
                    rows={unused.items}
                    rowKey={(row) => row.id}
                    columns={[
                        {
                            label: t('dashboard.brainActivity.colItem'),
                            isText: true,
                            cell: (row) => (
                                <ItemLink id={row.id} title={row.title} />
                            ),
                        },
                        {
                            label: t('dashboard.stats.colArea'),
                            isText: true,
                            cell: (row) => areaName(row.area),
                        },
                    ]}
                />
            ) : (
                <PageEmptyState
                    compact
                    className="border-0"
                    icon={unused.items === null ? Clock : Archive}
                    title={t(
                        unused.items === null
                            ? 'dashboard.brainActivity.unusedWaitTitle'
                            : 'dashboard.brainActivity.unusedNoneTitle',
                    )}
                    description={
                        unused.items === null
                            ? `${t('dashboard.brainActivity.unusedWaitDescription')} ${
                                  unused.measured_since === null
                                      ? ''
                                      : t('dashboard.stats.measuredSince', {
                                            date: formatDay(
                                                unused.measured_since,
                                            ),
                                        })
                              }`.trim()
                            : t('dashboard.brainActivity.unusedNoneDescription')
                    }
                />
            )}
        </StatsCard>
    );
}
