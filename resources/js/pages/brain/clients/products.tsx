import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowRightLeft,
    Lightbulb,
    ListChecks,
    Package,
    Plus,
} from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { TruncatedText } from '@/components/admin/truncated-text';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    ProductFormDrawer,
    type ProductFormRow,
} from '@/components/brain/product-form-drawer';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { update as scope } from '@/routes/scope';
import clientsRoutes from '@/routes/clients';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import { UserAvatar } from '@/components/admin/user-avatar';
import { resolved } from '@/routes';
import { toast } from '@/lib/toast';
import type { AgentLessonSettings } from '@/components/brain/agent-lesson-fields';
import { AgentLessonSettingsDrawer } from '@/components/brain/agent-lesson-settings-drawer';

type ClientSummary = {
    id: string;
    name: string;
    slug: string;
};

type ProductRow = {
    id: string;
    name: string;
    slug: string;
    logo_url: string | null;
    inherits_from_parent: boolean;
};

type Props = {
    client: ClientSummary;
    products: ProductRow[];
    /** The lesson settings of the product in the `lessons` query. */
    agentLessons: AgentLessonSettings | null;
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
 * Products under one client company: DataTable and create/edit drawer.
 */
export default function BrainClientProducts({
    client,
    products,
    agentLessons,
}: Props) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(initialSearchQuery);
    // The server ignores `search`; track the last value written to the URL so the debounce
    // hook skips visits that would only repeat the current query.
    const [appliedSearch, setAppliedSearch] = useState(initialSearchQuery);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<ProductFormRow | null>(null);

    const deepLink = useDrawerDeepLink({
        onEdit: (id) => {
            const row = products.find((product) => product.id === id);

            if (!row) {
                return;
            }

            setEditing(row);
            setDrawerOpen(true);
        },
        onNew: () => {
            setEditing(null);
            setDrawerOpen(true);
        },
    });

    // The query decides which product the drawer shows. Closing hides it before the server answers.
    const [isLessonsHidden, setIsLessonsHidden] = useState(false);
    const visitLessons = useFilterBarVisit({ only: ['agentLessons'] });
    const closeLessons = (): void => {
        setIsLessonsHidden(true);
        visitLessons({ lessons: null });
    };

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('brain.clients.title'),
                href: clientsRoutes.index.url(),
            },
            {
                // The client has no page of its own: its products page is where its list row leads too.
                title: client.name,
                href: clientsRoutes.products.index.url(client.id),
            },
            {
                title: t('brain.clients.colProducts'),
                href: clientsRoutes.products.index.url(client.id),
            },
        ],
        [client.id, client.name, t],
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

    const openEdit = (product: ProductRow): void => {
        setEditing(product);
        setDrawerOpen(true);
        deepLink.syncEdit(product.id);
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

    const filteredProducts = useMemo(() => {
        const needle = search.trim().toLowerCase();

        if (needle === '') {
            return products;
        }

        return products.filter(
            (product) =>
                product.name.toLowerCase().includes(needle) ||
                product.slug.toLowerCase().includes(needle),
        );
    }, [products, search]);

    const hasActiveFilters = search.trim() !== '';
    const isListEmpty = filteredProducts.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse = products.length === 0 && !hasActiveFilters;

    const layoutProps = {
        breadcrumbs,
        headerActions: !isFirstUse ? (
            <Button type="button" onClick={openCreate}>
                <Plus className="mr-1 size-4" />
                {t('brain.products.create')}
            </Button>
        ) : undefined,
    };

    const columns: ColumnDef<ProductRow>[] = [
        {
            id: 'product',
            header: t('brain.products.colProduct'),
            meta: { cellClassName: 'max-w-[16rem] font-medium' },
            cell: ({ row }) => (
                <span className="flex min-w-0 items-center gap-2">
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
                </span>
            ),
        },
        {
            id: 'inherit',
            header: t('brain.products.colInherit'),
            cell: ({ row }) => (
                <Badge
                    variant={
                        row.original.inherits_from_parent
                            ? 'secondary'
                            : 'outline'
                    }
                >
                    {row.original.inherits_from_parent
                        ? t('brain.products.inheritsYes')
                        : t('brain.products.inheritsNo')}
                </Badge>
            ),
        },
        {
            id: 'actions',
            header: t('brain.products.colActions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) => (
                <ButtonGroup
                    aria-label={t('brain.products.colActions')}
                    className="ml-auto"
                >
                    <HeaderIconButton
                        variant="outline"
                        size="icon-sm"
                        label={t('brain.products.resolvedRules')}
                        asChild
                    >
                        <Link
                            href={resolved.url({
                                query: { product: row.original.id },
                            })}
                        >
                            <ListChecks className="size-3.5" />
                        </Link>
                    </HeaderIconButton>
                    <HeaderIconButton
                        variant="outline"
                        size="icon-sm"
                        type="button"
                        label={t('brain.products.agentLessons')}
                        aria-haspopup="dialog"
                        onClick={() => {
                            setIsLessonsHidden(false);
                            visitLessons({ lessons: row.original.id });
                        }}
                    >
                        <Lightbulb className="size-3.5" />
                    </HeaderIconButton>
                    <HeaderIconButton
                        type="button"
                        variant="outline"
                        size="icon-sm"
                        label={t('brain.products.switchProduct')}
                        onClick={() => switchScope('product', row.original.id)}
                    >
                        <ArrowRightLeft className="size-3.5" />
                    </HeaderIconButton>
                </ButtonGroup>
            ),
        },
    ];

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('brain.products.title', { client: client.name })} />

            <Drawer
                direction="right"
                open={drawerOpen}
                onOpenChange={handleDrawerOpenChange}
            >
                <PageLayout
                    filters={
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.products.searchPlaceholder',
                            )}
                        />
                    }
                >
                    {isListEmpty && hasActiveFilters ? (
                        <FilterBarNoResults
                            onClearAll={() => {
                                setSearch('');
                                setAppliedSearch('');
                                visit({ search: null });
                            }}
                        />
                    ) : isListEmpty ? (
                        <PageEmptyState
                            icon={Package}
                            title={t('emptyState.products.title')}
                            description={t('emptyState.products.description')}
                            action={
                                <Button type="button" onClick={openCreate}>
                                    <Plus className="size-4" />
                                    {t('emptyState.products.cta')}
                                </Button>
                            }
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={filteredProducts}
                            getRowId={(product) => product.id}
                            onRowClick={openEdit}
                            getRowProps={() => ({
                                className: 'cursor-pointer',
                            })}
                        />
                    )}
                </PageLayout>

                <ProductFormDrawer
                    clientId={client.id}
                    clientName={client.name}
                    editing={editing}
                    open={drawerOpen}
                    onCancel={() => handleDrawerOpenChange(false)}
                    onSuccess={() => {
                        setDrawerOpen(false);
                        setEditing(null);
                        deepLink.syncClosed();
                    }}
                />
            </Drawer>

            <Drawer
                direction="right"
                open={agentLessons !== null && !isLessonsHidden}
                onOpenChange={(open) => !open && closeLessons()}
            >
                {agentLessons !== null && (
                    <AgentLessonSettingsDrawer
                        key={agentLessons.scope.id}
                        lessons={agentLessons}
                        onCancel={closeLessons}
                        onSuccess={() => {
                            closeLessons();
                            toast.success(t('common.saved'));
                        }}
                    />
                )}
            </Drawer>
        </AppLayout>
    );
}
