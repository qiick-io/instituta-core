import type { ColumnDef, RowSelectionState } from '@tanstack/react-table';
import { Head, router, usePage } from '@inertiajs/react';
import { FilePenLine } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableSelectColumn,
} from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { AdjacentPageLinks } from '@/components/layout/adjacent-page-links';
import type { AdjacentPages } from '@/components/layout/adjacent-page-links';
import { PageLayout } from '@/components/layout/page-layout';
import { NativePublishingSettings } from '@/components/brain/native-publishing-settings';
import type { NativePublishingSettingsData } from '@/components/brain/native-publishing-settings';
import { NativeSourcePolicyRequests } from '@/components/brain/native-source-policy-requests';
import type { NativeSourcePolicyRequestData } from '@/components/brain/native-source-policy-requests';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { defaultFilterValues, filterValuesToParams } from '@/lib/filter-bar';
import { formatRelativeTime } from '@/lib/format';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { store as prepareDecisions } from '@/routes/review/decisions';
import proposalRoutes from '@/routes/review/proposals';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import { ProposalRiskBadge } from '@/components/brain/proposal-summary';
import type { ProposalRisk } from '@/components/brain/proposal-summary';
import { ReviewTabs } from '@/components/brain/review-tabs';
import { index as reviewIndex } from '@/routes/review';

type ProposalRow = {
    id: string;
    status: string;
    action: string;
    stable_key: string;
    title: string;
    path: string;
    /** Only for lessons. */
    product_name: string | null;
    area: string | null;
    materialisation_status: string | null;
    created_at: string | null;
};

type Props = {
    pagination: AdjacentPages;
    proposals: ProposalRow[];
    similarLessonCounts: Record<string, number>;
    /** By proposal ID, for open proposals. */
    risks: Record<string, ProposalRisk>;
    riskFilter: ProposalRisk | null;
    typeFilter: 'all' | 'lesson' | 'change';
    isRiskPartial: boolean;
    hasPerimeter: boolean;
    statusFilter: string;
    canDecide: boolean;
    nativePublishing: NativePublishingSettingsData | null;
    nativePolicyRequests: NativeSourcePolicyRequestData[];
    publishingScopeId: string | null;
};

/** Collects the selected rows into one list. The person checks and confirms it on the next page. */
function BulkDecisionActions({ proposalIds }: { proposalIds: string[] }) {
    const { t } = useTranslation();
    const [isProcessing, setIsProcessing] = useState(false);
    const prepare = (decision: 'approve' | 'reject'): void =>
        router.post(
            prepareDecisions.url(),
            { decision, proposal_ids: proposalIds },
            {
                preserveScroll: true,
                preserveState: 'errors',
                onStart: () => setIsProcessing(true),
                onFinish: () => setIsProcessing(false),
            },
        );

    return (
        <>
            <Button
                type="button"
                disabled={isProcessing}
                onClick={() => prepare('approve')}
            >
                {t('review.bulk.approve')}
            </Button>
            <Button
                type="button"
                variant="outline"
                disabled={isProcessing}
                onClick={() => prepare('reject')}
            >
                {t('review.bulk.reject')}
            </Button>
        </>
    );
}

