import type { ColumnDef } from '@tanstack/react-table';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar } from '@/components/admin/filter-bar';
import { StepUpDialog } from '@/components/step-up-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field, FieldLabel } from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    oauthRequest,
    oauthResponseStatus,
    oauthStepUpTransport,
} from '@/lib/mcp-oauth-http';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { toast } from '@/lib/toast';
import { destroy, index } from '@/routes/mcp-oauth/admin/grants';
import { edit as security } from '@/routes/security';

type Grant = {
    id: string;
    userId: string;
    userName: string;
    clientId: string;
    clientName: string;
    status: 'active' | 'revoked';
    revocationReason: string | null;
    isPending: boolean;
    canRevoke: boolean;
};

type Overview = {
    grants: Grant[];
    total: number;
    page: number;
    pageSize: number;
    counts: { active: number; revoked: number };
};

type GrantQuery = {
    status: string;
    user: string;
    client: string;
    page: number;
};

const GRANT_ID = /^[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}$/i;

function GrantFilters({
    query,
    onFilter,
    onRefresh,
}: {
    query: GrantQuery;
    onFilter: (query: GrantQuery) => void;
    onRefresh: () => void;
}) {
    const { t } = useTranslation();
    const [client, setClient] = useState(query.client);
    const applyClient = useCallback(
        (value: string) => {
            if (value === '' || GRANT_ID.test(value)) {
                onFilter({ ...query, client: value, page: 1 });
            }
        },
        [onFilter, query],
    );

    useDebouncedServerSearch(client.trim(), query.client, applyClient);
    const hasInvalidClient =
        client.trim().length > 0 && !GRANT_ID.test(client.trim());
    const [hasInvalidUser, setHasInvalidUser] = useState(false);

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-start gap-2">
                <div className="min-w-0 flex-1">
                    <FilterBar
                        search={client}
                        onSearchChange={setClient}
                        searchPlaceholder={t(
                            'settings.connectedApps.admin.clientId',
                        )}
                        filters={[
                            {
                                key: 'status',
                                type: 'select',
                                label: t('settings.connectedApps.admin.status'),
                                options: [
                                    {
                                        value: 'active',
                                        label: t(
                                            'settings.connectedApps.admin.active',
                                        ),
                                    },
                                    {
                                        value: 'revoked',
                                        label: t(
                                            'settings.connectedApps.admin.revoked',
                                        ),
                                    },
                                ],
                            },
                            {
                                key: 'user',
                                type: 'text',
                                label: t('settings.connectedApps.admin.userId'),
                            },
                        ]}
                        values={{ status: query.status, user: query.user }}
                        onValuesChange={(values) => {
                            const status =
                                values.status === 'active' ||
                                values.status === 'revoked'
                                    ? values.status
                                    : '';
                            const user =
                                typeof values.user === 'string'
                                    ? values.user.trim()
                                    : '';
                            const isInvalidUser =
                                user !== '' && !GRANT_ID.test(user);
                            setHasInvalidUser(isInvalidUser);
                            if (!isInvalidUser) {
                                onFilter({ ...query, status, user, page: 1 });
                            }
                        }}
                        onClearAll={() => {
                            setClient('');
                            setHasInvalidUser(false);
                            onFilter({
                                status: '',
                                user: '',
                                client: '',
                                page: 1,
                            });
                        }}
                    />
                </div>
                <Button type="button" variant="outline" onClick={onRefresh}>
                    {t('settings.connectedApps.refresh')}
                </Button>
            </div>
            {(hasInvalidClient || hasInvalidUser) && (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('settings.connectedApps.admin.idHint')}
                </p>
            )}
        </div>
    );
}

