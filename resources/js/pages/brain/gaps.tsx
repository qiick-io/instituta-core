import type { ColumnDef, RowSelectionState } from '@tanstack/react-table';
import { Head, Link, router } from '@inertiajs/react';
import { CircleHelp, FilePenLine, X } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableSelectColumn,
} from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLoadState } from '@/components/admin/page-load-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import {
    ProposeChangeDrawer,
    type ProposeChangeTarget,
} from '@/components/brain/propose-change-drawer';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { AdjacentPageLinks } from '@/components/layout/adjacent-page-links';
import type { AdjacentPages } from '@/components/layout/adjacent-page-links';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Drawer } from '@/components/ui/drawer';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import { ReviewTabs } from '@/components/brain/review-tabs';
import { defaultFilterValues, filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { index as reviewIndex } from '@/routes/review';
import { show as reading } from '@/routes/explorer';
import {
    bulkDismiss as gapsBulkDismiss,
    destroy as gapsDestroy,
} from '@/routes/review/gaps';
import type { BreadcrumbItem } from '@/types';

type RelatedItem = {
    item: string;
    stable_key: string;
    path: string;
    title: string;
    anchor: string | null;
};

type GapRow = {
    id: string;
    kind: string;
    status: string;
    summary: string;
    question: string | null;
    related: RelatedItem[];
    reporter: string | null;
    proposal_id: string | null;
    created_at: string | null;
};

type DismissSelection = { gapId: string } | { gapIds: string[] };

/** Keeps the report linked when the draft that answers it is submitted. */
function proposalTargetForGap(gap: GapRow): ProposeChangeTarget {
    const firstRelated = gap.related[0];

    return {
        mode: 'create',
        area: firstRelated ? firstRelated.path.split('/')[0] : null,
        title: gap.summary,
        draftRequest: [gap.summary, gap.question]
            .filter((part) => part !== null && part !== '')
            .join('\n'),
        gapReportId: gap.id,
    };
}

type Props = {
    pagination: AdjacentPages;
    gaps: GapRow[];
    hasGapLoadError: boolean;
    hasPerimeter: boolean;
    isOwner: boolean;
    statusFilter: string;
};

/**
 * Gaps and contradictions agents reported (#229), for the scope's owners: each one is turned
 * into a proposal (the propose drawer, prefilled and linked to the report) or dismissed.
 * Layout copied from the proposals list: status filter right, DataTable, row actions far right.
 */
export default function BrainGaps({
    gaps,
    pagination,
    hasGapLoadError,
    hasPerimeter,
    isOwner,
    statusFilter,
}: Props) {
    const { t } = useTranslation();
    const searchFromUrl =
        typeof window === 'undefined'
            ? ''
            : (new URLSearchParams(window.location.search).get('search') ?? '');
    const [search, setSearch] = useState(searchFromUrl);
    const [proposeTarget, setProposeTarget] =
        useState<ProposeChangeTarget | null>(null);
    const [dismissal, setDismissal] = useState<DismissSelection | null>(null);
    const [isRetrying, setIsRetrying] = useState(false);
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
    const visit = useFilterBarVisit({
        onSuccess: () => setRowSelection({}),
    });
    const canSelect = isOwner && statusFilter === 'open';
    const selectedIds = canSelect
        ? gaps.filter(({ id }) => rowSelection[id]).map(({ id }) => id)
        : [];

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            // The view (Proposals / Gaps) is the tab under the header, not a breadcrumb (#303).
            { title: t('review.title'), href: reviewIndex.url() },
        ],
        [t],
    );

    const statusFilters: FilterDefinition[] = [
        {
            key: 'status',
            label: t('brain.gaps.colStatus'),
            type: 'select',
            defaultValue: 'open',
            options: ['open', 'converted', 'dismissed'].map((status) => ({
                value: status,
                label: t(`brain.gaps.status.${status}`),
            })),
        },
    ];

    const applyFilterValues = (next: FilterValues): void => {
        const params = filterValuesToParams(statusFilters, next);

        visit({ status: params.status ?? null });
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
        visit({ search: null, status: null });
    };

    // A status other than the default is a filter too: the bar stays, so the user can go back (#364).
    const hasActiveFilters = search.trim() !== '' || statusFilter !== 'open';
    const isListEmpty = gaps.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse = isListEmpty && !hasActiveFilters && !hasGapLoadError;

    const retryGaps = (): void => {
        router.reload({
            only: ['gaps', 'pagination', 'hasGapLoadError'],
            onStart: () => setIsRetrying(true),
            onFinish: () => setIsRetrying(false),
        });
    };

    const columns: ColumnDef<GapRow>[] = [
        ...(canSelect
            ? [
                  dataTableSelectColumn<GapRow>({
                      selectAllLabel: t('a11y.selectAll'),
                      getRowLabel: ({ summary }) =>
                          t('a11y.selectRow', { name: summary }),
                  }),
              ]
            : []),
        {
            id: 'summary',
            header: t('brain.gaps.colSummary'),
            meta: { cellClassName: 'max-w-[20rem]' },
            cell: ({ row }) => (
                <div className="flex flex-col gap-0.5">
                    <TruncatedText
                        className="font-medium"
                        text={row.original.summary}
                    />
                    {row.original.question ? (
                        <TruncatedText
                            className="text-xs text-muted-foreground"
                            text={row.original.question}
                        />
                    ) : null}
                </div>
            ),
        },
        {
            id: 'kind',
            header: t('brain.gaps.colKind'),
            cell: ({ row }) => (
                <Badge variant="outline">
                    {t(`brain.gaps.kind.${row.original.kind}`, {
                        defaultValue: row.original.kind,
                    })}
                </Badge>
            ),
        },
        {
            id: 'related',
            header: t('brain.gaps.colRelated'),
            meta: { cellClassName: 'max-w-[16rem]' },
            cell: ({ row }) =>
                row.original.related.length === 0 ? (
                    <span className="text-muted-foreground">—</span>
                ) : (
                    <ul className="flex flex-col gap-0.5 font-mono text-xs">
                        {row.original.related.map((related) => (
                            <li key={`${related.item}#${related.anchor ?? ''}`}>
                                <Link
                                    href={reading.url(related.stable_key)}
                                    className="underline-offset-4 hover:underline"
                                >
                                    <TruncatedText
                                        text={
                                            related.anchor
                                                ? `${related.path}#${related.anchor}`
                                                : related.path
                                        }
                                    />
                                </Link>
                            </li>
                        ))}
                    </ul>
                ),
        },
        {
            id: 'reporter',
            header: t('brain.gaps.colReporter'),
            meta: { cellClassName: 'text-sm text-muted-foreground' },
            cell: ({ row }) => row.original.reporter ?? '—',
        },
        {
            id: 'created',
            header: t('brain.gaps.colCreated'),
            meta: { cellClassName: 'text-sm text-muted-foreground' },
            cell: ({ row }) => row.original.created_at ?? '—',
        },
        {
            id: 'actions',
            header: t('brain.gaps.colActions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
            },
            cell: ({ row }) =>
                row.original.status !== 'open' ? null : (
                    <div className="flex justify-end gap-1">
                        <HeaderIconButton
                            type="button"
                            variant="outline"
                            size="icon-sm"
                            label={t('brain.gaps.propose')}
                            onClick={() =>
                                setProposeTarget(
                                    proposalTargetForGap(row.original),
                                )
                            }
                        >
                            <FilePenLine className="size-3.5" />
                        </HeaderIconButton>
                        <HeaderIconButton
                            type="button"
                            variant="outline"
                            size="icon-sm"
                            className="text-destructive hover:text-destructive"
                            label={t('brain.gaps.dismiss')}
                            onClick={() =>
                                setDismissal({ gapId: row.original.id })
                            }
                        >
                            <X className="size-3.5" />
                        </HeaderIconButton>
                    </div>
                ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('brain.gaps.title')} />
            <ReviewTabs view="gaps" />
            <PageLayout
                description={t('review.gapsDescription')}
                filters={
                    !hasPerimeter || !isOwner ? undefined : (
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.gaps.searchPlaceholder',
                            )}
                            filters={statusFilters}
                            values={{ status: statusFilter }}
                            onValuesChange={applyFilterValues}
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
                            selectedCount={selectedIds.length}
                            onClearSelection={() => setRowSelection({})}
                            bulkActions={
                                selectedIds.length === 0
                                    ? []
                                    : [
                                          {
                                              id: 'dismiss',
                                              label: t(
                                                  'brain.gaps.dismissSelected',
                                              ),
                                              icon: X,
                                              onSelect: () =>
                                                  setDismissal({
                                                      gapIds: selectedIds,
                                                  }),
                                              isDestructive: true,
                                          },
                                      ]
                            }
                        />
                    )
                }
            >
                {!hasPerimeter ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.scope.none')}
                    </p>
                ) : !isOwner ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.gaps.ownersOnly')}
                    </p>
                ) : hasGapLoadError ? (
                    <PageLoadState
                        state={isRetrying ? 'retrying' : 'error'}
                        description={t('review.gapsLoadError')}
                        onRetry={retryGaps}
                    />
                ) : isListEmpty && hasActiveFilters ? (
                    <FilterBarNoResults onClearAll={clearFilters} />
                ) : isListEmpty ? (
                    <PageEmptyState
                        icon={CircleHelp}
                        title={t('emptyState.gaps.title')}
                        description={t('emptyState.gaps.description')}
                    />
                ) : (
                    <DataTable
                        columns={columns}
                        data={gaps}
                        getRowId={(gap) => gap.id}
                        rowSelection={canSelect ? rowSelection : undefined}
                        onRowSelectionChange={setRowSelection}
                    />
                )}
                <AdjacentPageLinks pagination={pagination} />
            </PageLayout>

            <Drawer
                direction="right"
                open={proposeTarget !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setProposeTarget(null);
                    }
                }}
            >
                <ProposeChangeDrawer
                    target={proposeTarget}
                    open={proposeTarget !== null}
                    onCancel={() => setProposeTarget(null)}
                />
            </Drawer>

            <GapDismissDialog
                selection={dismissal}
                onClose={() => setDismissal(null)}
                onDismissed={() => {
                    setDismissal(null);
                    setRowSelection({});
                }}
            />
        </AppLayout>
    );
}

