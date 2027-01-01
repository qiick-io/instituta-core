import { Link } from '@inertiajs/react';
import { Activity, Database, FolderOpen, Inbox } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { FirstSourceEmptyState } from '@/components/brain/add-source';
import { KpiTile } from '@/components/charts/kpi-tile';
import { CardTableScroll } from '@/components/layout/card-table-scroll';
import { BrainHealthIssuesTable } from '@/components/dashboard/brain-health-issues-table';
import { ManageAreasDialog } from '@/components/dashboard/manage-areas-dialog';
import type {
    DashboardActivityEvent,
    DashboardOverviewMetrics,
} from '@/components/dashboard/dashboard-types';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { activityEventLabel } from '@/lib/activity-event-label';
import { formatNumber } from '@/lib/format';
import { formatRelativeTime } from '@/lib/relative-time';
import { cn } from '@/lib/utils';
import activityRoutes from '@/routes/activity';
import { index as apiKeysIndex } from '@/routes/api-keys';
import explorerRoutes from '@/routes/explorer';
import { index as repositoriesIndex } from '@/routes/repositories';
import proposalRoutes from '@/routes/review/proposals';

/**
 * The dashboard overview: four linked key numbers, then content per area and sources, then open
 * proposals and the latest activity. Layout copied from externa-core's overview panel
 * (app-ui `docs/dashboard.md`): flat cards in a 12-column grid, tables capped at `max-h-64`.
 */
