import { Head, router, usePage } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { KeyRound } from 'lucide-react';
import { useCallback, useMemo, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import { useTranslation } from 'react-i18next';
import KeysController from '@/actions/App/Http/Controllers/Settings/KeysController';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    ApiKeyRevokeDialog,
    useApiKeyColumns,
} from '@/components/api-keys/api-key-list-row';
import type { ApiKeyListRow } from '@/components/api-keys/api-key-list-row';
import { ApiKeyDetailDrawer } from '@/components/api-keys/api-key-detail-drawer';
import { ApiKeySecretDialog } from '@/components/api-keys/api-key-secret-dialog';
import { ApiKeyCreateDialog } from '@/components/brain/api-key-create-dialog';
import type { ApiKeyExpiry } from '@/components/brain/api-key-create-dialog';
import { TruncatedText } from '@/components/admin/truncated-text';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { isDatePickerTimeZone } from '@/lib/date-picker';
import { isApiKeyScope } from '@/lib/api-key-scopes';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/lib/toast';
import { index as apiKeysIndex } from '@/routes/api-keys';
import { edit as editProfile } from '@/routes/profile';

type KeyRow = ApiKeyListRow & {
    id: string;
    principal_name: string | null;
    principal_type: string | null;
    scope_type: 'organisation' | 'company' | 'product';
    scope_name: string;
    role: string;
};

type Props = {
    is_owner: boolean;
    keys: KeyRow[];
    canIssueWriteKey: boolean;
    canIssuePublishKey: boolean;
    canIssueDeleteKey: boolean;
    areaOptions: string[];
    keyExpiry: ApiKeyExpiry;
};

type IssuedKey = {
    secret: string;
    name: string;
    previousSecretValidUntil?: string;
};

/** Read the one-time receipt from a create or rotate response. */
function issuedKeyFromFlash(flash: Record<string, unknown>): IssuedKey | null {
    const {
        plain_text_api_key: secret,
        api_key_name: name,
        api_key_previous_secret_valid_until: previousSecretValidUntil,
    } = flash;

    if (typeof secret !== 'string' || typeof name !== 'string') {
        return null;
    }

    return {
        secret,
        name,
        previousSecretValidUntil:
            typeof previousSecretValidUntil === 'string'
                ? previousSecretValidUntil
                : undefined,
    };
}

/** The server ignores search, so the shareable URL is its source of truth on mount. */
function initialSearchQuery(): string {
    if (typeof window === 'undefined') {
        return '';
    }

    return new URLSearchParams(window.location.search).get('search') ?? '';
}