/** Keeps the chosen reports and server feedback in the confirmation until the write finishes. */
function GapDismissDialog({
    selection,
    onClose,
    onDismissed,
}: {
    selection: DismissSelection | null;
    onClose: () => void;
    onDismissed: () => void;
}) {
    const { t } = useTranslation();
    const [isDismissing, setIsDismissing] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const isBulk = selection !== null && 'gapIds' in selection;

    return (
        <ConfirmDestructiveDialog
            open={selection !== null}
            onOpenChange={(isOpen) => {
                if (!isOpen && !isDismissing) {
                    setError(null);
                    onClose();
                }
            }}
            title={
                isBulk
                    ? t('brain.gaps.confirmDismissManyTitle', {
                          count: selection.gapIds.length,
                      })
                    : t('brain.gaps.confirmDismissTitle')
            }
            description={t(
                isBulk
                    ? 'brain.gaps.confirmDismissManyDescription'
                    : 'brain.gaps.confirmDismissDescription',
            )}
            confirmLabel={t('brain.gaps.dismiss')}
            confirming={isDismissing}
            error={error}
            onConfirm={() => {
                if (selection === null) {
                    return;
                }

                setIsDismissing(true);
                setError(null);
                const options = {
                    preserveScroll: true,
                    onFinish: () => setIsDismissing(false),
                    onSuccess: onDismissed,
                    onError: (errors: Record<string, string>) =>
                        setError(errors.gap ?? errors.ids ?? null),
                };

                if ('gapId' in selection) {
                    router.delete(gapsDestroy.url(selection.gapId), options);
                } else {
                    router.post(
                        gapsBulkDismiss.url(),
                        { ids: selection.gapIds },
                        options,
                    );
                }
            }}
        />
    );
}
