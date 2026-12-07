import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Database, Pencil, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableExpandColumn,
} from '@/components/admin/data-table';
import SourceSyncController from '@/actions/App/Http/Controllers/Brain/SourceSyncController';
import SourcesController from '@/actions/App/Http/Controllers/Brain/SourcesController';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { TruncatedText } from '@/components/admin/truncated-text';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    SourceFormDrawer,
    type SourceDraft,
    type SourceFormRow,
    type SourceGitCredentialOption,
} from '@/components/brain/source-form-drawer';
import {
    SourceTrustDrawer,
    type SourceTrustRow,
} from '@/components/brain/source-trust-section';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { GitCredentialFormDrawer } from '@/components/settings/git-credential-form-drawer';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import type { SourcePersonalDataRow } from '@/components/brain/source-personal-data-section';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import { Spinner } from '@/components/ui/spinner';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import {
    isSourceSyncActive,
    useSourceSyncPoll,
} from '@/hooks/use-source-sync-poll';
import { index as integrationsIndex } from '@/routes/integrations';
import { index as repositoriesIndex } from '@/routes/repositories';
import type { BreadcrumbItem } from '@/types';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProfile } from '@/routes/profile';
import Heading from '@/components/heading';
import { formatRelativeTime } from '@/lib/relative-time';
import { toast } from '@/lib/toast';

type SourceRow = SourceFormRow &
    SourcePersonalDataRow &
    SourceTrustRow & {
        sync_status: string;
        last_synced_commit: string | null;
        last_synced_at: string | null;
        last_sync_report: Record<string, unknown> | null;
        scope_type: string;
        has_webhook: boolean;
    };

