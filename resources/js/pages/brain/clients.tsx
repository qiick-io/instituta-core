import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router } from '@inertiajs/react';
import {
    Building2,
    Download,
    FolderOutput,
    Ellipsis,
    Pencil,
    Plus,
    Trash2,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import ClientEraseController from '@/actions/App/Http/Controllers/Brain/ClientEraseController';
import ClientExportController from '@/actions/App/Http/Controllers/Brain/ClientExportController';
import { TruncatedText } from '@/components/admin/truncated-text';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    ClientFormDrawer,
    type ClientFormRow,
} from '@/components/brain/client-form-drawer';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { update as scope } from '@/routes/scope';
import clientsRoutes from '@/routes/clients';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import { UserAvatar } from '@/components/admin/user-avatar';

type ClientProduct = {
    id: string;
    name: string;
    slug: string;
};

type ClientRow = {
    id: string;
    name: string;
    slug: string;
    logo_url: string | null;
    latest_export_id: string | null;
    latest_export_status: string | null;
    products: ClientProduct[];
};

type CompanyListRow = ClientRow & { isOwnCompany: boolean };

type Props = {
    is_owner: boolean;
    clients: ClientRow[];
    own_companies: ClientRow[];
    confirmed_download_url?: string | null;
};

function switchScope(scopeType: string, scopeId: string): void {
    router.post(
        scope.url(),
        {
            scope_type: scopeType,
            scope_id: scopeId,
        },
        { preserveScroll: true },
    );
}

/** The server ignores `search`, so the shareable URL is its source of truth on mount. */
function initialSearchQuery(): string {
    if (typeof window === 'undefined') {
        return '';
    }

    return new URLSearchParams(window.location.search).get('search') ?? '';
}

/**
 * Agency portal clients list: DataTable, create/edit drawer, erase confirm.
 */
