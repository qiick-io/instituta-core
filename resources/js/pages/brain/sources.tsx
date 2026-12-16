import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router } from '@inertiajs/react';
import { Database, Ellipsis, Pencil, RefreshCw, Trash2 } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableExpandColumn,
} from '@/components/admin/data-table';
import SourceSyncController from '@/actions/App/Http/Controllers/Brain/SourceSyncController';
import SourceItemsController from '@/actions/App/Http/Controllers/Brain/SourceItemsController';
import SourcesController from '@/actions/App/Http/Controllers/Brain/SourcesController';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { TruncatedText } from '@/components/admin/truncated-text';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    SourceFormDrawer,
    type SourceCreationOptions,
    type SourceFormRow,
    type SourceGitCredentialOption,
} from '@/components/brain/source-form-drawer';
import {
    SourceTrustDrawer,
    type SourceTrustRow,
} from '@/components/brain/source-trust-section';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import {
    AddSourceDrawer,
    type SourceReconnect,
} from '@/components/brain/add-source-drawer';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import type { SourcePersonalDataRow } from '@/components/brain/source-personal-data-section';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import {
    isSourceSyncActive,
    useSourceSyncPoll,
} from '@/hooks/use-source-sync-poll';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { useAddSource } from '@/components/brain/add-source';
import {
    FirstSourceSyncStatus,
    isFirstSourceSyncDismissed,
    type FirstSourceSync,
} from '@/components/brain/first-source-sync-status';
import {
    GitCredentialsSection,
    type GitCredentialRow,
} from '@/components/settings/git-credentials-section';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { index as repositoriesIndex } from '@/routes/repositories';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProfile } from '@/routes/profile';
import Heading from '@/components/heading';
import { formatRelativeTime } from '@/lib/relative-time';

type SourceRow = SourceFormRow &
    SourcePersonalDataRow &
    SourceTrustRow & {
        sync_status: string;
        last_synced_commit: string | null;
        last_synced_at: string | null;
        last_sync_report: Record<string, unknown> | null;
        has_webhook: boolean;
    };

type Props = {
    sources: SourceRow[];
    sourceCreation: SourceCreationOptions | null;
    connections: GitCredentialRow[];
    activeTab: 'sources' | 'connections';
    firstSync: FirstSourceSync | null;
    hasPerimeter: boolean;
    /** Owners add, edit, sync and remove sources (#201). */
    canManage: boolean;
    gitCredentials: SourceGitCredentialOption[];
    canManageGitCredentials: boolean;
    allowedHosts: string[];
};