/** Why the last selection could not become one list, with the reason for each proposal. */
function BulkRefusals({ proposals }: { proposals: ProposalRow[] }) {
    const { t } = useTranslation();
    const { errors } = usePage().props;
    const refused = proposals.flatMap((proposal) => {
        const reason = errors[`refused.${proposal.id}`];

        return reason ? [{ ...proposal, reason }] : [];
    });

    if (refused.length === 0 && !errors.proposal_ids) {
        return null;
    }

    return (
        <Alert variant="warning" className="mb-3">
            <AlertDescription>
                {errors.proposal_ids ?? (
                    <>
                        <p>{t('review.bulk.failed')}</p>
                        <ul className="list-disc ps-5">
                            {refused.map(({ id, title, reason }) => (
                                <li key={id}>
                                    {title}:{' '}
                                    {t(`review.decisions.reason.${reason}`)}
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </AlertDescription>
        </Alert>
    );
}

/**
 * Write proposals index: status filter, DataTable, row opens the detail page.
 */
export default function BrainProposals({
    proposals,
    similarLessonCounts,
    risks,
    riskFilter,
    typeFilter,
    isRiskPartial,
    pagination,
    hasPerimeter,
    statusFilter,
    canDecide,
    nativePublishing,
    nativePolicyRequests,
    publishingScopeId,
}: Props) {
    const { t } = useTranslation();
    const searchFromUrl =
        typeof window === 'undefined'
            ? ''
            : (new URLSearchParams(window.location.search).get('search') ?? '');
    const [search, setSearch] = useState(searchFromUrl);
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
    const visit = useFilterBarVisit({
        onSuccess: () => setRowSelection({}),
    });
    const canSelect = canDecide && statusFilter === 'open';
    // Another page of the list replaces the rows, and a decision covers only what is on screen.
    const selected = canSelect
        ? proposals.filter(({ id }) => rowSelection[id])
        : [];

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            // The view (Proposals / Gaps) is the tab under the header, not a breadcrumb (#303).
            { title: t('review.title'), href: reviewIndex.url() },
        ],
        [t],
    );

    const layoutProps = { breadcrumbs };

    const statusFilters: FilterDefinition[] = [
        {
            key: 'status',
            label: t('brain.proposals.colStatus'),
            type: 'select',
            defaultValue: 'open',
            options: ['open', 'accepted', 'rejected'].map((status) => ({
                value: status,
                label: t(`brain.proposals.status.${status}`),
            })),
        },
        {
            key: 'type',
            label: t('brain.proposals.type.label'),
            type: 'select',
            defaultValue: 'all',
            options: ['all', 'lesson', 'change'].map((type) => ({
                value: type,
                label: t(`brain.proposals.type.${type}`),
            })),
        },
        ...(statusFilter === 'open'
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

    const applyFilterValues = (next: FilterValues): void => {
        const params = filterValuesToParams(statusFilters, next);

        visit({
            status: params.status ?? null,
            type: params.type ?? null,
            risk: params.risk ?? null,
        });
    };

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null });
        },
        [visit],
    );

    useDebouncedServerSearch(search, searchFromUrl, onDebouncedSearch);

    const clearFilters = (): void => {
        setSearch('');
        visit({ search: null, status: null, type: null, risk: null });
    };

    // A status other than the default is a filter too: the bar stays, so the user can go back (#364).
    const hasActiveFilters =
        search.trim() !== '' ||
        statusFilter !== 'open' ||
        typeFilter !== 'all' ||
        riskFilter !== null;
    const isListEmpty = proposals.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse = proposals.length === 0 && !hasActiveFilters;

    const columns: ColumnDef<ProposalRow>[] = [
        ...(canSelect
            ? [
                  dataTableSelectColumn<ProposalRow>({
                      selectAllLabel: t('a11y.selectAll'),
                      getRowLabel: ({ title }) =>
                          t('a11y.selectRow', { name: title }),
                  }),
              ]
            : []),
        {
            id: 'title',
            header: t('brain.proposals.colTitle'),
            meta: { cellClassName: 'max-w-[16rem] font-medium' },
            cell: ({ row }) => {
                const similarCount = similarLessonCounts[row.original.id] ?? 0;

                return (
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="min-w-0">
                            <TruncatedText text={row.original.title} />
                            {row.original.product_name ? (
                                <p className="truncate text-xs font-normal text-muted-foreground">
                                    {row.original.product_name}
                                </p>
                            ) : null}
                        </div>
                        {similarCount > 0 ? (
                            <Badge variant="outline">
                                {t('brain.proposals.lesson.similarBadge', {
                                    count: similarCount,
                                })}
                            </Badge>
                        ) : null}
                    </div>
                );
            },
        },
        {
            id: 'action',
            header: t('brain.proposals.colAction'),
            cell: ({ row }) => (
                <Badge variant="outline">
                    {t(`brain.proposals.action.${row.original.action}`, {
                        defaultValue: row.original.action,
                    })}
                </Badge>
            ),
        },
        {
            id: 'status',
            header: t('brain.proposals.colStatus'),
            cell: ({ row }) => (
                <Badge variant="secondary">
                    {t(`brain.proposals.status.${row.original.status}`, {
                        defaultValue: row.original.status,
                    })}
                </Badge>
            ),
        },
        {
            id: 'risk',
            header: t('brain.proposals.risk.label'),
            cell: ({ row }) =>
                risks[row.original.id] ? (
                    <ProposalRiskBadge risk={risks[row.original.id]} />
                ) : (
                    '—'
                ),
        },
        {
            id: 'path',
            header: t('brain.proposals.colPath'),
            meta: { cellClassName: 'max-w-[14rem] font-mono text-xs' },
            cell: ({ row }) => <TruncatedText text={row.original.path} />,
        },
        {
            id: 'created',
            header: t('brain.proposals.colCreated'),
            meta: { cellClassName: 'text-sm text-muted-foreground' },
            cell: ({ row }) =>
                row.original.created_at ? (
                    <time dateTime={row.original.created_at}>
                        {formatRelativeTime(row.original.created_at)}
                    </time>
                ) : (
                    '—'
                ),
        },
    ];

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('brain.proposals.title')} />
            <ReviewTabs view="proposals" />
            <PageLayout
                description={t('review.proposalsDescription')}
                filters={
                    !hasPerimeter ? undefined : (
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.proposals.searchPlaceholder',
                            )}
                            filters={statusFilters}
                            values={{
                                status: statusFilter,
                                type: typeFilter,
                                risk: riskFilter ?? 'all',
                            }}
                            onValuesChange={applyFilterValues}
                            selectedCount={selected.length}
                            onClearSelection={() => setRowSelection({})}
                            bulkActions={
                                <BulkDecisionActions
                                    proposalIds={selected.map(({ id }) => id)}
                                />
                            }
                            // Clear all: every filter back to its default and the search emptied in ONE visit.
                            onClearAll={() => {
                                setSearch('');
                                visit({
                                    ...filterValuesToParams(
                                        statusFilters,
                                        defaultFilterValues(statusFilters),
                                    ),
                                    search: null,
                                });
                            }}
                        />
                    )
                }
            >
                {nativePublishing && (
                    <NativePublishingSettings
                        key={nativePublishing.scopeId}
                        settings={nativePublishing}
                    />
                )}
                {publishingScopeId && nativePolicyRequests.length > 0 && (
                    <NativeSourcePolicyRequests
                        requests={nativePolicyRequests}
                        scopeId={publishingScopeId}
                    />
                )}
                <BulkRefusals proposals={proposals} />
                {isRiskPartial ? (
                    <p className="mb-3 text-sm text-muted-foreground">
                        {t('brain.proposals.risk.partial')}
                    </p>
                ) : null}
                {!hasPerimeter ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.scope.none')}
                    </p>
                ) : isListEmpty && hasActiveFilters ? (
                    <FilterBarNoResults onClearAll={clearFilters} />
                ) : isListEmpty ? (
                    <PageEmptyState
                        icon={FilePenLine}
                        title={t('emptyState.proposals.title')}
                        description={t('emptyState.proposals.description')}
                    />
                ) : (
                    <DataTable
                        columns={columns}
                        data={proposals}
                        getRowId={(proposal) => proposal.id}
                        rowSelection={canSelect ? rowSelection : undefined}
                        onRowSelectionChange={setRowSelection}
                        onRowClick={(proposal) =>
                            router.visit(proposalRoutes.show.url(proposal.id))
                        }
                        getRowProps={() => ({ className: 'cursor-pointer' })}
                    />
                )}
                <AdjacentPageLinks pagination={pagination} />
            </PageLayout>
        </AppLayout>
    );
}
