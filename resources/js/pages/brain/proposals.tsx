import type { RowSelectionState } from '@tanstack/react-table';
import { Head, router, usePage } from '@inertiajs/react';
import {
    BookOpen,
    Check,
    CircleHelp,
    FilePenLine,
    List,
    X,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import type { FilterBarBulkAction } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLoadState } from '@/components/admin/page-load-state';
import { useGapArchive } from '@/components/brain/gap-archive-dialog';
import { useGapReviewActions } from '@/components/brain/gap-review-actions';
import type { GapRow } from '@/components/brain/gap-review-actions';
import { reviewColumns } from '@/components/brain/review-columns';
import type { ProposalRow, ReviewRow } from '@/components/brain/review-columns';
import type { ReviewKind } from '@/hooks/use-review-views';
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
import { useDebouncedSearch } from '@/hooks/use-debounced-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { filterValuesToParams } from '@/lib/filter-bar';
import type { FilterValues } from '@/lib/filter-bar';
import { store as prepareDecisions } from '@/routes/review/decisions';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import type { ProposalRisk } from '@/components/brain/proposal-summary';
import { proposalFilterDefinitions } from '@/components/brain/lesson-queue-filters';
import type { LessonQueue } from '@/components/brain/lesson-queue-filters';
import { ReviewTabs } from '@/components/brain/review-tabs';
import { index as reviewIndex } from '@/routes/review';

const MAX_BULK_LESSONS = 100;
const CLEAR_LESSON_FILTERS = {
    product_id: null,
    activity_type: null,
    signal: null,
    max_age_days: null,
};

const REVIEW_COPY = {
    all: {
        description: 'review.allDescription',
        search: 'review.searchPlaceholder',
        emptyTitle: 'emptyState.review.title',
        emptyDescription: 'emptyState.review.description',
        icon: List,
    },
    proposal: {
        description: 'review.proposalsDescription',
        search: 'brain.proposals.searchPlaceholder',
        emptyTitle: 'emptyState.proposals.title',
        emptyDescription: 'emptyState.proposals.description',
        icon: FilePenLine,
    },
    lesson: {
        description: 'review.lessonsDescription',
        search: 'brain.lessons.searchPlaceholder',
        emptyTitle: 'emptyState.lessons.title',
        emptyDescription: 'emptyState.lessons.description',
        icon: BookOpen,
    },
    gap: {
        description: 'review.gapsDescription',
        search: 'brain.gaps.searchPlaceholder',
        emptyTitle: 'emptyState.gaps.title',
        emptyDescription: 'emptyState.gaps.description',
        icon: CircleHelp,
    },
} as const;

type Props = {
    pagination: AdjacentPages;
    proposals: ProposalRow[];
    gaps: GapRow[];
    hasGapLoadError: boolean;
    isOwner: boolean;
    lessonQueue?: LessonQueue | null;
    similarLessonCounts: Record<string, number>;
    /** Published lessons with enough cases and a better result. */
    readyLessons: ReadyLesson[];
    /** What the last selection could not turn into a list. */
    leftOut: LeftOutEntry[];
    /** By proposal ID, for open proposals. */
    risks: Record<string, ProposalRisk>;
    riskFilter: ProposalRisk | null;
    reviewKind: ReviewKind;
    isRiskPartial: boolean;
    hasPerimeter: boolean;
    statusFilter: string;
    canDecide: boolean;
    canArchiveGaps: boolean;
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
    reviewKind,
    riskFilter,
    onResetSelection,
    isOwner,
}: Pick<
    Props,
    'lessonQueue' | 'statusFilter' | 'reviewKind' | 'riskFilter' | 'isOwner'
