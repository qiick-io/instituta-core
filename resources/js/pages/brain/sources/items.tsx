import { Head, Link } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { FileText } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import SourceItemsController from '@/actions/App/Http/Controllers/Brain/SourceItemsController';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { PageLayout } from '@/components/layout/page-layout';
import { useDebouncedSearch } from '@/hooks/use-debounced-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { normalizePaginated } from '@/lib/pagination';
import { show as explorerShow } from '@/routes/explorer';
import { edit as editProfile } from '@/routes/profile';
import { index as repositoriesIndex } from '@/routes/repositories';
import type { Paginated } from '@/types/admin';

type SourceItemRow = {
    id: string;
    title: string;
    path: string;
};

/** Source contents in the current perimeter, with a breadcrumb back to Sources. */
export default function SourceItems({
    source,
    items,
    search: initialSearch,
}: {
    source: { id: string; name: string };
    items: Paginated<SourceItemRow>;
    search: string;
}) {
    const { t } = useTranslation();
    const pagination = normalizePaginated(items);
    const visit = useFilterBarVisit();
    const { search, setSearch } = useDebouncedSearch(
        (value, signal) => visit({ search: value }, signal),
        { initialSearch },
    );
    const isFirstUse = pagination.total === 0 && initialSearch === '';
    const columns: ColumnDef<SourceItemRow>[] = [
        {
            id: 'name',
            header: t('common.name'),
            cell: ({ row: { original: item } }) => (
                <Link
                    href={explorerShow.url(item.id)}
                    data-row-primary-action
                    className="inline-flex min-h-6 max-w-full items-center rounded-sm font-medium hover:underline focus-visible:outline-2 focus-visible:outline-ring"
                >
                    <TruncatedText text={item.title || item.path} />
                </Link>
            ),
        },
        {
            accessorKey: 'path',
            header: t('brain.sourceItems.path'),
            cell: ({ row }) => <TruncatedText text={row.original.path} />,
        },
    ];

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                {
                    title: t('settingsNavigation.items.repositories'),
                    href: repositoriesIndex.url(),
                },
                {
                    title: source.name,
                    href: SourceItemsController.url(source.id),
                },
            ]}
        >
            <Head title={source.name} />
            <SettingsLayout wide>
                <PageLayout
                    filters={
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.explorer.searchPlaceholder',
                            )}
                        />
                    }
                >
                    {isFirstUse ? (
                        <PageEmptyState
                            icon={FileText}
                            title={t('brain.sourceItems.emptyTitle')}
                            description={t(
                                'brain.sourceItems.emptyDescription',
                            )}
                        />
                    ) : pagination.total === 0 ? (
                        <FilterBarNoResults onClearAll={() => setSearch('')} />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={pagination.data}
                            pagination={pagination}
                            getRowId={(item) => item.id}
                        />
                    )}
                </PageLayout>
            </SettingsLayout>
        </AppLayout>
    );
}
