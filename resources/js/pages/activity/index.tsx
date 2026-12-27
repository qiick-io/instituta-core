import type { ColumnDef } from '@tanstack/react-table';
import { Head, usePage } from '@inertiajs/react';
import { ClipboardList, Download, SearchX } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ActivityViewTabs } from '@/components/activity/activity-view-tabs';
import {
    DataTable,
    dataTableExpandColumn,
} from '@/components/admin/data-table';
import { FilterBar } from '@/components/admin/filter-bar';
import type { FilterBarTimeRange } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { EmptyStatus } from '@/components/empty-status';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import {
    activityTimeRangePresets,
    dateRangePreset,
    presetDateRange,
} from '@/lib/date-range';
import { defaultFilterValues, filterValuesToParams } from '@/lib/filter-bar';
import { formatDateTime } from '@/lib/format';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import type { BreadcrumbItem, Paginated } from '@/types';
import {
    exportMethod as activityExport,
    index as activityIndex,
} from '@/routes/activity';
import AppLayout from '@/layouts/app-layout';

type CauserOption = {
    id: number;
    name: string;
    email: string;
};

type ActivityRow = {
    id: number;
    event: string | null;
    description: string | null;
    log_name: string | null;
    created_at: string | null;
    causer: { id: number; name: string; email: string } | null;
    subject: { type: string; id: string | number; label: string } | null;
    changes: Record<string, unknown>;
    properties: {
        ip: string | null;
        user_agent: string | null;
        meta: Record<string, unknown>;
    };
};

type Filters = {
    search: string;
    user_ids?: number[];
    causer_id: number | null;
    event: string;
    log_name: string;
    date_from: string;
    date_to: string;
    subject_type: string;
    subject_id: string;
};

function selectedUserIds(filters: Filters): string[] {
    if (Array.isArray(filters.user_ids) && filters.user_ids.length > 0) {
        return filters.user_ids.map(String);
    }

    if (filters.causer_id !== null && filters.causer_id !== undefined) {
        return [String(filters.causer_id)];
    }

    return [];
}

type Props = {
    is_owner: boolean;
    activityLogs: LaravelPaginated<ActivityRow> | Paginated<ActivityRow>;
    causers: CauserOption[];
    events: string[];
    logNames: string[];
    filters: Filters;
    retention_days: number;
    exportRowLimit?: number;
};

/**
 * Organisation-owner Activity (audit) log: list-page chrome with filters and
 * expandable row details. Route stays `/activity` (product audit surface).
 * Pattern copied from excubia-app / externa-core `admin/activity-logs`.
 */