export default function BrainClients({
    is_owner,
    clients,
    own_companies,
    confirmed_download_url,
}: Props) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(initialSearchQuery);
    // The server ignores `search`; track the last value written to the URL so the debounce
    // hook skips visits that would only repeat the current query.
    const [appliedSearch, setAppliedSearch] = useState(initialSearchQuery);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<ClientFormRow | null>(null);
    const [pendingErase, setPendingErase] = useState<ClientRow | null>(null);
    const [erasing, setErasing] = useState(false);

    useEffect(() => {
        if (confirmed_download_url) {
            window.location.assign(confirmed_download_url);
        }
    }, [confirmed_download_url]);

    const deepLink = useDrawerDeepLink({
        onEdit: (id) => {
            if (!is_owner) {
                return;
            }

            const row = clients.find((client) => client.id === id);

            if (!row) {
                return;
            }

            setEditing({
                id: row.id,
                name: row.name,
                slug: row.slug,
                logo_url: row.logo_url,
            });
            setDrawerOpen(true);
        },
        onNew: () => {
            if (!is_owner) {
                return;
            }

            setEditing(null);
            setDrawerOpen(true);
        },
    });

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('brain.clients.title'),
                href: clientsRoutes.index.url(),
            },
        ],
        [t],
    );

    const visit = useFilterBarVisit();

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null });
            setAppliedSearch(value);
        },
        [visit],
    );

    useDebouncedServerSearch(search, appliedSearch, onDebouncedSearch);

    const openCreate = (): void => {
        setEditing(null);
        setDrawerOpen(true);
        deepLink.syncNew();
    };

    const openEdit = (client: ClientRow): void => {
        if (!is_owner) {
            return;
        }

        setEditing({
            id: client.id,
            name: client.name,
            slug: client.slug,
            logo_url: client.logo_url,
        });
        setDrawerOpen(true);
        deepLink.syncEdit(client.id);
    };

    const handleDrawerOpenChange = (open: boolean): void => {
        if (open) {
            setDrawerOpen(true);

            return;
        }

        setDrawerOpen(false);
        setEditing(null);
        deepLink.syncClosed();
    };

    const filteredCompanies = useMemo(() => {
        const needle = search.trim().toLowerCase();
        const companies = [
            ...own_companies.map((company) => ({
                ...company,
                isOwnCompany: true,
            })),
            ...clients.map((client) => ({ ...client, isOwnCompany: false })),
        ];

        return companies.filter(
            (company) =>
                company.name.toLowerCase().includes(needle) ||
                company.slug.toLowerCase().includes(needle),
        );
    }, [clients, own_companies, search]);

    const hasActiveFilters = search.trim() !== '';
    const isListEmpty = filteredCompanies.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse =
        clients.length === 0 && own_companies.length === 0 && !hasActiveFilters;

    const layoutProps = {
        breadcrumbs,
        headerActions:
            is_owner && !isFirstUse ? (
                <Button type="button" onClick={openCreate}>
                    <Plus className="mr-1 size-4" />
                    {t('brain.clients.create')}
                </Button>
            ) : undefined,
    };

    const columns: ColumnDef<CompanyListRow>[] = [
        {
            id: 'client',
            header: t('brain.clients.colClient'),
            meta: { cellClassName: 'max-w-[16rem] font-medium' },
            cell: ({ row }) => (
                <Link
                    href={clientsRoutes.products.index.url(row.original.id)}
                    data-row-primary-action
                    className="flex min-w-0 items-center gap-2 rounded-sm focus-visible:outline-2 focus-visible:outline-ring"
                >
                    <UserAvatar
                        userId={row.original.id}
                        name={row.original.name}
                        imageUrl={row.original.logo_url}
                        size="sm"
                    />
                    <span className="flex min-w-0 flex-col gap-0.5">
                        <TruncatedText text={row.original.name} />
                        <span className="font-mono text-xs text-muted-foreground">
                            {row.original.slug}
                        </span>
                    </span>
                    {row.original.isOwnCompany ? (
                        <Badge variant="secondary">
                            {t('brain.scope.types.ownCompany')}
                        </Badge>
                    ) : null}
                </Link>
            ),
        },
        {
            id: 'products',
            header: t('brain.clients.colProducts'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.products.length === 0 ? (
                        <span className="text-sm text-muted-foreground">
                            {t('brain.clients.noProducts')}
                        </span>
                    ) : (
                        row.original.products.map((product) => (
                            <Badge key={product.id} variant="secondary">
                                {product.name}
                            </Badge>
                        ))
                    )}
                </div>
            ),
        },
        {
            id: 'actions',
            header: t('brain.clients.colActions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) => {
                const client = row.original;

                if (client.isOwnCompany) {
                    return null;
                }

                const canErase =
                    client.latest_export_id !== null &&
                    client.latest_export_status === 'exported';

                return (
                    <ButtonGroup
                        aria-label={t('brain.clients.colActions')}
                        className="ml-auto"
                    >
                        <HeaderIconButton
                            type="button"
                            variant="outline"
                            size="icon-sm"
                            label={t('brain.clients.export')}
                            onClick={() =>
                                router.post(
                                    ClientExportController.store.url(client.id),
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <FolderOutput className="size-3.5" />
                        </HeaderIconButton>
                        {client.latest_export_id ? (
                            <HeaderIconButton
                                variant="outline"
                                size="icon-sm"
                                label={t('brain.clients.downloadExport')}
                                asChild
                            >
                                <a
                                    href={ClientExportController.download.url({
                                        company: client.id,
                                        offboarding: client.latest_export_id,
                                    })}
                                >
                                    <Download className="size-3.5" />
                                </a>
                            </HeaderIconButton>
                        ) : null}
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger asChild>
                                <HeaderIconButton
                                    type="button"
                                    variant="outline"
                                    size="icon-sm"
                                    label={t('a11y.moreActions')}
                                >
                                    <Ellipsis className="size-3.5" />
                                </HeaderIconButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem
                                    onSelect={() => openEdit(client)}
                                >
                                    <Pencil aria-hidden="true" />
                                    {t('brain.clients.edit')}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() =>
                                        switchScope('company', client.id)
                                    }
                                >
                                    {t('brain.clients.switchClient')}
                                </DropdownMenuItem>
                                {client.products.map((product) => (
                                    <DropdownMenuItem
                                        key={product.id}
                                        onSelect={() =>
                                            switchScope('product', product.id)
                                        }
                                    >
                                        {t('brain.clients.switchProduct', {
                                            name: product.name,
                                        })}
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                        {canErase ? (
                            <HeaderIconButton
                                type="button"
                                variant="outline"
                                size="icon-sm"
                                className="text-destructive hover:text-destructive"
                                label={t('brain.clients.erase')}
                                onClick={() => setPendingErase(client)}
                            >
                                <Trash2 className="size-3.5" />
                            </HeaderIconButton>
                        ) : null}
                    </ButtonGroup>
                );
            },
        },
    ];

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('brain.clients.title')} />

            <Drawer
                direction="right"
                open={drawerOpen}
                onOpenChange={handleDrawerOpenChange}
            >
                <PageLayout
                    filters={
                        !is_owner ? undefined : (
                            <FilterBar
                                isDisabled={isFirstUse}
                                search={search}
                                onSearchChange={setSearch}
                                searchPlaceholder={t(
                                    'brain.clients.searchPlaceholder',
                                )}
                            />
                        )
                    }
                >
                    {!is_owner ? (
                        <p className="text-sm text-muted-foreground">
                            {t('brain.clients.ownerOnly')}
                        </p>
                    ) : isListEmpty && hasActiveFilters ? (
                        <FilterBarNoResults
                            onClearAll={() => {
                                setSearch('');
                                setAppliedSearch('');
                                visit({ search: null });
                            }}
                        />
                    ) : isListEmpty ? (
                        <PageEmptyState
                            icon={Building2}
                            title={t('emptyState.clients.title')}
                            description={t('emptyState.clients.description')}
                            action={
                                <Button type="button" onClick={openCreate}>
                                    <Plus className="size-4" />
                                    {t('emptyState.clients.cta')}
                                </Button>
                            }
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={filteredCompanies}
                            getRowId={(client) => client.id}
                        />
                    )}
                </PageLayout>

                {is_owner ? (
                    <ClientFormDrawer
                        editing={editing}
                        open={drawerOpen}
                        onCancel={() => handleDrawerOpenChange(false)}
                        onSuccess={() => {
                            setDrawerOpen(false);
                            setEditing(null);
                            deepLink.syncClosed();
                        }}
                    />
                ) : null}
            </Drawer>

            <ConfirmDestructiveDialog
                open={pendingErase !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingErase(null);
                    }
                }}
                title={t('brain.clients.confirm.eraseTitle', {
                    name: pendingErase?.name ?? '',
                })}
                description={t('brain.clients.confirm.eraseDescription')}
                confirmLabel={t('brain.clients.erase')}
                confirming={erasing}
                onConfirm={() => {
                    if (
                        pendingErase === null ||
                        pendingErase.latest_export_id === null
                    ) {
                        return;
                    }

                    setErasing(true);
                    router.post(
                        ClientEraseController.url({
                            company: pendingErase.id,
                            offboarding: pendingErase.latest_export_id,
                        }),
                        {},
                        {
                            preserveScroll: true,
                            onFinish: () => setErasing(false),
                            onSuccess: () => setPendingErase(null),
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
