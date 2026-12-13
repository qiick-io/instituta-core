import { Head, Link, usePage } from '@inertiajs/react';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { History } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ActivityViewTabs } from '@/components/activity/activity-view-tabs';
import { FilterBar } from '@/components/admin/filter-bar';
import type { FilterBarTimeRange } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { EmptyStatus } from '@/components/empty-status';
import {
    PageLayout,
    TablePaginationFooter,
    TablePanel,
    hasTablePaginationFooter,
    type TablePaginationState,
} from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { agentCalls, index as activityIndex } from '@/routes/activity';
import { show as explorerShow } from '@/routes/explorer';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import {
    activityTimeRangePresets,
    dateRangePreset,
    presetDateRange,
} from '@/lib/date-range';
import { defaultFilterValues, filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { formatDateTime } from '@/lib/format';
import type { BreadcrumbItem } from '@/types';

type PrincipalOption = {
    id: string;
    name: string;
};

type CallRow = {
    id: string;
    tool_or_endpoint: string;
    scope_type: string;
    scope_id: string;
    organisation_id: string | null;
    company_id: string | null;
    product_id: string | null;
    item_ids: string[];
    token_estimate: number | null;
    called_at: string | null;
    principal: { id: string; name: string } | null;
    api_key: {
        id: string;
        name: string;
        display_prefix: string;
    } | null;
    agent_session_id: string | null;
};

type Filters = {
    search: string;
    principal_id: string;
    api_key_id: string;
    agent_session_id: string;
    tool_or_endpoint: string;
    date_from: string;
    date_to: string;
};

type PaginatedCalls = {
    data: CallRow[];
    meta?: TablePaginationState & {
        from?: number | null;
        to?: number | null;
    };
    links?: TablePaginationState['links'];
    current_page?: number;
    last_page?: number;
    per_page?: number;
    total?: number;
    from?: number | null;
    to?: number | null;
};

type Props = {
    is_owner: boolean;
    calls: PaginatedCalls;
    principals: PrincipalOption[];
    tools: string[];
    filters: Filters;
};

function paginationMeta(calls: PaginatedCalls): TablePaginationState {
    if (calls.meta) {
        return {
            current_page: calls.meta.current_page,
            last_page: calls.meta.last_page,
            per_page: calls.meta.per_page,
            total: calls.meta.total,
            links: calls.meta.links ?? calls.links ?? [],
        };
    }

    return {
        current_page: calls.current_page ?? 1,
        last_page: calls.last_page ?? 1,
        per_page: calls.per_page ?? 20,
        total: calls.total ?? 0,
        links: calls.links ?? [],
    };
}

function displayValue(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return String(value);
}

/**
 * Agent calls (Activity tab): inspect contract_calls without content or secrets.
 */
export default function BrainSessionReplay({
    is_owner,
    calls,
    principals,
    tools,
    filters,
}: Props) {
    const returnFocus = useReturnFocus();
    const { t } = useTranslation();
    const accountTimeZone = usePage().props.auth.user?.timezone ?? null;
    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('activity.title'),
                href: activityIndex.url(),
            },
            {
                title: t('brain.sessionReplay.title'),
                href: agentCalls.url(),
            },
        ],
        [t],
    );
    const layoutProps = { breadcrumbs };
    const [search, setSearch] = useState(filters.search ?? '');
    const [selected, setSelected] = useState<CallRow | null>(null);
    const pagination = paginationMeta(calls);
    const visit = useFilterBarVisit();

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null });
        },
        [visit],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const sessionFilters: FilterDefinition[] = [
        {
            key: 'principal_id',
            label: t('brain.sessionReplay.filters.principal'),
            type: 'select',
            options: principals.map((principal) => ({
                value: principal.id,
                label: principal.name,
            })),
        },
        {
            key: 'tool_or_endpoint',
            label: t('brain.sessionReplay.filters.tool'),
            type: 'select',
            options: tools.map((tool) => ({ value: tool, label: tool })),
        },
        {
            key: 'api_key_id',
            label: t('brain.sessionReplay.fieldKey'),
            type: 'text',
            placeholder: t('brain.sessionReplay.fieldKey'),
        },
        {
            key: 'agent_session_id',
            label: t('brain.sessionReplay.fieldSession'),
            type: 'text',
            placeholder: t('brain.sessionReplay.fieldSession'),
        },
    ];

    const sessionFilterValues: FilterValues = {
        principal_id: filters.principal_id || undefined,
        tool_or_endpoint: filters.tool_or_endpoint || undefined,
        api_key_id: filters.api_key_id || undefined,
        agent_session_id: filters.agent_session_id || undefined,
    };

    const applyFilterValues = (next: FilterValues): void => {
        const params = filterValuesToParams(sessionFilters, next);

        visit({
            principal_id: params.principal_id ?? null,
            tool_or_endpoint: params.tool_or_endpoint ?? null,
            api_key_id: params.api_key_id ?? null,
            agent_session_id: params.agent_session_id ?? null,
        });
    };

    const timeRange: FilterBarTimeRange = {
        presets: activityTimeRangePresets(t),
        value: dateRangePreset(filters.date_from ?? '', filters.date_to ?? ''),
        // No dates is the default: any other range counts on Filters once it moves there.
        defaultValue: 'all',
        customRange: {
            from: filters.date_from ?? '',
            to: filters.date_to ?? '',
        },
        onPresetChange: (preset) => {
            const range = presetDateRange(preset);

            visit({
                date_from: range?.from ?? null,
                date_to: range?.to ?? null,
            });
        },
        onCustomRangeChange: (range) => {
            visit({
                date_from: range.from || null,
                date_to: range.to || null,
            });
        },
    };

    const apiKeyLabel = selected?.api_key
        ? `${selected.api_key.name} (${selected.api_key.display_prefix}…)`
        : '—';

    const scopeLabel = selected
        ? `${selected.scope_type}:${selected.scope_id}`
        : '—';

    const whenLabel = selected?.called_at
        ? formatDateTime(
              selected.called_at,
              undefined,
              undefined,
              accountTimeZone,
          )
        : '—';

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('brain.sessionReplay.title')} />
            <ActivityViewTabs view="agent-calls" />
            <PageLayout
                description={t('brain.sessionReplay.description')}
                filters={
                    is_owner ? (
                        <FilterBar
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.sessionReplay.searchPlaceholder',
                            )}
                            filters={sessionFilters}
                            values={sessionFilterValues}
                            onValuesChange={applyFilterValues}
                            timeRange={timeRange}
                            // Clear all: every filter back to its default and the search emptied in ONE visit.
                            onClearAll={() => {
                                setSearch('');
                                visit({
                                    ...filterValuesToParams(
                                        sessionFilters,
                                        defaultFilterValues(sessionFilters),
                                    ),
                                    search: null,
                                    date_from: null,
                                    date_to: null,
                                });
                            }}
                        />
                    ) : undefined
                }
            >
                {!is_owner ? (
                    <PageEmptyState
                        icon={History}
                        title={t('brain.sessionReplay.ownerOnly')}
                        description={t('brain.sessionReplay.description')}
                    />
                ) : (
                    <div className="space-y-4">
                        <TablePanel>
                            {calls.data.length === 0 ? (
                                <PageEmptyState
                                    icon={History}
                                    title={
                                        <EmptyStatus>
                                            {t('brain.sessionReplay.empty')}
                                        </EmptyStatus>
                                    }
                                    description={t('brain.sessionReplay.hint')}
                                    compact
                                    className="border-0"
                                />
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t(
                                                    'brain.sessionReplay.colWhen',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'brain.sessionReplay.colTool',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'brain.sessionReplay.colPrincipal',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'brain.sessionReplay.colScope',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[1%] text-right">
                                                {t(
                                                    'brain.sessionReplay.colActions',
                                                )}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {calls.data.map((call) => (
                                            <TableRow key={call.id}>
                                                <TableCell className="text-sm whitespace-nowrap text-muted-foreground">
                                                    {call.called_at
                                                        ? formatDateTime(
                                                              call.called_at,
                                                              undefined,
                                                              undefined,
                                                              accountTimeZone,
                                                          )
                                                        : '—'}
                                                </TableCell>
                                                <TableCell className="font-mono text-xs">
                                                    {call.tool_or_endpoint}
                                                </TableCell>
                                                <TableCell>
                                                    {call.principal?.name ??
                                                        '—'}
                                                </TableCell>
                                                <TableCell className="font-mono text-xs text-muted-foreground">
                                                    {call.scope_type}:
                                                    {call.scope_id}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setSelected(call)
                                                        }
                                                    >
                                                        {t(
                                                            'brain.sessionReplay.view',
                                                        )}
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                            {hasTablePaginationFooter(pagination) ? (
                                <TablePaginationFooter
                                    pagination={pagination}
                                />
                            ) : null}
                        </TablePanel>
                    </div>
                )}
            </PageLayout>

            <Sheet
                open={selected !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelected(null);
                    }
                }}
            >
                <SheetContent
                    onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                    onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                    side="right"
                    className="overflow-y-auto sm:max-w-lg"
                >
                    <SheetHeader>
                        <SheetTitle>
                            {t('brain.sessionReplay.detailTitle')}
                        </SheetTitle>
                        <SheetDescription>
                            {t('brain.sessionReplay.detailHint')}
                        </SheetDescription>
                    </SheetHeader>
                    {selected ? (
                        <dl className="grid gap-3 px-4 pb-4 text-sm break-all text-muted-foreground sm:grid-cols-2">
                            <div>
                                <dt className="font-medium text-foreground">
                                    {t('brain.sessionReplay.colTool')}
                                </dt>
                                <dd className="font-mono text-xs">
                                    {displayValue(selected.tool_or_endpoint)}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-medium text-foreground">
                                    {t('brain.sessionReplay.colScope')}
                                </dt>
                                <dd className="font-mono text-xs">
                                    {scopeLabel}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-medium text-foreground">
                                    {t('brain.sessionReplay.fieldKey')}
                                </dt>
                                <dd>{apiKeyLabel}</dd>
                            </div>
                            <div>
                                <dt className="font-medium text-foreground">
                                    {t('brain.sessionReplay.fieldSession')}
                                </dt>
                                <dd className="font-mono text-xs">
                                    {displayValue(selected.agent_session_id)}
                                </dd>
                            </div>
                            <div>
                                <dt className="font-medium text-foreground">
                                    {t('brain.sessionReplay.fieldTokens')}
                                </dt>
                                <dd>{displayValue(selected.token_estimate)}</dd>
                            </div>
                            <div>
                                <dt className="font-medium text-foreground">
                                    {t('brain.sessionReplay.colWhen')}
                                </dt>
                                <dd>{whenLabel}</dd>
                            </div>
                            <div className="sm:col-span-2">
                                <dt className="font-medium text-foreground">
                                    {t('brain.sessionReplay.fieldItemIds')}
                                </dt>
                                <dd className="font-mono text-xs break-all">
                                    {selected.item_ids.length > 0 ? (
                                        <ul className="flex flex-wrap gap-x-2 gap-y-1">
                                            {selected.item_ids.map((itemId) => (
                                                <li key={itemId}>
                                                    <Link
                                                        href={explorerShow.url(
                                                            itemId,
                                                        )}
                                                        className="text-foreground underline-offset-4 hover:underline"
                                                    >
                                                        {itemId}
                                                    </Link>
                                                </li>
                                            ))}
                                        </ul>
                                    ) : (
                                        '—'
                                    )}
                                </dd>
                            </div>
                        </dl>
                    ) : null}
                </SheetContent>
            </Sheet>
        </AppLayout>
    );
}