type Props = {
    sources: SourceRow[];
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

function hostFromRemoteUrl(remoteUrl: string | null): string {
    if (remoteUrl === null || remoteUrl === '') {
        return '';
    }

    try {
        return new URL(remoteUrl).hostname.toLowerCase();
    } catch {
        return '';
    }
}

function hostFromSyncReport(source: SourceRow): string {
    const reported = source.last_sync_report?.host;

    return typeof reported === 'string' && reported !== ''
        ? reported.toLowerCase()
        : hostFromRemoteUrl(source.remote_url);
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
    const flashedDraft = usePage().flash.sourceDraft as SourceDraft | undefined;
    const [draft, setDraft] = useState<SourceDraft | null>(
        flashedDraft ?? null,
    );
    const isSourceDraftOpen = canManage && flashedDraft !== undefined;
    const [isDrawerOpen, setIsDrawerOpen] = useState(isSourceDraftOpen);
    const [editing, setEditing] = useState<SourceRow | null>(null);
    const trustRow =
        sources.find((source) => source.id === editing?.id) ?? null;
    const [pendingRemoval, setPendingRemoval] = useState<SourceRow | null>(
        null,
    );
    const [isRemoving, setIsRemoving] = useState(false);
    const [isCredentialDrawerOpen, setIsCredentialDrawerOpen] = useState(false);
    const [credentialOfferHost, setCredentialOfferHost] = useState('');
    const [credentialOfferRemoteUrl, setCredentialOfferRemoteUrl] =
        useState('');
    const hasOfferedAuthToast = useRef(false);

    const openEdit = (source: SourceRow): void => {
        setEditing(source);
        setIsDrawerOpen(true);
    };

    const closeDrawer = (): void => {
        setIsDrawerOpen(false);
        setEditing(null);
        setDraft(null);
    };

    const openCredentialOffer = (host: string, remoteUrl: string): void => {
        setCredentialOfferHost(host);
        setCredentialOfferRemoteUrl(remoteUrl);
        setIsCredentialDrawerOpen(true);
    };

    useEffect(() => {
        if (!canManageGitCredentials || hasOfferedAuthToast.current) {
            return;
        }

        const needing = sources.find(sourceNeedsCredential);

        if (needing === undefined) {
            return;
        }

        hasOfferedAuthToast.current = true;
        toast.error(t('gitCredentials.offer.title'), {
            description: t('gitCredentials.offer.description'),
            action: {
                label: t('gitCredentials.offer.add'),
                onClick: () =>
                    openCredentialOffer(
                        hostFromSyncReport(needing),
                        needing.remote_url ?? '',
                    ),
            },
        });
    }, [canManageGitCredentials, sources, t]);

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

    // The primary action sits in the header, or in the empty state when the list is empty,
    // as in externa-core.
    const primaryAction = useMemo(
        () =>
            canManage ? (
                <Button
                    type="button"
                    onClick={() => {
                        setEditing(null);
                        setIsDrawerOpen(true);
                    }}
                >
                    <Plus className="mr-1 size-4" />
                    {t('brain.sources.create')}
                </Button>
            ) : undefined,
        [canManage, t],
    );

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
        filteredSources.some((source) =>
            isSourceSyncActive(source.sync_status),
        ),
        ['sources'],
    );

    const hasActiveFilters = search.trim() !== '';
    const isListEmpty = filteredSources.length === 0;
    // No record at all yet: the bar stays in place, disabled, above the onboarding empty state.
    const isFirstUse = sources.length === 0 && !hasActiveFilters;
    // The header action moves into the empty state while there is no list to act on.
    const hideListChrome = !hasPerimeter || isFirstUse;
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
            cell: ({ row }) =>
                canManage ? (
                    <TruncatedText text={row.original.name} />
                ) : (
                    <Button
                        type="button"
                        variant="link"
                        className="max-w-full justify-start px-0"
                        onClick={() => openEdit(row.original)}
                    >
                        <TruncatedText text={row.original.name} />
                    </Button>
                ),
        },
        {
            id: 'provider',
            header: t('brain.sources.colProvider'),
            cell: ({ row }) => (
                <Badge variant="outline">{row.original.provider}</Badge>
            ),
        },
        {
            id: 'status',
            header: t('brain.sources.colStatus'),
            cell: ({ row }) => (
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
            ),
        },
        {
            id: 'commit',
            header: t('brain.sources.colCommit'),
            meta: { cellClassName: 'font-mono text-xs' },
            cell: ({ row }) =>
                row.original.last_synced_commit
                    ? row.original.last_synced_commit.slice(0, 7)
                    : '—',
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
        ...(canManage
            ? [
                  {
                      id: 'actions',
                      size: 96,
                      header: t('brain.sources.colActions'),
                      meta: {
                          headerClassName: 'w-[1%] text-right',
                          cellClassName: 'text-right',
                      },
                      cell: ({ row }) => (
                          <ButtonGroup className="justify-end">
                              <HeaderIconButton
                                  type="button"
                                  variant="outline"
                                  size="icon-sm"
                                  label={t('brain.sources.syncNow')}
                                  disabled={isSourceSyncActive(
                                      row.original.sync_status,
                                  )}
                                  onClick={() =>
                                      router.post(
                                          SourceSyncController.url(
                                              row.original.id,
                                          ),
                                          {},
                                          { preserveScroll: true },
                                      )
                                  }
                              >
                                  <RefreshCw className="size-3.5" />
                              </HeaderIconButton>
                              <HeaderIconButton
                                  type="button"
                                  variant="outline"
                                  size="icon-sm"
                                  label={t('brain.sources.edit')}
                                  onClick={() => openEdit(row.original)}
                              >
                                  <Pencil className="size-3.5" />
                              </HeaderIconButton>
                              <HeaderIconButton
                                  type="button"
                                  variant="outline"
                                  size="icon-sm"
                                  className="text-destructive hover:text-destructive"
                                  label={t('brain.sources.remove')}
                                  onClick={() =>
                                      setPendingRemoval(row.original)
                                  }
                              >
                                  <Trash2 className="size-3.5" />
                              </HeaderIconButton>
                          </ButtonGroup>
                      ),
                  } satisfies ColumnDef<SourceRow>,
              ]
            : []),
    ];

    return (
        <AppLayout
            {...layoutProps}
            headerActions={hideListChrome ? undefined : primaryAction}
        >
            <Head title={t('settingsNavigation.items.repositories')} />
            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.repositories')}
                    description={t('settings.repositories.description')}
                />
                {canManageGitCredentials ? (
                    <p className="mb-4 text-sm text-muted-foreground">
                        <Link
                            href={integrationsIndex.url()}
                            className="text-primary underline-offset-4 hover:underline"
                        >
                            {t('brain.sources.manageGitCredentialsLink')}
                        </Link>
                    </p>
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
                            description={t('emptyState.sources.description')}
                            action={primaryAction}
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
                                right: canManage ? ['actions'] : [],
                            }}
                            renderExpandedRow={
                                hasExpandableReport
                                    ? (source) =>
                                          source.last_sync_report ? (
                                              <div className="space-y-2">
                                                  {sourceNeedsCredential(
                                                      source,
                                                  ) &&
                                                  canManageGitCredentials ? (
                                                      <div className="flex flex-wrap items-center gap-2 text-sm">
                                                          <span>
                                                              {t(
                                                                  'gitCredentials.offer.description',
                                                              )}
                                                          </span>
                                                          <Button
                                                              type="button"
                                                              size="sm"
                                                              onClick={() =>
                                                                  openCredentialOffer(
                                                                      hostFromSyncReport(
                                                                          source,
                                                                      ),
                                                                      source.remote_url ??
                                                                          '',
                                                                  )
                                                              }
                                                          >
                                                              {t(
                                                                  'gitCredentials.offer.add',
                                                              )}
                                                          </Button>
                                                      </div>
                                                  ) : null}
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
            </SettingsLayout>

            {canManage ? (
                <SourceFormDrawer
                    editing={editing}
                    draft={draft}
                    trustRow={trustRow}
                    open={isDrawerOpen}
                    onCancel={closeDrawer}
                    onSuccess={closeDrawer}
                    gitCredentials={gitCredentials}
                    canManageGitCredentials={canManageGitCredentials}
                    onOfferCredential={
                        canManageGitCredentials
                            ? (host, remoteUrl) => {
                                  closeDrawer();
                                  openCredentialOffer(host, remoteUrl);
                              }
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

            {canManageGitCredentials ? (
                <Drawer
                    direction="right"
                    open={isCredentialDrawerOpen}
                    onOpenChange={(isOpen) => {
                        setIsCredentialDrawerOpen(isOpen);

                        if (!isOpen) {
                            setCredentialOfferHost('');
                            setCredentialOfferRemoteUrl('');
                        }
                    }}
                >
                    <GitCredentialFormDrawer
                        editing={null}
                        allowedHosts={allowedHosts}
                        open={isCredentialDrawerOpen}
                        canAddSource={canManage}
                        initialHost={credentialOfferHost}
                        testRemoteUrl={credentialOfferRemoteUrl}
                        onCancel={() => setIsCredentialDrawerOpen(false)}
                        onSuccess={(sourceDraft) => {
                            setIsCredentialDrawerOpen(false);
                            if (sourceDraft) {
                                setEditing(null);
                                setDraft(sourceDraft);
                                setIsDrawerOpen(true);

                                return;
                            }

                            router.reload({ only: ['gitCredentials'] });
                        }}
                    />
                </Drawer>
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