export function ConnectedAppsAdmin({
    organisations,
}: {
    organisations: { id: string; name: string }[];
}) {
    const { t } = useTranslation();
    const [organisation, setOrganisation] = useState(
        organisations[0]?.id ?? '',
    );
    const [query, setQuery] = useState({
        status: '',
        user: '',
        client: '',
        page: 1,
    });
    const [version, setVersion] = useState(0);
    const [overview, setOverview] = useState<Overview | null>(null);
    const [isLoading, setIsLoading] = useState(true);
    const [hasLoadError, setHasLoadError] = useState(false);
    const [selected, setSelected] = useState<Grant | null>(null);
    const [isExpired, setIsExpired] = useState(false);
    const [isRevoking, setIsRevoking] = useState(false);
    const transport = useMemo(
        () =>
            oauthStepUpTransport(
                'mcp-oauth.admin-revoke',
                `${organisation}/${selected?.id ?? ''}`,
            ),
        [organisation, selected],
    );

    useEffect(() => {
        const controller = new AbortController();
        void oauthRequest<Overview>({
            ...index(organisation),
            params: query,
            signal: controller.signal,
        })
            .then((result) => {
                if (!controller.signal.aborted) {
                    setOverview(result);
                    setHasLoadError(false);
                    setIsLoading(false);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setHasLoadError(true);
                    setIsLoading(false);
                }
            });
        return () => controller.abort();
    }, [organisation, query, version]);

    function refresh() {
        setIsLoading(true);
        setVersion((previous) => previous + 1);
    }

    async function revoke(grant: Grant, proof?: string) {
        setIsRevoking(true);
        setSelected(null);
        try {
            await oauthRequest({
                ...destroy([organisation, grant.id]),
                headers: { 'X-Mcp-OAuth-Step-Up': proof ?? '' },
            });
            refresh();
        } catch (failure) {
            const status = oauthResponseStatus(failure);
            if (status === 423) {
                setIsExpired(true);
                setSelected(grant);
            } else if (status === 409) {
                setOverview(
                    (current) =>
                        current && {
                            ...current,
                            grants: current.grants.map((row) =>
                                row.id === grant.id
                                    ? { ...row, isPending: true }
                                    : row,
                            ),
                        },
                );
            } else {
                toast.error(t('settings.connectedApps.revokeFailed'));
            }
        } finally {
            setIsRevoking(false);
        }
    }

    const columns: ColumnDef<Grant>[] = [
        {
            id: 'name',
            header: t('settings.connectedApps.admin.client'),
            cell: ({ row }) => (
                <span title={row.original.clientId}>
                    {row.original.clientName}
                </span>
            ),
        },
        {
            id: 'user',
            header: t('settings.connectedApps.admin.user'),
            cell: ({ row }) => (
                <span title={row.original.userId}>{row.original.userName}</span>
            ),
        },
        {
            id: 'status',
            header: t('settings.connectedApps.admin.status'),
            cell: ({ row }) =>
                row.original.isPending ? (
                    <Badge variant="secondary">
                        {t('settings.connectedApps.pending')}
                    </Badge>
                ) : row.original.status === 'revoked' ? (
                    t('settings.connectedApps.revokedWithReason', {
                        reason: t(
                            `settings.connectedApps.reasons.${row.original.revocationReason ?? 'unknown'}`,
                            {
                                defaultValue: t(
                                    'settings.connectedApps.reasons.unknown',
                                ),
                            },
                        ),
                    })
                ) : (
                    t('settings.connectedApps.admin.active')
                ),
        },
        {
            id: 'actions',
            header: t('common.actions'),
            cell: ({ row }) =>
                row.original.canRevoke &&
                !row.original.isPending && (
                    <Button
                        variant="destructive-outline"
                        disabled={isLoading || isRevoking}
                        onClick={() => {
                            setIsExpired(false);
                            setSelected(row.original);
                        }}
                    >
                        {t('settings.connectedApps.revoke')}
                    </Button>
                ),
        },
    ];

    const applyFilters = useCallback((next: GrantQuery) => {
        setIsLoading(true);
        setQuery(next);
    }, []);

    function showPage(page: number) {
        setIsLoading(true);
        setQuery((current) => ({ ...current, page }));
    }

    return (
        <div className="space-y-4">
            <Field>
                <FieldLabel htmlFor="grant-organisation">
                    {t('mcpOAuth.consent.organisation')}
                </FieldLabel>
                <Select
                    value={organisation}
                    disabled={isRevoking}
                    onValueChange={(value) => {
                        setOverview(null);
                        setIsLoading(true);
                        setOrganisation(value);
                        setQuery((current) => ({ ...current, page: 1 }));
                    }}
                >
                    <SelectTrigger id="grant-organisation">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {organisations.map((option) => (
                            <SelectItem key={option.id} value={option.id}>
                                {option.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
            <GrantFilters
                query={query}
                onFilter={applyFilters}
                onRefresh={refresh}
            />
            {hasLoadError && (
                <Alert variant="destructive">
                    <AlertDescription>
                        {t('settings.connectedApps.admin.loadFailed')}
                    </AlertDescription>
                </Alert>
            )}
            {overview && (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('settings.connectedApps.admin.counts', overview.counts)}
                </p>
            )}
            {overview?.grants.some((grant) => grant.isPending) && (
                <Alert role="status">
                    <AlertDescription>
                        {t('settings.connectedApps.credentialsDisabled')}
                    </AlertDescription>
                </Alert>
            )}
            <DataTable
                columns={columns}
                data={overview?.grants ?? []}
                getRowId={(grant) => grant.id}
                isLoading={isLoading}
                emptyState={t('settings.connectedApps.admin.empty')}
            />
            {overview && overview.total > overview.pageSize && (
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isLoading || overview.page === 1}
                        onClick={() => showPage(overview.page - 1)}
                    >
                        {t('settings.connectedApps.admin.previous')}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={
                            isLoading ||
                            overview.page * overview.pageSize >=
                                overview.total ||
                            overview.page >= 1000
                        }
                        onClick={() => showPage(overview.page + 1)}
                    >
                        {t('settings.connectedApps.admin.next')}
                    </Button>
                </div>
            )}
            {selected && (
                <StepUpDialog
                    open
                    description={t('settings.connectedApps.admin.confirm', {
                        name: selected.clientName,
                    })}
                    expired={isExpired}
                    recoveryHref={security.url()}
                    transport={transport}
                    onCancel={() => setSelected(null)}
                    onConfirmed={({ proof }) => void revoke(selected, proof)}
                />
            )}
        </div>
    );
}
