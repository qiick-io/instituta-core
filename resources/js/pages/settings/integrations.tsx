import type { ColumnDef } from '@tanstack/react-table';
import { Head, router } from '@inertiajs/react';
import { Pencil, Plus, Plug, Trash2 } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import GitCredentialsController from '@/actions/App/Http/Controllers/Settings/GitCredentialsController';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { TruncatedText } from '@/components/admin/truncated-text';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { GitCredentialFormDrawer } from '@/components/settings/git-credential-form-drawer';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Drawer } from '@/components/ui/drawer';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { formatRelativeTime } from '@/lib/relative-time';
import { edit as editProfile } from '@/routes/profile';

export type GitCredentialRow = {
    id: string;
    name: string;
    host: string;
    kind: string;
    username: string | null;
    secret_hint: string;
    expires_at: string;
    last_used_at: string | null;
    is_expired: boolean;
    is_expiring_soon: boolean;
    sources_count: number;
};

type Props = {
    canManageGitCredentials: boolean;
    credentials: GitCredentialRow[];
    allowedHosts: string[];
    hasOrganisation: boolean;
    integrationsUrl: string;
};

/** The server ignores search, so the shareable URL is its source of truth on mount. */
function initialSearchQuery(): string {
    if (typeof window === 'undefined') {
        return '';
    }

    return new URLSearchParams(window.location.search).get('search') ?? '';
}

/**
 * Instance → Integrations: Git credentials for permitted users; other outbound connectors TBD (#492).
 */
