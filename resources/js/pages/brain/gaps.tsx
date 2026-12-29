import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router } from '@inertiajs/react';
import { CircleHelp, FilePenLine, X } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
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
import { destroy as gapsDestroy } from '@/routes/review/gaps';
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
    is_linked: boolean;
    summary: string;
    question: string | null;
    related: RelatedItem[];
    reporter: string | null;
    proposal_id: string | null;
    created_at: string | null;
};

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
    const [pendingDismiss, setPendingDismiss] = useState<GapRow | null>(null);
    const [isRetrying, setIsRetrying] = useState(false);
    const [isDismissing, setIsDismissing] = useState(false);
    const visit = useFilterBarVisit();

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
            options: [
                'open',
                'converted',
                'dismissed',
                'answered',
                'resolved',
            ].map((status) => ({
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

    const proposeFromGap = (gap: GapRow): void => {
        const firstRelated = gap.related[0];

        setProposeTarget({
            mode: 'create',
            area: firstRelated ? firstRelated.path.split('/')[0] : null,
            title: gap.summary,
            gapReportId: gap.id,
        });
    };

    const columns: ColumnDef<GapRow>[] = [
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
                    {row.original.is_linked ? (
                        <span className="text-xs text-muted-foreground">
                            {t('brain.gaps.waitingForMerge')}
                        </span>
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
                            onClick={() => proposeFromGap(row.original)}
                        >
                            <FilePenLine className="size-3.5" />
                        </HeaderIconButton>
                        <HeaderIconButton
                            type="button"
                            variant="outline"
                            size="icon-sm"
                            className="text-destructive hover:text-destructive"
                            label={t('brain.gaps.dismiss')}
                            onClick={() => setPendingDismiss(row.original)}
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

            <ConfirmDestructiveDialog
                open={pendingDismiss !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setPendingDismiss(null);
                    }
                }}
                title={t('brain.gaps.confirmDismissTitle')}
                description={t('brain.gaps.confirmDismissDescription')}
                confirmLabel={t('brain.gaps.dismiss')}
                confirming={isDismissing}
                onConfirm={() => {
                    if (pendingDismiss === null) {
                        return;
                    }

                    setIsDismissing(true);
                    router.delete(gapsDestroy.url(pendingDismiss.id), {
                        preserveScroll: true,
                        onFinish: () => setIsDismissing(false),
                        onSuccess: () => setPendingDismiss(null),
                    });
                }}
            />
        </AppLayout>
    );
}
