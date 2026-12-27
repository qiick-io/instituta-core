import type { ColumnDef, RowSelectionState } from '@tanstack/react-table';
import { Head, router, usePage } from '@inertiajs/react';
import { Check, FilePenLine, X } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableSelectColumn,
} from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import type { FilterBarBulkAction } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { AdjacentPageLinks } from '@/components/layout/adjacent-page-links';
import type { AdjacentPages } from '@/components/layout/adjacent-page-links';
import { PageLayout } from '@/components/layout/page-layout';
import { LeftOutEntries } from '@/components/brain/left-out-entries';
import type { LeftOutEntry } from '@/components/brain/left-out-entries';
import { ReadyLessons } from '@/components/brain/ready-lessons';
import type { ReadyLesson } from '@/components/brain/ready-lessons';
import { NativePublishingSettings } from '@/components/brain/native-publishing-settings';
import type { NativePublishingSettingsData } from '@/components/brain/native-publishing-settings';
import { NativeSourcePolicyRequests } from '@/components/brain/native-source-policy-requests';
import type { NativeSourcePolicyRequestData } from '@/components/brain/native-source-policy-requests';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { filterValuesToParams } from '@/lib/filter-bar';
import { formatRelativeTime } from '@/lib/format';
import type { FilterValues } from '@/lib/filter-bar';
import { store as prepareDecisions } from '@/routes/review/decisions';
import proposalRoutes from '@/routes/review/proposals';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import { ProposalRiskBadge } from '@/components/brain/proposal-summary';
import type { ProposalRisk } from '@/components/brain/proposal-summary';
import {
    proposalFilterDefinitions,
    LessonQueueRank,
} from '@/components/brain/lesson-queue-filters';
import type {
    LessonQueue,
    QueueRank,
} from '@/components/brain/lesson-queue-filters';
import { ReviewTabs } from '@/components/brain/review-tabs';
import { index as reviewIndex } from '@/routes/review';

const MAX_BULK_LESSONS = 100;
const CLEAR_LESSON_FILTERS = {
    product_id: null,
    activity_type: null,
    signal: null,
    max_age_days: null,
};

type ProposalRow = {
    id: string;
    status: string;
    action: string;
    stable_key: string;
    title: string;
    path: string;
    /** Only for lessons. */
    product_name: string | null;
    /** A lesson without readable text cannot be decided in a list. */
    is_text_hidden: boolean;
    area: string | null;
    materialisation_status: string | null;
    created_at: string | null;
    queue_rank?: QueueRank | null;
    is_bulk_eligible?: boolean;
};

type Props = {
    pagination: AdjacentPages;
    proposals: ProposalRow[];
    lessonQueue?: LessonQueue | null;
    similarLessonCounts: Record<string, number>;
    /** Published lessons with enough cases and a better result. */
    readyLessons: ReadyLesson[];
    /** What the last selection could not turn into a list. */
    leftOut: LeftOutEntry[];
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
function useBulkDecisions(proposalIds: string[]): FilterBarBulkAction[] {
    const { t } = useTranslation();
    const [isDisabled, setIsDisabled] = useState(false);
    const prepare = (decision: 'approve' | 'reject'): void =>
        router.post(
            prepareDecisions.url(),
            { decision, proposal_ids: proposalIds },
            {
                preserveScroll: true,
                preserveState: 'errors',
                onStart: () => setIsDisabled(true),
                onFinish: () => setIsDisabled(false),
            },
        );

    return [
        {
            id: 'approve',
            label: t('review.bulk.approve'),
            icon: Check,
            onSelect: () => prepare('approve'),
            isDisabled,
        },
        {
            id: 'reject',
            label: t('review.bulk.reject'),
            icon: X,
            onSelect: () => prepare('reject'),
            isDisabled,
        },
    ];
}

/** Keeps filter changes in the URL and discards a selection when the query changes. */
function useProposalFilters({
    lessonQueue,
    statusFilter,
    typeFilter,
    riskFilter,
    onResetSelection,
}: Pick<Props, 'lessonQueue' | 'statusFilter' | 'typeFilter' | 'riskFilter'> & {
    onResetSelection: () => void;
}) {
    const { t } = useTranslation();
    const searchFromUrl =
        typeof window === 'undefined'
            ? ''
            : (new URLSearchParams(window.location.search).get('search') ?? '');
    const [search, setSearch] = useState(searchFromUrl);
    const visit = useFilterBarVisit({ onSuccess: onResetSelection });

    const statusFilters = proposalFilterDefinitions(
        lessonQueue,
        statusFilter,
        t,
    );

    const applyFilterValues = (next: FilterValues): void => {
        const params = filterValuesToParams(statusFilters, next);

        visit({
            ...CLEAR_LESSON_FILTERS,
            risk: null,
            ...params,
            ...(params.type === 'lesson' && !params.status
                ? {}
                : CLEAR_LESSON_FILTERS),
            lesson_cursor: null,
            cursor: null,
        });
    };

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null, lesson_cursor: null, cursor: null });
        },
        [visit],
    );

    useDebouncedServerSearch(search, searchFromUrl, onDebouncedSearch);

    const clearFilters = (): void => {
        setSearch('');
        visit({
            ...CLEAR_LESSON_FILTERS,
            search: null,
            status: null,
            type: null,
            risk: null,
            lesson_cursor: null,
            cursor: null,
        });
    };

    // A status other than the default is a filter too: the bar stays, so the user can go back (#364).
    const hasActiveFilters =
        search.trim() !== '' ||
        statusFilter !== 'open' ||
        typeFilter !== 'all' ||
        riskFilter !== null;

    return {
        search,
        setSearch,
        statusFilters,
        applyFilterValues,
        clearFilters,
        hasActiveFilters,
    };
}