function sourceNeedsCredential(source: SourceRow): boolean {
    return (
        source.sync_status === 'failed' &&
        source.last_sync_report?.reason === 'auth_required'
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
 * Ingest sources list with sync status and expandable last report. Owners manage sources from
 * here (#201): add / edit in a drawer, sync now, remove with confirmation.
 */
export default function BrainSources({
    sources,
    sourceCreation,
    connections,
    activeTab,
    firstSync,
    hasPerimeter,
    canManage,
    gitCredentials,
    canManageGitCredentials,
    allowedHosts,
}: Props) {
    const { t, i18n } = useTranslation();
    const [search, setSearch] = useState(initialSearchQuery);
    // The server ignores `search`; track the last value written to the URL so the debounce
    // hook skips visits that would only repeat the current query.
    const [appliedSearch, setAppliedSearch] = useState(initialSearchQuery);
    const addSource = useAddSource(sourceCreation, null);
    const [isDrawerOpen, setIsDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<SourceRow | null>(null);
    const trustRow =
        sources.find((source) => source.id === editing?.id) ?? null;
    const [pendingRemoval, setPendingRemoval] = useState<SourceRow | null>(
        null,
    );
    const [isRemoving, setIsRemoving] = useState(false);
    const [reconnecting, setReconnecting] = useState<SourceReconnect | null>(
        null,
    );
    const openEdit = (source: SourceRow): void => {
        if (source.provider === 'native') {
            return;
        }

        setEditing(source);
        setIsDrawerOpen(true);
    };

    const closeDrawer = (): void => {
        setIsDrawerOpen(false);
        setEditing(null);
    };

    const openReconnect = (source: SourceRow): void => {
        if (
            source.remote_url &&
            (source.provider === 'github' || source.provider === 'git')
        ) {
            closeDrawer();
            setReconnecting({
                id: source.id,
                provider: source.provider,
                remoteUrl: source.remote_url,
            });
        }
    };

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            { title: t('settingsNavigation.title'), href: editProfile() },
            {
                title: t('settingsNavigation.items.repositories'),
                href: repositoriesIndex.url(),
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

    const primaryAction = addSource.action;
    useDrawerDeepLink({
        onEdit: (id) => {
            const source = sources.find((row) => row.id === id);
            if (source) {
                openEdit(source);
            }
        },
    });

    const reconnectLink = useDrawerDeepLink({
        editParam: 'reconnect',
        onEdit: (id) => {
            const source = sources.find((row) => row.id === id);
            if (source && canManage) {
                openReconnect(source);
            }
        },
    });
    const layoutProps = { breadcrumbs };

    const filteredSources = useMemo(() => {
        const needle = search.trim().toLowerCase();

        if (needle === '') {
            return sources;
        }

        return sources.filter(
            (source) =>
                source.name.toLowerCase().includes(needle) ||
                source.provider.toLowerCase().includes(needle) ||
                source.sync_status.toLowerCase().includes(needle),
        );
    }, [sources, search]);

    useSourceSyncPoll(
        activeTab === 'sources' &&
            (filteredSources.some((source) =>
                isSourceSyncActive(source.sync_status),
            ) ||
                (firstSync !== null &&
                    isSourceSyncActive(firstSync.status) &&
                    !isFirstSourceSyncDismissed(firstSync.id))),
        ['sources', 'firstSync'],
    );

    const hasActiveFilters = search.trim() !== '';
    const isListEmpty = filteredSources.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse = sources.length === 0 && !hasActiveFilters;
    const hasExpandableReport = filteredSources.some(
        (source) => source.last_sync_report !== null,
    );

    const columns: ColumnDef<SourceRow>[] = [
        ...(hasExpandableReport
            ? [
                  dataTableExpandColumn<SourceRow>({
                      expandLabel: t('brain.sources.showReport'),
                      collapseLabel: t('brain.sources.hideReport'),
                  }),
              ]
            : []),
        {
            id: 'name',
            header: t('brain.sources.colName'),
            meta: { cellClassName: 'max-w-[14rem] font-medium' },
            cell: ({ row }) => (
                <Link
                    href={SourceItemsController.url(row.original.id)}
                    data-row-primary-action
                    className="inline-flex min-h-6 max-w-full items-center rounded-sm hover:underline focus-visible:outline-2 focus-visible:outline-ring"
                >
                    <TruncatedText text={row.original.name} />
                </Link>
            ),
        },
        {
            id: 'status',
            header: t('brain.sources.colStatus'),
            cell: ({ row }) => (
                <div className="space-y-1">
                    <Badge
                        role="status"
                        variant={
                            row.original.sync_status === 'failed'
                                ? 'destructive'
                                : row.original.sync_status === 'ok'
                                  ? 'success'
                                  : 'secondary'
                        }
                    >
                        {isSourceSyncActive(row.original.sync_status) ? (
                            <Spinner aria-hidden="true" />
                        ) : null}
                        {t(`brain.sources.status.${row.original.sync_status}`, {
                            defaultValue: row.original.sync_status,
                        })}
                    </Badge>
                    {sourceNeedsCredential(row.original) ? (
                        <p className="text-sm text-muted-foreground">
                            {t('brain.sources.firstSync.failure.auth')}
                        </p>
                    ) : null}
                </div>
            ),
        },
        {
            id: 'trust',
            header: t('brain.sources.trust.title'),
            cell: ({ row }) =>
                t(`brain.sources.trust.levels.${row.original.trust_level}`),
        },
        {
            id: 'personal-data',
            header: t('brain.sources.wizard.personalData'),
            cell: ({ row }) =>
                row.original.allows_personal_data === null
                    ? t('brain.sources.wizard.notAvailable')
                    : t(
                          row.original.allows_personal_data
                              ? 'brain.sources.wizard.personalDataIncluded'
                              : 'brain.sources.wizard.personalDataSkipped',
                      ),
        },
        {
            id: 'connection',
            header: t('gitCredentials.columns.name'),
            cell: ({ row }) =>
                gitCredentials.find(
                    (credential) =>
                        credential.id === row.original.git_credential_id,
                )?.name ?? t('brain.sources.wizard.notAvailable'),
        },
        {
            id: 'synced',
            header: t('brain.sources.colSynced'),
            meta: { cellClassName: 'text-sm text-muted-foreground' },
            cell: ({ row }) =>
                row.original.last_synced_at === null
                    ? '—'
                    : formatRelativeTime(
                          Date.parse(row.original.last_synced_at) / 1000,
                          i18n.language,
                      ),
        },
        {
            id: 'actions',
            size: 96,
            header: t('brain.sources.colActions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) =>
                row.original.provider === 'native' ? null : (
                    <ButtonGroup className="justify-end">
                        {canManage ? (
                            <HeaderIconButton
                                type="button"
                                variant="outline"
                                size="icon-sm"
                                label={t(
                                    sourceNeedsCredential(row.original)
                                        ? 'brain.sources.firstSync.reconnect'
                                        : 'brain.sources.syncNow',
                                )}
                                disabled={isSourceSyncActive(
                                    row.original.sync_status,
                                )}
                                onClick={() => {
                                    if (sourceNeedsCredential(row.original)) {
                                        openReconnect(row.original);
                                    } else {
                                        router.post(
                                            SourceSyncController.url(
                                                row.original.id,
                                            ),
                                            {},
                                            { preserveScroll: true },
                                        );
                                    }
                                }}
                            >
                                <RefreshCw className="size-3.5" />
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
                                    <Ellipsis aria-hidden="true" />
                                </HeaderIconButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem
                                    onSelect={() => openEdit(row.original)}
                                >
                                    {canManage ? (
                                        <Pencil aria-hidden="true" />
                                    ) : null}
                                    {t(
                                        canManage
                                            ? 'brain.sources.edit'
                                            : 'brain.sources.trust.title',
                                    )}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        {canManage ? (
                            <HeaderIconButton
                                type="button"
                                variant="outline"
                                size="icon-sm"
                                className="text-destructive hover:text-destructive"
                                label={t('brain.sources.remove')}
                                onClick={() => setPendingRemoval(row.original)}
                            >
                                <Trash2 className="size-3.5" />
                            </HeaderIconButton>
                        ) : null}
                    </ButtonGroup>
                ),
        },
    ];

    return (
        <AppLayout {...layoutProps} headerActions={primaryAction}>
            <Head title={t('settingsNavigation.items.repositories')} />
            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.repositories')}
                    description={t('brain.sources.description')}
                />
                <Tabs
                    value={activeTab}
                    activationMode="manual"
                    onValueChange={(tab) =>
                        router.get(
                            repositoriesIndex.url({
                                query: tab === 'connections' ? { tab } : {},
                            }),
                        )
                    }
                >
                    {canManageGitCredentials ? (
                        <TabsList
                            variant="line"
                            aria-label={t('brain.sources.wizard.tabs')}
                        >
                            <TabsTrigger value="sources">
                                {t('settingsNavigation.items.repositories')}
                            </TabsTrigger>
                            <TabsTrigger value="connections">
                                {t('brain.sources.wizard.connections')}
                            </TabsTrigger>
                        </TabsList>
                    ) : null}
                    <TabsContent value="connections">
                        <GitCredentialsSection
                            credentials={connections}
                            allowedHosts={allowedHosts}
                            hasOrganisation={hasPerimeter}
                            canAddSource={canManage}
                            sourceNames={sources}
                        />
                    </TabsContent>
                    <TabsContent value="sources">
                        {firstSync ? (
                            <FirstSourceSyncStatus
                                key={firstSync.id}
                                sync={firstSync}
                                contentProps={[]}
                                shouldPoll={false}
                            />
                        ) : null}
                        <PageLayout
                            className="p-0"
                            filters={
                                !hasPerimeter ? undefined : (
                                    <FilterBar
                                        isDisabled={isFirstUse}
                                        search={search}
                                        onSearchChange={setSearch}
                                        searchPlaceholder={t(
                                            'brain.sources.searchPlaceholder',
                                        )}
                                    />
                                )
                            }
                        >
                            {!hasPerimeter ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('brain.scope.none')}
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
                                    icon={Database}
                                    title={t('emptyState.sources.title')}
                                    description={t(
                                        'emptyState.sources.description',
                                    )}
                                />
                            ) : (
                                <DataTable
                                    columns={columns}
                                    data={filteredSources}
                                    getRowId={(source) => source.id}
                                    columnPinning={{
                                        left: hasExpandableReport
                                            ? ['expand', 'name']
                                            : ['name'],
                                        right: ['actions'],
                                    }}
                                    renderExpandedRow={
                                        hasExpandableReport
                                            ? (source) =>
                                                  source.last_sync_report ? (
                                                      <div className="space-y-2">
                                                          <pre className="max-w-3xl overflow-x-auto rounded-md bg-muted/40 p-2 font-mono text-xs">
                                                              {JSON.stringify(
                                                                  source.last_sync_report,
                                                                  null,
                                                                  2,
                                                              )}
                                                          </pre>
                                                      </div>
                                                  ) : null
                                            : undefined
                                    }
                                />
                            )}
                        </PageLayout>
                    </TabsContent>
                </Tabs>
            </SettingsLayout>

            {addSource.drawer}
            {canManage && editing ? (
                <SourceFormDrawer
                    editing={editing}
                    scopePicker={sourceCreation?.scopePicker}
                    trustRow={trustRow}
                    open={isDrawerOpen}
                    onCancel={closeDrawer}
                    onSuccess={closeDrawer}
                    canManageDisclosure={sourceCreation?.canManageDisclosure}
                    gitCredentials={gitCredentials}
                    canManageGitCredentials={canManageGitCredentials}
                    onOfferCredential={
                        editing.remote_url
                            ? () => openReconnect(editing)
                            : undefined
                    }
                />
            ) : trustRow ? (
                <Drawer
                    direction="right"
                    open={isDrawerOpen}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            closeDrawer();
                        }
                    }}
                >
                    <SourceTrustDrawer source={trustRow} />
                </Drawer>
            ) : null}

            {sourceCreation && reconnecting ? (
                <AddSourceDrawer
                    key={reconnecting.id}
                    options={sourceCreation}
                    open
                    returnTo={null}
                    reconnect={reconnecting}
                    onClose={() => {
                        setReconnecting(null);
                        reconnectLink.syncClosed();
                    }}
                />
            ) : null}

            <ConfirmDestructiveDialog
                open={pendingRemoval !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setPendingRemoval(null);
                    }
                }}
                title={t('brain.sources.confirmRemoveTitle', {
                    name: pendingRemoval?.name ?? '',
                })}
                description={t('brain.sources.confirmRemoveDescription')}
                confirmLabel={t('brain.sources.remove')}
                confirming={isRemoving}
                onConfirm={() => {
                    if (pendingRemoval === null) {
                        return;
                    }

                    setIsRemoving(true);
                    router.delete(
                        SourcesController.destroy.url(pendingRemoval.id),
                        {
                            preserveScroll: true,
                            onFinish: () => setIsRemoving(false),
                            onSuccess: () => setPendingRemoval(null),
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
