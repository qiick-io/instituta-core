import { BarChart3, Users } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { EntityBarChart } from '@/components/charts/entity-bar-chart';
import { SegmentedBar } from '@/components/charts/segmented-bar';
import { TimeSeriesChart } from '@/components/charts/time-series-chart';
import { formatDay } from '@/components/dashboard/brain-stats';
import type { UsageMetrics } from '@/components/dashboard/brain-stats';
import { StatsCard } from '@/components/dashboard/brain-stats-page';
import { formatNumber } from '@/lib/format';

/** Product names; the assistant, the API and the combined labels are translated. */
const CLIENT_NAMES: Record<string, string> = {
    claude: 'Claude',
    chatgpt: 'ChatGPT',
    codex: 'Codex',
    cursor: 'Cursor',
    copilot: 'Copilot',
    gemini: 'Gemini',
};

/** Whether the brain is used: calls over time, what context returned and which agents called. */
export function ValueUsage({ usage }: { usage: UsageMetrics | null }) {
    const { t } = useTranslation();

    if (usage === null) {
        return (
            <PageEmptyState
                compact
                icon={BarChart3}
                title={t('dashboard.value.limitedTitle')}
                description={t('dashboard.value.limitedDescription')}
            />
        );
    }

    const measuredSince =
        usage.measured_since === null
            ? ''
            : ` ${t('dashboard.stats.measuredSince', { date: formatDay(usage.measured_since) })}`;
    const clientNames: Record<string, string> = {
        ...CLIENT_NAMES,
        assistant: t('dashboard.value.clientAssistant'),
        api: t('dashboard.value.clientApi'),
        other: t('dashboard.value.clientOther'),
        small: t('dashboard.value.clientSmall'),
    };

    return (
        <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
            <TimeSeriesChart
                className="min-w-0 xl:col-span-8 xl:row-span-2"
                title={t('dashboard.value.usageTitle')}
                metricSwitchLabel={t('dashboard.value.usageMetric')}
                dateColumnHeader={t('dashboard.stats.date')}
                formatDate={formatDay}
                series={usage.series.map(({ key, label }) => ({
                    key,
                    label:
                        label ??
                        t(
                            key === 'none'
                                ? 'dashboard.value.noProduct'
                                : 'dashboard.value.otherProducts',
                        ),
                }))}
                metrics={(['context', 'search', 'read'] as const).map(
                    (operation) => ({
                        key: operation,
                        label: t(`dashboard.value.${operation}`),
                        formatValue: (value) => formatNumber(value),
                        rows: usage.rows[operation],
                    }),
                )}
                emptyState={
                    <PageEmptyState
                        compact
                        icon={BarChart3}
                        title={t('dashboard.stats.emptyTitle')}
                        description={t('dashboard.stats.emptyDescription')}
                    />
                }
            />
            <StatsCard
                className="xl:col-span-4"
                title={t('dashboard.value.resultsTitle')}
                help={t('dashboard.value.resultsHelp') + measuredSince}
            >
                <SegmentedBar
                    title={t('dashboard.value.resultsTitle')}
                    segments={[
                        {
                            tone: 'warn',
                            label: t('dashboard.value.empty'),
                            value: usage.results.empty,
                        },
                        {
                            tone: 'info',
                            label: t('dashboard.value.evidence'),
                            value: usage.results.evidence,
                        },
                        {
                            tone: 'pass',
                            label: t('dashboard.value.governing'),
                            value: usage.results.governing,
                        },
                    ]}
                />
            </StatsCard>
            <StatsCard
                className="xl:col-span-4"
                title={t('dashboard.value.clientsTitle')}
                help={t('dashboard.value.clientsHelp')}
            >
                {usage.client_types === null ? (
                    <PageEmptyState
                        compact
                        className="border-0"
                        icon={Users}
                        title={t('dashboard.value.clientsHiddenTitle')}
                        description={t(
                            'dashboard.value.clientsHiddenDescription',
                        )}
                    />
                ) : (
                    <EntityBarChart
                        title={t('dashboard.value.clientsTitle')}
                        valueLabel={t('dashboard.value.calls')}
                        entityColumnHeader={t('dashboard.value.clientType')}
                        entities={usage.client_types.map(({ key, calls }) => ({
                            label: clientNames[key] ?? key,
                            value: calls,
                        }))}
                    />
                )}
            </StatsCard>
        </section>
    );
}