> & {
    onResetSelection: () => void;
}) {
    const { t } = useTranslation();
    const searchFromUrl =
        new URLSearchParams(usePage().url.split('?')[1]).get('search') ?? '';
    const visit = useFilterBarVisit({ onSuccess: onResetSelection });
    const { search, setSearch } = useDebouncedSearch(
        (value, signal) =>
            visit(
                { search: value || null, lesson_cursor: null, cursor: null },
                signal,
            ),
        { initialSearch: searchFromUrl },
    );

    const statusFilters = proposalFilterDefinitions(
        lessonQueue,
        statusFilter,
        reviewKind,
        isOwner,
        t,
    );

    const applyFilterValues = (next: FilterValues): void => {
        const params = filterValuesToParams(statusFilters, next);

        visit({
            ...CLEAR_LESSON_FILTERS,
            risk: null,
            ...params,
            ...(reviewKind === 'lesson' && !params.status
                ? {}
                : CLEAR_LESSON_FILTERS),
            lesson_cursor: null,
            cursor: null,
        });
    };

    const clearFilters = (): void => {
        setSearch('');
        visit({
            ...CLEAR_LESSON_FILTERS,
            search: null,
            status: null,
            risk: null,
            lesson_cursor: null,
            cursor: null,
        });
    };

    // A status other than the default is a filter too: the bar stays, so the user can go back (#364).
    const hasActiveFilters =
        search.trim() !== '' ||
        statusFilter !== 'open' ||
        riskFilter !== null ||
        Object.values(lessonQueue?.filters ?? {}).some(
            (value) => value !== null && value !== '',
        );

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
export default function BrainProposals(props: Props) {
    const { perimeter } = usePage().props.instituta;

    return (
        <ReviewList
            key={`${perimeter?.scope_id}:${props.reviewKind}:${props.statusFilter}`}
            {...props}
        />
    );
}

/** Keeps the list selection within the current review scope and tab. */
function ReviewList({
    proposals,
    gaps,
    hasGapLoadError,
    isOwner,
    lessonQueue,
    similarLessonCounts,
    readyLessons,
    leftOut,
    risks,
    riskFilter,
    reviewKind,
    isRiskPartial,
    pagination,
    hasPerimeter,
    statusFilter,
    canDecide,
    canArchiveGaps,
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
        reviewKind,
        riskFilter,
        isOwner,
        onResetSelection: () => setRowSelection({}),
    });
    const isGaps = reviewKind === 'gap';
    const copy = REVIEW_COPY[reviewKind];
    const canSelect =
        statusFilter === 'open' && (isGaps ? canArchiveGaps : canDecide);
    const { actions: gapActions, dialogs: gapDialogs } = useGapReviewActions();
    const [isRetrying, setIsRetrying] = useState(false);
    const isLessonQueue = !!lessonQueue;
    const selected = canSelect
        ? Object.keys(rowSelection).filter(
              (id) =>
                  rowSelection[id] &&
                  (isGaps ||
                      isLessonQueue ||
                      proposals.some((proposal) => proposal.id === id)),
          )
        : [];
    const proposalBulkActions = useBulkDecisions(selected);
    const gapArchive = useGapArchive(isGaps ? selected : []);
    const bulkActions = isGaps ? [gapArchive.action] : proposalBulkActions;
    const selectionError =
        errors.proposal_ids ??
        errors.gap_ids ??
        errors.reason ??
        Object.entries(errors).find(([field]) =>
            field.startsWith('gap_ids.'),
        )?.[1];

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [{ title: t('review.title'), href: reviewIndex.url() }],
        [t],
    );

    const layoutProps = { breadcrumbs };

    // The mixed cursor uses the same newest-first order for both record types.
    const rows: ReviewRow[] =
        gaps.length && proposals.length
            ? [...proposals, ...gaps].sort((first, second) => {
                  const firstDate = first.created_at ?? '';
                  const secondDate = second.created_at ?? '';
                  return (
                      secondDate.localeCompare(firstDate) ||
                      second.id.localeCompare(first.id)
                  );
              })
            : gaps.length
              ? gaps
              : proposals;
    const isListEmpty = rows.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse =
        isListEmpty &&
        !hasActiveFilters &&
        !hasGapLoadError &&
        (reviewKind === 'all' || isGaps);
    const columns = reviewColumns({
        canSelect,
        gapActions,
        reviewKind,
        risks,
        similarLessonCounts,
        t,
    });
    const gapLoadState = hasGapLoadError && (
        <PageLoadState
            state={isRetrying ? 'retrying' : 'error'}
            description={t('review.gapsLoadError')}
            onRetry={() =>
                router.reload({
                    only: [
                        'proposals',
                        'gaps',
                        'risks',
                        'pagination',
                        'hasGapLoadError',
                    ],
                    onStart: () => setIsRetrying(true),
                    onFinish: () => setIsRetrying(false),
                })
            }
        />
    );

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('review.title')} />
            <ReviewTabs view={reviewKind} />
            <PageLayout
                description={t(copy.description)}
                filters={
                    !hasPerimeter || (isGaps && !isOwner) ? undefined : (
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(copy.search)}
                            filters={statusFilters}
                            values={{
                                status: statusFilter,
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
                {lessonQueue && lessonQueue.available < lessonQueue.total ? (
                    <p className="mb-3 text-sm text-muted-foreground">
                        {t('common.showingCount', {
                            shown: lessonQueue.available,
                            total: lessonQueue.total,
                        })}
                    </p>
                ) : null}
                {selectionError ? (
                    <Alert variant="warning" className="mb-3">
                        <AlertDescription>{selectionError}</AlertDescription>
                    </Alert>
                ) : null}
                {isRiskPartial ? (
                    <p className="mb-3 text-sm text-muted-foreground">
                        {t('brain.proposals.risk.partial')}
                    </p>
                ) : null}
                {reviewKind === 'all' && isOwner && riskFilter !== null && (
                    <p className="mb-3 text-sm text-muted-foreground">
                        {t('review.riskHidesGaps')}
                    </p>
                )}
                {!hasPerimeter ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.scope.none')}
                    </p>
                ) : isGaps && !isOwner ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.gaps.ownersOnly')}
                    </p>
                ) : isListEmpty && hasGapLoadError ? (
                    gapLoadState
                ) : isListEmpty && hasActiveFilters ? (
                    <FilterBarNoResults onClearAll={clearFilters} />
                ) : isListEmpty ? (
                    <PageEmptyState
                        icon={copy.icon}
                        title={t(copy.emptyTitle)}
                        description={t(copy.emptyDescription)}
                    />
                ) : (
                    <>
                        {gapLoadState}
                        <DataTable
                            columns={columns}
                            data={rows}
                            canSelectRow={(row) =>
                                'summary' in row
                                    ? isGaps && row.status === 'open'
                                    : row.is_bulk_eligible !== false
                            }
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
                        />
                    </>
                )}
                <AdjacentPageLinks
                    pagination={pagination}
                    preserveState={isGaps || isLessonQueue}
                />
            </PageLayout>
            {gapDialogs}
            {isGaps && canSelect && gapArchive.dialog}
        </AppLayout>
    );
}