export function DashboardOverviewPanel({
    contentStats,
    areaCounts,
    manageableAreas,
    sources,
    sourcesTotal,
    proposals,
    apiKeys,
    latestActivity,
    health,
    addSourceAction,
}: DashboardOverviewMetrics & { addSourceAction: ReactNode }) {
    const { t, i18n } = useTranslation();
    const syncedSourcesCount = sources.filter(
        (source) => source.sync_status === 'ok',
    ).length;
    const relativeTime = (isoDate: string | null): string =>
        isoDate === null
            ? '—'
            : formatRelativeTime(Date.parse(isoDate) / 1000, i18n.language);

    return (
        <div className="flex flex-col gap-4">
            {addSourceAction && sources.length === 0 ? (
                <FirstSourceEmptyState compact action={addSourceAction} />
            ) : null}
            {/* No sparklines or deltas: the brain keeps no history of these counts. */}
            <section className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <KpiTile
                    label={t('dashboard.statItems')}
                    value={formatNumber(
                        contentStats.items_count,
                        undefined,
                        i18n.language,
                    )}
                    secondary={t('dashboard.statItemsHeadline', {
                        sections: formatNumber(
                            contentStats.sections_count,
                            undefined,
                            i18n.language,
                        ),
                        links: formatNumber(
                            contentStats.links_count,
                            undefined,
                            i18n.language,
                        ),
                    })}
                    href={explorerRoutes.index.url()}
                />
                <KpiTile
                    label={t('dashboard.statSources')}
                    value={formatNumber(
                        sources.length,
                        undefined,
                        i18n.language,
                    )}
                    secondary={t('dashboard.statSourcesHeadline', {
                        count: syncedSourcesCount,
                    })}
                    href={repositoriesIndex.url()}
                />
                <KpiTile
                    label={t('dashboard.statOpenProposals')}
                    value={formatNumber(
                        proposals.open_count,
                        undefined,
                        i18n.language,
                    )}
                    href={proposalRoutes.index.url({
                        query: { status: 'open' },
                    })}
                />
                {apiKeys !== null ? (
                    <KpiTile
                        label={t('dashboard.statApiKeys')}
                        value={formatNumber(
                            apiKeys.active_count,
                            undefined,
                            i18n.language,
                        )}
                        secondary={t('dashboard.statApiKeysHeadline', {
                            count: apiKeys.expiring_soon_count,
                        })}
                        href={apiKeysIndex.url()}
                    />
                ) : (
                    <KpiTile
                        label={t('dashboard.statAreas')}
                        value={
                            <>
                                {contentStats.areas_covered}
                                <span className="text-lg text-muted-foreground">
                                    /{contentStats.areas_total}
                                </span>
                            </>
                        }
                        href={explorerRoutes.index.url()}
                    />
                )}
            </section>

            <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                <DashboardCard
                    className="xl:col-span-4"
                    title={t('dashboard.areasTitle')}
                    description={t('dashboard.areasDescription')}
                    footer={
                        <>
                            {areaCounts.length < contentStats.areas_covered ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('common.showingCount', {
                                        shown: areaCounts.length,
                                        total: contentStats.areas_covered,
                                    })}
                                </p>
                            ) : null}
                            {manageableAreas !== null ? (
                                <ManageAreasDialog {...manageableAreas} />
                            ) : null}
                        </>
                    }
                >
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('dashboard.colArea')}</TableHead>
                                <TableHead className="w-[6rem] text-right tabular-nums">
                                    {t('dashboard.colItems')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody className="[&_td]:h-10">
                            {areaCounts.map((row) => (
                                <TableRow key={row.area}>
                                    <TableCell className="max-w-0 min-w-0">
                                        <Link
                                            href={explorerRoutes.index.url({
                                                query: { area: row.area },
                                            })}
                                            className="block truncate font-medium hover:underline"
                                        >
                                            {row.name ??
                                                t(`brain.areas.${row.area}`, {
                                                    defaultValue: row.area,
                                                })}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatNumber(
                                            row.count,
                                            undefined,
                                            i18n.language,
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {areaCounts.length === 0 ? (
                                <EmptyRow colSpan={2}>
                                    <PageEmptyState
                                        icon={FolderOpen}
                                        title={t('dashboard.areasEmptyTitle')}
                                        description={t(
                                            'dashboard.areasEmptyDescription',
                                        )}
                                        compact
                                        className="border-0"
                                    />
                                </EmptyRow>
                            ) : null}
                        </TableBody>
                    </Table>
                </DashboardCard>

                <DashboardCard
                    className="xl:col-span-8"
                    title={t('dashboard.sourcesTitle')}
                    description={t('dashboard.sourcesDescription')}
                    footer={
                        sources.length < sourcesTotal ? (
                            <p className="text-sm text-muted-foreground">
                                {t('common.showingCount', {
                                    shown: sources.length,
                                    total: sourcesTotal,
                                })}
                            </p>
                        ) : undefined
                    }
                >
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('brain.sources.colName')}
                                </TableHead>
                                <TableHead>
                                    {t('brain.sources.colStatus')}
                                </TableHead>
                                <TableHead>
                                    {t('brain.sources.colSynced')}
                                </TableHead>
                                <TableHead className="w-[6rem] text-right tabular-nums">
                                    {t('dashboard.colItems')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody className="[&_td]:h-10">
                            {sources.map((source) => (
                                <TableRow key={source.id}>
                                    <TableCell className="max-w-0 min-w-0">
                                        <div className="truncate font-medium">
                                            {source.name}
                                        </div>
                                        <div className="truncate font-mono text-xs text-muted-foreground">
                                            {source.provider}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                source.sync_status === 'failed'
                                                    ? 'destructive'
                                                    : source.sync_status ===
                                                        'ok'
                                                      ? 'success'
                                                      : 'secondary'
                                            }
                                        >
                                            {t(
                                                `brain.sources.status.${source.sync_status}`,
                                                {
                                                    defaultValue:
                                                        source.sync_status,
                                                },
                                            )}
                                        </Badge>
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {relativeTime(source.last_synced_at)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatNumber(
                                            source.items_count,
                                            undefined,
                                            i18n.language,
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {sources.length === 0 ? (
                                <EmptyRow colSpan={4}>
                                    <PageEmptyState
                                        icon={Database}
                                        title={t('emptyState.sources.title')}
                                        description={t(
                                            'emptyState.sources.description',
                                        )}
                                        compact
                                        className="border-0"
                                    />
                                </EmptyRow>
                            ) : null}
                        </TableBody>
                    </Table>
                </DashboardCard>
            </section>

            <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                <DashboardCard
                    className={
                        latestActivity === null
                            ? 'xl:col-span-12'
                            : 'xl:col-span-6'
                    }
                    title={t('dashboard.proposalsTitle')}
                    description={t('dashboard.proposalsDescription')}
                >
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="w-full">
                                    {t('brain.proposals.colTitle')}
                                </TableHead>
                                <TableHead>
                                    {t('brain.proposals.colAction')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('brain.proposals.colCreated')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody className="[&_td]:h-10">
                            {proposals.recent.map((proposal) => (
                                <TableRow key={proposal.id}>
                                    <TableCell className="max-w-0 min-w-0">
                                        <Link
                                            href={proposalRoutes.show.url(
                                                proposal.id,
                                            )}
                                            className="block truncate font-medium hover:underline"
                                        >
                                            {proposal.title ?? proposal.id}
                                        </Link>
                                        {proposal.area !== null ? (
                                            <div className="truncate font-mono text-xs text-muted-foreground">
                                                {proposal.area}
                                            </div>
                                        ) : null}
                                    </TableCell>
                                    <TableCell>
                                        <Badge variant="outline">
                                            {t(
                                                `brain.proposals.action.${proposal.action}`,
                                                {
                                                    defaultValue:
                                                        proposal.action,
                                                },
                                            )}
                                        </Badge>
                                    </TableCell>
                                    <TableCell className="text-right text-muted-foreground">
                                        {relativeTime(proposal.created_at)}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {proposals.recent.length === 0 ? (
                                <EmptyRow colSpan={3}>
                                    <PageEmptyState
                                        icon={Inbox}
                                        title={t(
                                            'dashboard.proposalsEmptyTitle',
                                        )}
                                        description={t(
                                            'dashboard.proposalsEmptyDescription',
                                        )}
                                        compact
                                        className="border-0"
                                    />
                                </EmptyRow>
                            ) : null}
                        </TableBody>
                    </Table>
                </DashboardCard>

                {latestActivity !== null ? (
                    <DashboardCard
                        className="xl:col-span-6"
                        title={t('dashboard.activityTitle')}
                        description={t('dashboard.activityDescription')}
                        footer={
                            <Link
                                href={activityRoutes.index.url()}
                                className="text-sm text-muted-foreground hover:underline"
                            >
                                {t('dashboard.activityViewAll')}
                            </Link>
                        }
                    >
                        <ActivityTable
                            events={latestActivity}
                            relativeTime={relativeTime}
                        />
                    </DashboardCard>
                ) : null}
            </section>

            {health !== null ? (
                <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                    <DashboardCard
                        className="xl:col-span-12"
                        title={t('dashboard.healthTitle')}
                        description={t('dashboard.healthDescription')}
                    >
                        <BrainHealthIssuesTable issues={health.issues} />
                        {health.issues_shown !== undefined &&
                        health.issues_total !== undefined &&
                        health.issues_shown < health.issues_total ? (
                            <p className="text-sm text-muted-foreground">
                                {t('common.showingCount', {
                                    shown: health.issues_shown,
                                    total: health.issues_total,
                                })}
                            </p>
                        ) : null}
                    </DashboardCard>
                </section>
            ) : null}
        </div>
    );
}

/**
 * A flat dashboard card: title, one-line description, then a table capped at `max-h-64`
 * that scrolls under a sticky header (app-ui docs/dashboard.md).
 */
function DashboardCard({
    title,
    description,
    className,
    footer,
    children,
}: {
    title: string;
    description: string;
    className?: string;
    footer?: ReactNode;
    children: ReactNode;
}) {
    return (
        <Card className={cn(className)}>
            <CardHeader className="pb-3">
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className="flex flex-col gap-3">
                <CardTableScroll className="max-h-64" label={title}>
                    {children}
                </CardTableScroll>
                {footer}
            </CardContent>
        </Card>
    );
}

function EmptyRow({
    colSpan,
    children,
}: {
    colSpan: number;
    children: ReactNode;
}) {
    return (
        <TableRow>
            <TableCell className="p-3" colSpan={colSpan}>
                {children}
            </TableCell>
        </TableRow>
    );
}

function ActivityTable({
    events,
    relativeTime,
}: {
    events: DashboardActivityEvent[];
    relativeTime: (isoDate: string | null) => string;
}) {
    const { t } = useTranslation();

    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>{t('activity.colDescription')}</TableHead>
                    <TableHead>{t('activity.colCauser')}</TableHead>
                    <TableHead className="text-right">
                        {t('activity.colWhen')}
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody className="[&_td]:h-10">
                {events.map((event) => (
                    <TableRow key={event.id}>
                        <TableCell className="max-w-0 min-w-0">
                            <div className="truncate font-medium">
                                {event.event !== null &&
                                event.description === event.event
                                    ? activityEventLabel(t, event.event)
                                    : event.description}
                            </div>
                            {event.log_name !== null ? (
                                <div className="truncate font-mono text-xs text-muted-foreground">
                                    {event.log_name}
                                </div>
                            ) : null}
                        </TableCell>
                        <TableCell className="max-w-[10rem] truncate">
                            {event.causer?.name ?? t('activity.system')}
                        </TableCell>
                        <TableCell className="text-right text-muted-foreground">
                            {relativeTime(event.created_at)}
                        </TableCell>
                    </TableRow>
                ))}
                {events.length === 0 ? (
                    <EmptyRow colSpan={3}>
                        <PageEmptyState
                            icon={Activity}
                            title={t('emptyState.activity.title')}
                            description={t('emptyState.activity.description')}
                            compact
                            className="border-0"
                        />
                    </EmptyRow>
                ) : null}
            </TableBody>
        </Table>
    );
}
