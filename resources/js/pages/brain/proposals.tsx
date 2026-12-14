import type { ColumnDef } from '@tanstack/react-table';
import { Head, router } from '@inertiajs/react';
import { FilePenLine } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { PageLayout } from '@/components/layout/page-layout';
import { NativePublishingSettings } from '@/components/brain/native-publishing-settings';
import type { NativePublishingSettingsData } from '@/components/brain/native-publishing-settings';
import { NativeSourcePolicyRequests } from '@/components/brain/native-source-policy-requests';
import type { NativeSourcePolicyRequestData } from '@/components/brain/native-source-policy-requests';
import { Badge } from '@/components/ui/badge';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { defaultFilterValues, filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import proposalRoutes from '@/routes/review/proposals';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import { ReviewTabs } from '@/components/brain/review-tabs';
import { index as reviewIndex } from '@/routes/review';

type ProposalRow = {
    id: string;
    status: string;
    action: string;
    stable_key: string;
    title: string;
    path: string;
    area: string | null;
    materialisation_status: string | null;
    created_at: string | null;
};

type Props = {
    proposals: ProposalRow[];
    hasPerimeter: boolean;
    statusFilter: string;
    canDecide: boolean;
    nativePublishing: NativePublishingSettingsData | null;
    nativePolicyRequests: NativeSourcePolicyRequestData[];
    publishingScopeId: string | null;
};

/**
 * Write proposals index: status filter, DataTable, row opens the detail page.
 */
export default function BrainProposals({
    proposals,
    hasPerimeter,
    statusFilter,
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
    const visit = useFilterBarVisit();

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

    const filteredProposals = useMemo(() => {
        const needle = search.trim().toLowerCase();

        if (needle === '') {
            return proposals;
        }

        return proposals.filter(
            (proposal) =>
                proposal.title.toLowerCase().includes(needle) ||
                proposal.path.toLowerCase().includes(needle) ||
                proposal.stable_key.toLowerCase().includes(needle),
        );
    }, [proposals, search]);

    // A status other than the default is a filter too: the bar stays, so the user can go back (#364).
    const hasActiveFilters = search.trim() !== '' || statusFilter !== 'open';
    const isListEmpty = filteredProposals.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse = proposals.length === 0 && !hasActiveFilters;

    const columns: ColumnDef<ProposalRow>[] = [
        {
            id: 'title',
            header: t('brain.proposals.colTitle'),
            meta: { cellClassName: 'max-w-[16rem] font-medium' },
            cell: ({ row }) => <TruncatedText text={row.original.title} />,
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
            id: 'path',
            header: t('brain.proposals.colPath'),
            meta: { cellClassName: 'max-w-[14rem] font-mono text-xs' },
            cell: ({ row }) => <TruncatedText text={row.original.path} />,
        },
        {
            id: 'created',
            header: t('brain.proposals.colCreated'),
            meta: { cellClassName: 'text-sm text-muted-foreground' },
            cell: ({ row }) => row.original.created_at ?? '—',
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
                        data={filteredProposals}
                        getRowId={(proposal) => proposal.id}
                        onRowClick={(proposal) =>
                            router.visit(proposalRoutes.show.url(proposal.id))
                        }
                        getRowProps={() => ({ className: 'cursor-pointer' })}
                    />
                )}
            </PageLayout>
        </AppLayout>
    );
}
