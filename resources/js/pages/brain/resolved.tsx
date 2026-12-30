import { Head } from '@inertiajs/react';
import { ChevronDown, Boxes, KeyRound } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FilterBar } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { CheckActionPanel } from '@/components/brain/check-action-panel';
import { EmptyStatus } from '@/components/empty-status';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import { defaultFilterValues, filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { resolved } from '@/routes';

type ProductOption = {
    id: string;
    name: string;
    slug: string;
};

type Entry = {
    id: string;
    resolution_key: string;
    title: string;
    summary: string | null;
    visibility: string;
    origin: {
        scope_type: string;
        scope_id: string;
        path: string;
        commit: string | null;
    };
    overridden_for_product: boolean;
    policy_scope: 'fleet' | 'product' | null;
};

type AgentEntry = {
    resolution_key: string;
    title: string;
    summary: string | null;
    origin: string;
    visibility: string;
    overridden_for_product: boolean;
    policy_scope: 'fleet' | 'product' | null;
};

type Props = {
    hasPerimeter: boolean;
    products: ProductOption[];
    product_id: string | null;
    entries: Entry[];
    token_estimate: number;
    agent_view: AgentEntry[];
};

/** The server ignores `search`, so the shareable URL is its source of truth on mount. */
function initialSearchQuery(): string {
    if (typeof window === 'undefined') {
        return '';
    }

    return new URLSearchParams(window.location.search).get('search') ?? '';
}

export default function BrainResolved({
    hasPerimeter,
    products,
    product_id,
    entries,
    token_estimate,
    agent_view,
}: Props) {
    const { t } = useTranslation();
    const layoutProps = {
        breadcrumbs: [
            {
                title: t('brain.resolved.title'),
                href: resolved.url(),
            },
        ],
    };
    const [search, setSearch] = useState(initialSearchQuery);
    const [appliedSearch, setAppliedSearch] = useState(initialSearchQuery);
    const [agentMode, setAgentMode] = useState(false);
    const visit = useFilterBarVisit();

    const productFilters: FilterDefinition[] = [
        {
            key: 'product',
            label: t('brain.resolved.product'),
            type: 'select',
            options: products.map((product) => ({
                value: product.id,
                label: product.name,
            })),
        },
    ];

    const applyFilterValues = (next: FilterValues): void => {
        const params = filterValuesToParams(productFilters, next);

        visit({ product: params.product ?? null });
    };

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null });
            setAppliedSearch(value);
        },
        [visit],
    );

    useDebouncedServerSearch(search, appliedSearch, onDebouncedSearch);

    const needle = search.trim().toLowerCase();
    const filteredEntries = useMemo(() => {
        if (needle === '') {
            return entries;
        }

        return entries.filter((entry) =>
            [
                entry.resolution_key,
                entry.title,
                entry.summary ?? '',
                entry.origin.path,
            ].some((value) => value.toLowerCase().includes(needle)),
        );
    }, [entries, needle]);
    const filteredAgentView = useMemo(() => {
        if (needle === '') {
            return agent_view;
        }

        return agent_view.filter((entry) =>
            [
                entry.resolution_key,
                entry.title,
                entry.summary ?? '',
                entry.origin,
            ].some((value) => value.toLowerCase().includes(needle)),
        );
    }, [agent_view, needle]);

    const viewMenu = (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    aria-label={t('brain.resolved.viewLabel')}
                >
                    {t('brain.resolved.viewLabel')}
                    <ChevronDown
                        className="size-4 opacity-50"
                        aria-hidden="true"
                    />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-56">
                <DropdownMenuRadioGroup
                    value={agentMode ? 'agent' : 'table'}
                    onValueChange={(value) => setAgentMode(value === 'agent')}
                >
                    <DropdownMenuRadioItem value="table">
                        {t('brain.resolved.viewTable')}
                    </DropdownMenuRadioItem>
                    <DropdownMenuRadioItem value="agent">
                        {t('brain.resolved.agentToggle')}
                    </DropdownMenuRadioItem>
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('brain.resolved.title')} />
            <PageLayout
                description={
                    <>
                        {t('brain.resolved.description')}{' '}
                        <Badge variant="secondary">
                            {t('brain.resolved.tokens', {
                                count: token_estimate,
                            })}
                        </Badge>
                    </>
                }
                filters={
                    hasPerimeter && products.length > 0 ? (
                        <FilterBar
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.resolved.searchPlaceholder',
                            )}
                            filters={productFilters}
                            values={{ product: product_id ?? undefined }}
                            onValuesChange={applyFilterValues}
                            viewMenu={viewMenu}
                            // Clear all: every filter back to its default and the search emptied in ONE visit.
                            onClearAll={() => {
                                setSearch('');
                                visit({
                                    ...filterValuesToParams(
                                        productFilters,
                                        defaultFilterValues(productFilters),
                                    ),
                                    search: null,
                                });
                            }}
                        />
                    ) : null
                }
            >
                {hasPerimeter ? (
                    <CheckActionPanel productId={product_id} />
                ) : null}
                {!hasPerimeter ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.scope.none')}
                    </p>
                ) : products.length === 0 ? (
                    <PageEmptyState
                        icon={Boxes}
                        title={
                            <EmptyStatus>
                                {t('brain.resolved.noProducts')}
                            </EmptyStatus>
                        }
                        description={t('brain.resolved.description')}
                    />
                ) : agentMode ? (
                    <pre className="overflow-x-auto rounded-xl border border-sidebar-border/70 bg-muted/30 p-4 font-mono text-xs dark:border-sidebar-border">
                        {JSON.stringify(filteredAgentView, null, 2)}
                    </pre>
                ) : filteredEntries.length === 0 ? (
                    <PageEmptyState
                        icon={KeyRound}
                        title={
                            <EmptyStatus>
                                {t('brain.resolved.empty')}
                            </EmptyStatus>
                        }
                        description={t('brain.resolved.emptyDescription')}
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('brain.resolved.colKey')}
                                </TableHead>
                                <TableHead>
                                    {t('brain.resolved.colTitle')}
                                </TableHead>
                                <TableHead>
                                    {t('brain.resolved.colOrigin')}
                                </TableHead>
                                <TableHead>
                                    {t('brain.resolved.colPath')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {filteredEntries.map((entry) => (
                                <TableRow key={entry.id}>
                                    <TableCell className="font-mono text-xs">
                                        {entry.resolution_key}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-col gap-0.5">
                                            <span>{entry.title}</span>
                                            <Badge
                                                variant={
                                                    entry.overridden_for_product
                                                        ? 'outline'
                                                        : 'secondary'
                                                }
                                            >
                                                {entry.overridden_for_product
                                                    ? t(
                                                          'brain.resolved.overridden',
                                                      )
                                                    : t(
                                                          entry.policy_scope ===
                                                              'fleet'
                                                              ? 'brain.resolved.fleetWide'
                                                              : entry.policy_scope ===
                                                                      'product' ||
                                                                  entry.origin
                                                                      .scope_type ===
                                                                      'product'
                                                                ? 'brain.resolved.scopes.product'
                                                                : 'brain.resolved.inherited',
                                                      )}
                                            </Badge>
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {t(
                                            `brain.resolved.scopes.${entry.origin.scope_type}`,
                                            {
                                                defaultValue:
                                                    entry.origin.scope_type,
                                            },
                                        )}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs text-muted-foreground">
                                        {entry.origin.path}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </PageLayout>
        </AppLayout>
    );
}