/**
 * Write proposals index: status filter, DataTable, row opens the detail page.
 */
export default function BrainProposals({
    proposals,
    lessonQueue,
    similarLessonCounts,
    readyLessons,
    leftOut,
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
    const { errors } = usePage().props;
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
    const {
        search,
        setSearch,
        statusFilters,
        applyFilterValues,
        clearFilters,
        hasActiveFilters,
    } = useProposalFilters({
        lessonQueue,
        statusFilter,
        typeFilter,
        riskFilter,
        onResetSelection: () => setRowSelection({}),
    });
    const canSelect = canDecide && statusFilter === 'open';
    const isLessonQueue = !!lessonQueue;
    const selected = canSelect
        ? Object.keys(rowSelection).filter(
              (id) =>
                  rowSelection[id] &&
                  (isLessonQueue ||
                      proposals.some((proposal) => proposal.id === id)),
          )
        : [];
    const bulkActions = useBulkDecisions(selected);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            // The view (Proposals / Gaps) is the tab under the header, not a breadcrumb (#303).
            { title: t('review.title'), href: reviewIndex.url() },
        ],
        [t],
    );

    const layoutProps = { breadcrumbs };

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
                        {row.original.is_text_hidden &&
                        row.original.status === 'open' ? (
                            <Badge variant="outline">
                                {t('brain.proposals.lesson.hiddenBadge')}
                            </Badge>
                        ) : null}
                        {row.original.queue_rank && (
                            <LessonQueueRank rank={row.original.queue_rank} />
                        )}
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
                                product_id:
                                    lessonQueue?.filters.product_id ?? 'all',
                                activity_type:
                                    lessonQueue?.filters.activity_type ?? 'all',
                                signal: lessonQueue?.filters.signal ?? 'all',
                                max_age_days: String(
                                    lessonQueue?.filters.max_age_days ?? 'all',
                                ),
                            }}
                            onValuesChange={applyFilterValues}
                            selectedCount={selected.length}
                            onClearSelection={() => setRowSelection({})}
                            bulkActions={bulkActions}
                            // Clear all: every filter back to its default and the search emptied in ONE visit.
                            onClearAll={clearFilters}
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
                <div className="mb-3 empty:hidden">
                    <LeftOutEntries entries={leftOut} hasList={false} />
                </div>
                <ReadyLessons lessons={readyLessons} />
                {errors.proposal_ids ? (
                    <Alert variant="warning" className="mb-3">
                        <AlertDescription>
                            {errors.proposal_ids}
                        </AlertDescription>
                    </Alert>
                ) : null}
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
                        onRowSelectionChange={(update) =>
                            setRowSelection((previous) => {
                                const next =
                                    typeof update === 'function'
                                        ? update(previous)
                                        : update;
                                return isLessonQueue
                                    ? Object.fromEntries(
                                          Object.entries(next)
                                              .filter(
                                                  ([id, checked]) =>
                                                      checked &&
                                                      !proposals.some(
                                                          (proposal) =>
                                                              proposal.id ===
                                                                  id &&
                                                              proposal.is_bulk_eligible ===
                                                                  false,
                                                      ),
                                              )
                                              .slice(0, MAX_BULK_LESSONS),
                                      )
                                    : next;
                            })
                        }
                        onRowClick={(proposal) =>
                            router.visit(proposalRoutes.show.url(proposal.id))
                        }
                        getRowProps={() => ({ className: 'cursor-pointer' })}
                    />
                )}
                <AdjacentPageLinks
                    pagination={pagination}
                    preserveState={isLessonQueue}
                />
            </PageLayout>
        </AppLayout>
    );
}