export default function ActivityIndex({
    is_owner,
    activityLogs: activityLogsProp,
    causers,
    events,
    logNames,
    filters,
    retention_days,
    exportRowLimit = 10000,
}: Props) {
    const { t } = useTranslation();
    const accountTimeZone = usePage().props.auth.user?.timezone ?? null;
    const activityLogs = normalizePaginated(activityLogsProp);
    const [search, setSearch] = useState(filters.search ?? '');

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('activity.title'),
                href: activityIndex.url(),
            },
        ],
        [t],
    );

    const visit = useFilterBarVisit();

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null });
        },
        [visit],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const clearFilters = (): void => {
        setSearch('');
        visit({
            search: null,
            user_ids: null,
            causer_id: null,
            event: null,
            log_name: null,
            date_from: null,
            date_to: null,
            subject_type: null,
            subject_id: null,
        });
    };

    const formatDate = (value: string | null): string =>
        value
            ? formatDateTime(value, undefined, undefined, accountTimeZone)
            : '—';

    /**
     * Translate event-key descriptions and fixed descriptions stored by older writers.
     */
    const descriptionLabel = (row: ActivityRow): string => {
        if (!row.description) {
            return '—';
        }

        const isIdentityConfirmation =
            row.event === 'identity_confirmation' &&
            row.description === 'Identity confirmation';
        const isSourcePolicyDecision =
            (row.event === 'source.policy_applied' ||
                row.event === 'source.policy_rejected') &&
            row.description === 'source.policy_decided';

        if (
            row.event === null ||
            (row.description !== row.event &&
                !isIdentityConfirmation &&
                !isSourcePolicyDecision)
        ) {
            return row.description;
        }

        const count = row.properties.meta.count;

        return t(`activity.descriptions.${row.event}`, {
            count: typeof count === 'number' ? count : undefined,
            defaultValue: eventLabel(row.event),
        });
    };

    const eventLabel = (eventName: string | null | undefined): string => {
        if (!eventName) {
            return '—';
        }

        return t(`activity.events.${eventName}`, {
            defaultValue: eventName,
        });
    };

    const logNameLabel = (name: string): string =>
        t(`activity.logs.${name}`, { defaultValue: name });

    const activityFilters: FilterDefinition[] = [
        {
            key: 'user_ids',
            label: t('activity.filters.causer'),
            type: 'multiSelect',
            options: causers.map((causer) => ({
                value: String(causer.id),
                label: causer.name,
            })),
        },
        {
            key: 'event',
            label: t('activity.filters.event'),
            type: 'select',
            options: events.map((eventName) => ({
                value: eventName,
                label: eventLabel(eventName),
            })),
        },
        {
            key: 'log_name',
            label: t('activity.filters.logName'),
            type: 'select',
            options: logNames.map((name) => ({
                value: name,
                label: logNameLabel(name),
            })),
        },
    ];

    const activityFilterValues: FilterValues = {
        user_ids: selectedUserIds(filters),
        event: filters.event || undefined,
        log_name: filters.log_name || undefined,
    };

    const applyFilterValues = (next: FilterValues): void => {
        const params = filterValuesToParams(activityFilters, next);

        visit({
            user_ids: params.user_ids ?? null,
            causer_id: null,
            event: params.event ?? null,
            log_name: params.log_name ?? null,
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

    const renderChanges = (row: ActivityRow): string => {
        const hasChanges = row.changes && Object.keys(row.changes).length > 0;
        const meta = row.properties?.meta ?? {};
        const hasMeta = Object.keys(meta).length > 0;

        if (!hasChanges && !hasMeta) {
            return t('activity.noChanges');
        }

        if (hasChanges && hasMeta) {
            return JSON.stringify({ changes: row.changes, meta }, null, 2);
        }

        return JSON.stringify(hasChanges ? row.changes : meta, null, 2);
    };

    const hasActiveFilters =
        search.trim() !== '' ||
        selectedUserIds(filters).length > 0 ||
        (filters.event ?? '') !== '' ||
        (filters.log_name ?? '') !== '' ||
        (filters.date_from ?? '') !== '' ||
        (filters.date_to ?? '') !== '';

    const rows = activityLogs.data ?? [];
    const isListEmpty = rows.length === 0;
    const hideListChrome = !is_owner;

    const exportHref = useCallback(
        (format: 'csv' | 'json') =>
            activityExport.url({
                query: {
                    format,
                    search: search || undefined,
                    user_ids:
                        selectedUserIds(filters).length > 0
                            ? selectedUserIds(filters).join(',')
                            : undefined,
                    event: filters.event || undefined,
                    log_name: filters.log_name || undefined,
                    date_from: filters.date_from || undefined,
                    date_to: filters.date_to || undefined,
                },
            }),
        [filters, search],
    );

    const columns: ColumnDef<ActivityRow>[] = [
        dataTableExpandColumn<ActivityRow>({
            expandLabel: t('activity.expand'),
            collapseLabel: t('activity.collapse'),
        }),
        {
            id: 'created_at',
            header: t('activity.colWhen'),
            meta: { cellClassName: 'text-sm whitespace-nowrap tabular-nums' },
            cell: ({ row }) => formatDate(row.original.created_at),
        },
        {
            id: 'user',
            header: t('activity.colCauser'),
            cell: ({ row }) =>
                row.original.causer ? (
                    <div className="text-sm">
                        <div>{row.original.causer.name}</div>
                        <div className="text-xs text-muted-foreground">
                            {row.original.causer.email}
                        </div>
                    </div>
                ) : (
                    <span className="text-sm text-muted-foreground">
                        {t('activity.system')}
                    </span>
                ),
        },
        {
            id: 'action',
            header: t('activity.colEvent'),
            cell: ({ row }) => (
                <Badge variant="secondary">
                    {eventLabel(row.original.event)}
                </Badge>
            ),
        },
        {
            id: 'description',
            header: t('activity.colDescription'),
            meta: { cellClassName: 'max-w-xs text-sm' },
            cell: ({ row }) => (
                <TruncatedText text={descriptionLabel(row.original)} />
            ),
        },
        {
            id: 'subject',
            header: t('activity.colSubject'),
            meta: { cellClassName: 'text-sm' },
            cell: ({ row }) =>
                row.original.subject ? (
                    <>
                        {row.original.subject.type} {row.original.subject.label}
                    </>
                ) : (
                    '—'
                ),
        },
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                is_owner ? (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button type="button" variant="outline" size="sm">
                                <Download className="size-3.5" />
                                {t('common.export')}
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuLabel>
                                {t('activity.exportHint', {
                                    limit: exportRowLimit,
                                })}
                            </DropdownMenuLabel>
                            <DropdownMenuItem asChild>
                                <a href={exportHref('json')}>
                                    {t('activity.exportJson')}
                                </a>
                            </DropdownMenuItem>
                            <DropdownMenuItem asChild>
                                <a href={exportHref('csv')}>
                                    {t('activity.exportCsv')}
                                </a>
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                ) : undefined
            }
        >
            <Head title={t('activity.title')} />
            <ActivityViewTabs view="audit-log" />
            <PageLayout
                description={t('activity.description', {
                    days: retention_days,
                })}
                filters={
                    hideListChrome ? undefined : (
                        <FilterBar
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t('activity.searchPlaceholder')}
                            filters={activityFilters}
                            values={activityFilterValues}
                            onValuesChange={applyFilterValues}
                            timeRange={timeRange}
                            // Clear all: every filter back to its default and the search emptied in ONE visit.
                            onClearAll={() => {
                                setSearch('');
                                visit({
                                    ...filterValuesToParams(
                                        activityFilters,
                                        defaultFilterValues(activityFilters),
                                    ),
                                    search: null,
                                    user_ids: null,
                                    causer_id: null,
                                    date_from: null,
                                    date_to: null,
                                });
                            }}
                        />
                    )
                }
            >
                {!is_owner ? (
                    <p className="text-sm text-muted-foreground">
                        {t('activity.ownerOnly')}
                    </p>
                ) : isListEmpty ? (
                    <PageEmptyState
                        icon={hasActiveFilters ? SearchX : ClipboardList}
                        title={
                            <EmptyStatus>
                                {hasActiveFilters
                                    ? t('emptyState.activity.filteredTitle')
                                    : t('emptyState.activity.title')}
                            </EmptyStatus>
                        }
                        description={
                            hasActiveFilters
                                ? t('emptyState.activity.filteredDescription')
                                : t('emptyState.activity.description')
                        }
                        action={
                            hasActiveFilters ? (
                                <Button type="button" onClick={clearFilters}>
                                    {t('common.clearFilters')}
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <DataTable
                        columns={columns}
                        data={rows}
                        getRowId={(row) => String(row.id)}
                        pagination={activityLogs}
                        renderExpandedRow={(row) => (
                            <div className="space-y-3 py-2">
                                <div className="grid gap-2 text-sm sm:grid-cols-2">
                                    <div>
                                        <span className="text-muted-foreground">
                                            {t('activity.colLog')}:
                                        </span>{' '}
                                        {logNameLabel(
                                            row.log_name ?? 'default',
                                        )}
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            {t('activity.ip')}:
                                        </span>{' '}
                                        {row.properties.ip ?? '—'}
                                    </div>
                                </div>
                                <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs">
                                    {renderChanges(row)}
                                </pre>
                            </div>
                        )}
                        emptyState={
                            <span className="text-muted-foreground">
                                {t('activity.empty')}
                            </span>
                        }
                    />
                )}
            </PageLayout>
        </AppLayout>
    );
}