/** Manage organisation and agent API keys and acknowledge newly issued secrets. */
export default function ApiKeys({
    is_owner,
    keys,
    canIssueWriteKey,
    canIssuePublishKey,
    canIssueDeleteKey,
    areaOptions,
    keyExpiry,
}: Props) {
    const { t, i18n } = useTranslation();
    const {
        flash,
        props: { auth },
    } = usePage();
    const profileTimeZone = auth.user?.timezone ?? 'UTC';
    const timeZone = isDatePickerTimeZone(profileTimeZone)
        ? profileTimeZone
        : 'UTC';
    const [search, setSearch] = useState(initialSearchQuery);
    const [appliedSearch, setAppliedSearch] = useState(initialSearchQuery);
    const [selectedKey, setSelectedKey] = useState<KeyRow | null>(null);
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [issuedKey, setIssuedKey] = useState(() => issuedKeyFromFlash(flash));
    const [pendingRevoke, setPendingRevoke] = useState<KeyRow | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const [isRotating, setIsRotating] = useState(false);
    const title = t('settingsNavigation.items.api-keys');
    const visit = useFilterBarVisit();

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || null });
            setAppliedSearch(value);
        },
        [visit],
    );

    useDebouncedServerSearch(search, appliedSearch, onDebouncedSearch);

    const returnFocusRef = useRef<HTMLElement | null>(null);
    const secretReturnFocusRef = useRef<HTMLElement | null>(null);
    const headerCreateRef = useRef<HTMLButtonElement>(null);

    const openCreate = (event: MouseEvent<HTMLButtonElement>): void => {
        returnFocusRef.current = event.currentTarget;
        setIsCreateOpen(true);
    };

    const showIssuedKey = useCallback((receipt: Record<string, unknown>) => {
        secretReturnFocusRef.current = returnFocusRef.current;
        returnFocusRef.current = null;
        setIssuedKey(issuedKeyFromFlash(receipt));
    }, []);

    const rotateKey = useCallback(
        (key: KeyRow): void => {
            if (isRotating || isRevoking) {
                return;
            }

            setIsRotating(true);
            router.post(
                KeysController.rotate.url(key.id),
                {},
                {
                    preserveScroll: true,
                    onSuccess: (page) => showIssuedKey(page.flash),
                    onError: (errors) => {
                        toast.error(errors.name ?? t('brain.keys.rotateError'));
                    },
                    onFinish: () => setIsRotating(false),
                },
            );
        },
        [isRotating, isRevoking, showIssuedKey, t],
    );

    const revokeKey = (): void => {
        if (pendingRevoke === null || isRevoking || isRotating) {
            return;
        }

        setIsRevoking(true);
        router.delete(KeysController.destroy.url(pendingRevoke.id), {
            preserveScroll: true,
            onFinish: () => setIsRevoking(false),
            onSuccess: () => setPendingRevoke(null),
        });
    };

    const baselineColumns = useApiKeyColumns<KeyRow>({
        onRotate: rotateKey,
        onRevoke: setPendingRevoke,
        timeZone,
    });
    const columns: ColumnDef<KeyRow>[] = [
        ...baselineColumns.slice(0, -1),
        {
            id: 'principal',
            header: t('brain.keys.colPrincipal'),
            cell: ({ row }) => {
                const key = row.original;

                return (
                    <span className="flex max-w-48 min-w-0 items-center gap-1.5">
                        <TruncatedText
                            className="min-w-0"
                            text={key.principal_name ?? '—'}
                        />
                        {key.principal_type ? (
                            <Badge variant="outline" className="shrink-0">
                                {t(
                                    `brain.proposals.principalType.${key.principal_type}`,
                                    {
                                        defaultValue: key.principal_type,
                                    },
                                )}
                            </Badge>
                        ) : null}
                    </span>
                );
            },
        },
        {
            id: 'role',
            header: t('apiKeys.form.role'),
            cell: ({ row }) =>
                t(`brain.keys.roles.${row.original.role}`, {
                    defaultValue: row.original.role,
                }),
        },
        {
            id: 'scope',
            header: t('brain.keys.colScope'),
            cell: ({ row }) => {
                const key = row.original;
                const typeLabel = t(`brain.scope.types.${key.scope_type}`, {
                    defaultValue: key.scope_type,
                });

                return (
                    <span className="flex max-w-56 min-w-0 items-center gap-1.5">
                        <TruncatedText
                            className="min-w-0"
                            text={key.scope_name}
                        />
                        <Badge variant="outline" className="shrink-0">
                            {typeLabel}
                        </Badge>
                    </span>
                );
            },
        },
        ...baselineColumns.slice(-1),
    ];

    const filteredKeys = useMemo(() => {
        const query = search.trim().toLowerCase();

        return keys.filter((key) =>
            [
                key.name,
                key.key_prefix,
                key.scope_type,
                key.scope_name,
                key.role,
                ...key.scopes.filter(isApiKeyScope),
            ].some((value) => value.toLowerCase().includes(query)),
        );
    }, [keys, search]);

    const hasActiveFilters = search.trim() !== '';
    const isFirstUse = keys.length === 0 && !hasActiveFilters;
    const primaryAction = is_owner ? (
        <Button
            ref={headerCreateRef}
            type="button"
            data-test="api-key-create-open"
            onClick={openCreate}
        >
            <KeyRound />
            {t('apiKeys.form.create')}
        </Button>
    ) : undefined;
    const previousSecretValidUntil = issuedKey?.previousSecretValidUntil;

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: apiKeysIndex.url() },
            ]}
            headerActions={isFirstUse ? undefined : primaryAction}
        >
            <Head title={title} />
            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={title}
                    description={t('settings.apiKeys.description')}
                />
                <PageLayout
                    // Reserve the PageHeader filter row's focus-ring inset inside the pane.
                    className="px-1 py-0"
                    filters={
                        is_owner ? (
                            <FilterBar
                                isDisabled={isFirstUse}
                                search={search}
                                onSearchChange={setSearch}
                                searchPlaceholder={t(
                                    'brain.keys.searchPlaceholder',
                                )}
                            />
                        ) : undefined
                    }
                >
                    {!is_owner ? (
                        <p className="text-sm text-muted-foreground">
                            {t('brain.keys.ownerOnly')}
                        </p>
                    ) : filteredKeys.length > 0 ? (
                        <DataTable
                            columns={columns}
                            data={filteredKeys}
                            getRowId={(key) => key.id}
                            onRowClick={setSelectedKey}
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
                            icon={KeyRound}
                            title={t('emptyState.keys.title')}
                            description={t('emptyState.keys.description')}
                            action={primaryAction}
                        />
                    )}
                </PageLayout>
            </SettingsLayout>

            {is_owner ? (
                <ApiKeyCreateDialog
                    open={isCreateOpen}
                    onOpenChange={setIsCreateOpen}
                    areaOptions={areaOptions}
                    canIssueWriteKey={canIssueWriteKey}
                    canIssuePublishKey={canIssuePublishKey}
                    canIssueDeleteKey={canIssueDeleteKey}
                    keyExpiry={keyExpiry}
                    timeZone={timeZone}
                    onIssued={showIssuedKey}
                />
            ) : null}

            <ApiKeyDetailDrawer
                key={selectedKey?.id}
                apiKey={selectedKey}
                timeZone={timeZone}
                onClose={() => setSelectedKey(null)}
            />

            <ApiKeySecretDialog
                secret={issuedKey?.secret ?? null}
                keyName={issuedKey?.name ?? ''}
                reason={previousSecretValidUntil ? 'rotated' : 'created'}
                previousSecretValidUntil={
                    previousSecretValidUntil
                        ? formatDateTime(
                              previousSecretValidUntil,
                              { dateStyle: 'medium', timeStyle: 'short' },
                              i18n.language,
                              timeZone,
                          )
                        : undefined
                }
                onAcknowledge={() => {
                    setIssuedKey(null);
                    router.flash((current) => {
                        const remaining = { ...current };
                        delete remaining.plain_text_api_key;
                        delete remaining.api_key_name;
                        delete remaining.api_key_previous_secret_valid_until;

                        return remaining;
                    });

                    const opener = secretReturnFocusRef.current;
                    secretReturnFocusRef.current = null;
                    window.setTimeout(() =>
                        (opener?.isConnected
                            ? opener
                            : headerCreateRef.current
                        )?.focus(),
                    );
                }}
            />

            <ApiKeyRevokeDialog
                keyName={pendingRevoke?.name ?? null}
                onOpenChange={(isOpen) => {
                    if (!isOpen && !isRevoking) {
                        setPendingRevoke(null);
                    }
                }}
                isRevoking={isRevoking}
                onConfirm={revokeKey}
            />
        </AppLayout>
    );
}