export default function InstanceIntegrationsSettingsPage({
    canManageGitCredentials,
    credentials,
    allowedHosts,
    hasOrganisation,
    integrationsUrl,
}: Props) {
    const { t, i18n } = useTranslation();
    const [search, setSearch] = useState(initialSearchQuery);
    const [appliedSearch, setAppliedSearch] = useState(initialSearchQuery);
    const [isDrawerOpen, setIsDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<GitCredentialRow | null>(null);
    const [pendingRevoke, setPendingRevoke] = useState<GitCredentialRow | null>(
        null,
    );
    const [isRevoking, setIsRevoking] = useState(false);
    const title = t('settingsNavigation.items.integrations');
    const visit = useFilterBarVisit();

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null });
            setAppliedSearch(value);
        },
        [visit],
    );

    useDebouncedServerSearch(search, appliedSearch, onDebouncedSearch);

    const filtered = useMemo(() => {
        const needle = appliedSearch.trim().toLowerCase();

        if (needle === '') {
            return credentials;
        }

        return credentials.filter(
            (row) =>
                row.name.toLowerCase().includes(needle) ||
                row.host.toLowerCase().includes(needle),
        );
    }, [appliedSearch, credentials]);

    const hasActiveFilters = appliedSearch.trim() !== '';

    const primaryAction = hasOrganisation ? (
        <Button
            onClick={() => {
                setEditing(null);
                setIsDrawerOpen(true);
            }}
        >
            <Plus />
            {t('gitCredentials.add')}
        </Button>
    ) : undefined;

    const columns = useMemo<ColumnDef<GitCredentialRow>[]>(
        () => [
            {
                id: 'name',
                accessorKey: 'name',
                header: t('gitCredentials.columns.name'),
                cell: ({ row }) => <TruncatedText text={row.original.name} />,
            },
            {
                id: 'host',
                accessorKey: 'host',
                header: t('gitCredentials.columns.host'),
                cell: ({ row }) => (
                    <span className="font-mono text-sm">
                        {row.original.host}
                    </span>
                ),
            },
            {
                id: 'kind',
                accessorKey: 'kind',
                header: t('gitCredentials.columns.kind'),
                cell: ({ row }) =>
                    t(`gitCredentials.kinds.${row.original.kind}`, {
                        defaultValue: row.original.kind,
                    }),
            },
            {
                id: 'secret',
                header: t('gitCredentials.columns.secret'),
                cell: ({ row }) => (
                    <span className="font-mono text-sm">
                        ••••{row.original.secret_hint}
                    </span>
                ),
            },
            {
                id: 'expires',
                accessorKey: 'expires_at',
                header: t('gitCredentials.columns.expires'),
                cell: ({ row }) => {
                    const label = formatRelativeTime(
                        Date.parse(row.original.expires_at) / 1000,
                        i18n.language,
                    );

                    if (row.original.is_expired) {
                        return (
                            <Badge variant="destructive">
                                {t('gitCredentials.badge.expired')}
                            </Badge>
                        );
                    }

                    if (row.original.is_expiring_soon) {
                        return (
                            <Badge variant="secondary">
                                {t('gitCredentials.badge.expiring', {
                                    when: label,
                                })}
                            </Badge>
                        );
                    }

                    return label;
                },
            },
            {
                id: 'sources',
                accessorKey: 'sources_count',
                header: t('gitCredentials.columns.sources'),
            },
            {
                id: 'actions',
                header: '',
                cell: ({ row }) => (
                    <ButtonGroup>
                        <HeaderIconButton
                            label={t('gitCredentials.edit')}
                            onClick={() => {
                                setEditing(row.original);
                                setIsDrawerOpen(true);
                            }}
                        >
                            <Pencil />
                        </HeaderIconButton>
                        <HeaderIconButton
                            label={t('gitCredentials.revoke')}
                            onClick={() => setPendingRevoke(row.original)}
                        >
                            <Trash2 />
                        </HeaderIconButton>
                    </ButtonGroup>
                ),
            },
        ],
        [i18n.language, t],
    );

    return (
        <AppLayout
            breadcrumbs={[
                {
                    title: t('settingsNavigation.items.profile'),
                    href: editProfile.url(),
                },
                {
                    title: t('settingsNavigation.items.integrations'),
                    href: integrationsUrl,
                },
            ]}
            headerActions={
                canManageGitCredentials &&
                hasOrganisation &&
                filtered.length > 0
                    ? primaryAction
                    : undefined
            }
        >
            <Head title={title} />
            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={title}
                    description={t('settings.integrations.description')}
                />
                {canManageGitCredentials ? (
                    <div className="space-y-4">
                        <Heading
                            variant="small"
                            title={t('gitCredentials.title')}
                            description={t('gitCredentials.description')}
                        />
                        <PageLayout
                            className="p-0"
                            filters={
                                hasOrganisation ? (
                                    <FilterBar
                                        search={search}
                                        onSearchChange={setSearch}
                                        searchPlaceholder={t(
                                            'gitCredentials.searchPlaceholder',
                                        )}
                                        onClearAll={() => {
                                            setSearch('');
                                            setAppliedSearch('');
                                            visit({ search: null });
                                        }}
                                    />
                                ) : undefined
                            }
                        >
                            {!hasOrganisation ? (
                                <PageEmptyState
                                    icon={Plug}
                                    title={t(
                                        'gitCredentials.noOrganisationTitle',
                                    )}
                                    description={t(
                                        'gitCredentials.noOrganisationDescription',
                                    )}
                                />
                            ) : filtered.length > 0 ? (
                                <DataTable
                                    columns={columns}
                                    data={filtered}
                                    getRowId={(row) => row.id}
                                    columnPinning={{
                                        left: ['name'],
                                        right: ['actions'],
                                    }}
                                />
                            ) : hasActiveFilters ? (
                                <FilterBarNoResults
                                    onClearAll={() => {
                                        setSearch('');
                                        setAppliedSearch('');
                                        visit({ search: null });
                                    }}
                                />
                            ) : (
                                <PageEmptyState
                                    icon={Plug}
                                    title={t('gitCredentials.emptyTitle')}
                                    description={t(
                                        'gitCredentials.emptyDescription',
                                    )}
                                    action={primaryAction}
                                />
                            )}
                        </PageLayout>
                    </div>
                ) : (
                    <PageEmptyState
                        compact
                        icon={Plug}
                        title={t('settings.integrations.emptyTitle')}
                        description={t(
                            'settings.integrations.emptyDescription',
                        )}
                    />
                )}
            </SettingsLayout>

            {canManageGitCredentials ? (
                <>
                    <Drawer
                        open={isDrawerOpen}
                        onOpenChange={(open) => {
                            setIsDrawerOpen(open);

                            if (!open) {
                                setEditing(null);
                            }
                        }}
                        direction="right"
                    >
                        <GitCredentialFormDrawer
                            editing={editing}
                            allowedHosts={allowedHosts}
                            open={isDrawerOpen}
                            onCancel={() => {
                                setIsDrawerOpen(false);
                                setEditing(null);
                            }}
                            onSuccess={() => {
                                setIsDrawerOpen(false);
                                setEditing(null);
                            }}
                        />
                    </Drawer>

                    <ConfirmDestructiveDialog
                        open={pendingRevoke !== null}
                        onOpenChange={(open) => {
                            if (!open) {
                                setPendingRevoke(null);
                            }
                        }}
                        title={t('gitCredentials.revokeDialog.title', {
                            name: pendingRevoke?.name ?? '',
                        })}
                        description={t(
                            'gitCredentials.revokeDialog.description',
                        )}
                        confirmLabel={t('gitCredentials.revokeDialog.confirm')}
                        confirming={isRevoking}
                        onConfirm={() => {
                            if (pendingRevoke === null) {
                                return;
                            }

                            setIsRevoking(true);
                            router.delete(
                                GitCredentialsController.destroy.url(
                                    pendingRevoke.id,
                                ),
                                {
                                    preserveScroll: true,
                                    onFinish: () => {
                                        setIsRevoking(false);
                                        setPendingRevoke(null);
                                    },
                                },
                            );
                        }}
                    />
                </>
            ) : null}
        </AppLayout>
    );
}
