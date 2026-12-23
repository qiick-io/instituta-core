import type { ReactNode } from 'react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import type { ApiKeyScopeResource } from '@/components/api-keys/api-key-scope-picker';
import { ApiKeyScopePicker } from '@/components/api-keys/api-key-scope-picker';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { ApiKeyScopeAction } from '@/lib/api-key-scopes';
import {
    apiKeyAccessLevel,
    highestGrantableApiKeyAccessLevel,
    isApiKeyScope,
    withApiKeyAccessLevel,
} from '@/lib/api-key-scopes';

/** One option from qiick/laravel-mcp-oauth's `ConsentOptionData`. */
export type McpOAuthConsentOption = {
    value: string;
    label: string;
    isGrantable: boolean;
    isSensitive?: boolean;
    description?: string | null;
};

/** The `client` prop of the package's `oauth/authorize` page. */
export type McpOAuthConsentClient = {
    name: string;
    redirectHost: string;
    metadataDocumentHost?: string;
    isNameSelfAsserted: boolean;
    isRedirectLoopback: boolean;
    operatorName?: string;
};

export type McpOAuthConsentErrors = Partial<
    Record<'scopes' | 'organisation' | 'auth_token', string>
>;

export type McpOAuthConsentProps = {
    client: McpOAuthConsentClient;
    /** `options.scopes`: what the client requested, capped by what the user may grant. */
    scopeOptions: readonly McpOAuthConsentOption[];
    /** The product's readable resource labels, the same list as its API key form. */
    resources: readonly ApiKeyScopeResource[];
    /** `options.organisations`; the label is the organisation's name. */
    organisations: readonly McpOAuthConsentOption[];
    /** The workspace the grant is confined to, for products that have one. */
    workspaceName?: string;
    canGrant: boolean;
    notices?: readonly string[];
    scopes: readonly string[];
    onScopesChange: (scopes: string[]) => void;
    organisation: string;
    onOrganisationChange: (organisation: string) => void;
    /** `<ApiKeyEffectiveAccessPreview url={…} />` for the current selection: the server's “This client can…”. */
    effectiveAccess?: ReactNode;
    errors?: McpOAuthConsentErrors;
    isProcessing?: boolean;
    onApprove: () => void;
    onDeny: () => void;
    /** Product-specific choices (role, collections) shown after the permissions. */
    children?: ReactNode;
};

/**
 * Picker rows for the offered scopes only. A resource the client did not request has no
 * row, and an offered level the user may not grant stays visible but disabled, so the
 * user can narrow the request and never widen it. The server re-checks every approval.
 */
export function mcpOAuthConsentResources(
    resources: readonly ApiKeyScopeResource[],
    scopeOptions: readonly McpOAuthConsentOption[],
    missingDescription: string,
): ApiKeyScopeResource[] {
    const offered = new Map<
        string,
        { actions: ApiKeyScopeAction[]; disabled: ApiKeyScopeAction[] }
    >();

    for (const option of scopeOptions) {
        if (option.isSensitive || !isApiKeyScope(option.value)) {
            continue;
        }

        const [resource, action] = option.value.split(':') as [
            string,
            ApiKeyScopeAction,
        ];
        const entry = offered.get(resource) ?? { actions: [], disabled: [] };
        entry.actions.push(action);

        if (!option.isGrantable) {
            entry.disabled.push(action);
        }

        offered.set(resource, entry);
    }

    const labelled = new Map(resources.map((row) => [row.resource, row]));

    return [...offered].map(([resource, { actions, disabled }]) => {
        const labelledRow = labelled.get(resource);

        return {
            resource,
            label: labelledRow?.label ?? resource,
            description: labelledRow?.description ?? missingDescription,
            availableActions: (['read', 'write'] as const).filter((action) =>
                actions.includes(action),
            ),
            disabledActions: disabled,
        };
    });
}

/** The starting selection uses only the requested, non-sensitive permission levels. */
export function mcpOAuthConsentDefaultScopes(
    scopeOptions: readonly McpOAuthConsentOption[],
): string[] {
    return mcpOAuthConsentResources([], scopeOptions, '').reduce<string[]>(
        (scopes, row) =>
            withApiKeyAccessLevel(
                scopes,
                row.resource,
                highestGrantableApiKeyAccessLevel(
                    (row.availableActions ?? []).filter(
                        (action) => !row.disabledActions?.includes(action),
                    ),
                ),
            ),
        [],
    );
}

/** Who asks, where the approval returns, and the warnings the package requires. */
function McpOAuthConsentClientSummary({
    client,
}: {
    client: McpOAuthConsentClient;
}) {
    const { t } = useTranslation();

    return (
        <div className="grid gap-2 text-sm">
            <p>
                {t('mcpOAuth.consent.client', {
                    name: client.name,
                    host: client.redirectHost,
                })}
            </p>
            {client.metadataDocumentHost ? (
                <p>
                    {t('mcpOAuth.consent.metadataHost', {
                        host: client.metadataDocumentHost,
                    })}
                </p>
            ) : null}
            {client.operatorName ? (
                <p>
                    {t('mcpOAuth.consent.operator', {
                        name: client.operatorName,
                    })}
                </p>
            ) : null}
            {client.isNameSelfAsserted || client.isRedirectLoopback ? (
                <Alert>
                    <AlertDescription>
                        {client.isNameSelfAsserted ? (
                            <p>{t('mcpOAuth.consent.claimedName')}</p>
                        ) : null}
                        {client.isRedirectLoopback ? (
                            <p>{t('mcpOAuth.consent.loopback')}</p>
                        ) : null}
                    </AlertDescription>
                </Alert>
            ) : null}
        </div>
    );
}

/** The organisation (and workspace) the grant belongs to: a choice only when there are several. */
function McpOAuthConsentTenant({
    organisations,
    organisation,
    workspaceName,
    error,
    isDisabled,
    onOrganisationChange,
}: Pick<
    McpOAuthConsentProps,
    'organisations' | 'organisation' | 'workspaceName' | 'onOrganisationChange'
> & { error?: string; isDisabled: boolean }) {
    const { t } = useTranslation();
    const organisationId = useId();
    const selected = organisations.find(
        (option) => option.value === organisation,
    );

    return (
        <FieldGroup className="gap-3">
            {organisations.length > 1 ? (
                <Field data-invalid={error ? true : undefined}>
                    <FieldLabel htmlFor={organisationId}>
                        {t('mcpOAuth.consent.organisation')} *
                    </FieldLabel>
                    <Select
                        value={organisation}
                        disabled={isDisabled}
                        onValueChange={onOrganisationChange}
                    >
                        <SelectTrigger
                            id={organisationId}
                            aria-invalid={error ? true : undefined}
                        >
                            <SelectValue
                                placeholder={t(
                                    'mcpOAuth.consent.chooseOrganisation',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            {organisations.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                    disabled={!option.isGrantable}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <FieldError>{error}</FieldError>
                </Field>
            ) : organisations.length === 1 ? (
                <dl
                    className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm"
                    data-test="mcp-oauth-tenant"
                >
                    <dt className="text-muted-foreground">
                        {t('mcpOAuth.consent.organisation')}
                    </dt>
                    <dd className="font-medium">
                        {(selected ?? organisations[0]).label}
                    </dd>
                    {workspaceName ? (
                        <>
                            <dt className="text-muted-foreground">
                                {t('mcpOAuth.consent.workspace')}
                            </dt>
                            <dd className="font-medium">{workspaceName}</dd>
                        </>
                    ) : null}
                </dl>
            ) : null}
            {organisations.length !== 1 && workspaceName ? (
                <p className="text-sm text-muted-foreground">
                    {t('mcpOAuth.consent.workspaceLine', {
                        name: workspaceName,
                    })}
                </p>
            ) : null}
            {organisations.length <= 1 && error ? (
                <FieldError>{error}</FieldError>
            ) : null}
        </FieldGroup>
    );
}

/**
 * The MCP OAuth consent body for qiick/laravel-mcp-oauth's `oauth/authorize` page: the
 * client and its return host, the organisation the grant is for, the API key scope picker
 * limited to the requested scopes, the server's “This client can…” summary, Deny / Connect.
 * The page owns the layout, title and form state; the server validates every choice.
 */
export function McpOAuthConsent({
    client,
    scopeOptions,
    resources,
    organisations,
    workspaceName,
    canGrant,
    notices = [],
    scopes,
    onScopesChange,
    organisation,
    onOrganisationChange,
    effectiveAccess,
    errors = {},
    isProcessing = false,
    onApprove,
    onDeny,
    children,
}: McpOAuthConsentProps) {
    const { t } = useTranslation();
    const effectiveAccessTitleId = useId();
    const pickerResources = mcpOAuthConsentResources(
        resources,
        scopeOptions,
        t('apiKeys.scopes.missingDescription'),
    );
    const sensitiveOptions = scopeOptions.filter(
        (option) => option.isSensitive,
    );
    const hasBrainWrite = scopes.includes('brain:write');
    // Publishing and deletion extend Brain Write. Administration does not.
    const isAvailable = (option: { value: string }, hasWrite: boolean) =>
        hasWrite || option.value.startsWith('admin:');
    const sensitiveScopeLabels: Record<string, string> = {
        'brain-publish:write': t('mcpOAuth.consent.publishScope'),
        'brain-delete:write': t('mcpOAuth.consent.deleteScope'),
        'admin:read': t('mcpOAuth.consent.adminReadScope'),
        'admin:write': t('mcpOAuth.consent.adminWriteScope'),
    };
    const isOrganisationMissing = organisations.length > 1 && !organisation;
    const canApprove =
        canGrant &&
        !isProcessing &&
        !isOrganisationMissing &&
        pickerResources.some(
            (row) => apiKeyAccessLevel(scopes, row.resource) !== 'none',
        );

    return (
        <form
            className="grid gap-6"
            aria-label={t('mcpOAuth.consent.formLabel')}
            data-test="mcp-oauth-consent"
            onSubmit={(event) => {
                event.preventDefault();

                if (canApprove) {
                    onApprove();
                }
            }}
        >
            <McpOAuthConsentClientSummary client={client} />

            <McpOAuthConsentTenant
                organisations={organisations}
                organisation={organisation}
                workspaceName={workspaceName}
                error={errors.organisation}
                isDisabled={isProcessing}
                onOrganisationChange={onOrganisationChange}
            />

            {notices.map((notice) => (
                <FieldDescription key={notice}>{notice}</FieldDescription>
            ))}

            {canGrant ? (
                <>
                    <ApiKeyScopePicker
                        resources={pickerResources}
                        value={scopes.filter(
                            (scope) =>
                                !sensitiveOptions.some(
                                    (option) => option.value === scope,
                                ),
                        )}
                        error={errors.scopes}
                        isDisabled={isProcessing}
                        legend={t('mcpOAuth.consent.access')}
                        description={t('mcpOAuth.consent.accessDescription')}
                        onChange={(selection) =>
                            onScopesChange([
                                ...selection,
                                ...sensitiveOptions
                                    .filter(
                                        (option) =>
                                            scopes.includes(option.value) &&
                                            isAvailable(
                                                option,
                                                selection.includes(
                                                    'brain:write',
                                                ),
                                            ),
                                    )
                                    .map((option) => option.value),
                            ])
                        }
                    />
                    {sensitiveOptions.length > 0 && !hasBrainWrite && (
                        <FieldDescription>
                            {t('mcpOAuth.consent.sensitiveRequiresWrite')}
                        </FieldDescription>
                    )}
                    {sensitiveOptions.map((option) => {
                        const inputId = `${effectiveAccessTitleId}-${option.value}`;
                        return (
                            <Field key={option.value} orientation="horizontal">
                                <input
                                    type="checkbox"
                                    id={inputId}
                                    className="size-4 accent-primary"
                                    checked={scopes.includes(option.value)}
                                    disabled={
                                        isProcessing ||
                                        !option.isGrantable ||
                                        !isAvailable(option, hasBrainWrite)
                                    }
                                    onChange={(event) =>
                                        onScopesChange(
                                            event.target.checked
                                                ? [...scopes, option.value]
                                                : scopes.filter(
                                                      (scope) =>
                                                          scope !==
                                                          option.value,
                                                  ),
                                        )
                                    }
                                />
                                <FieldLabel htmlFor={inputId}>
                                    {sensitiveScopeLabels[option.value] ??
                                        option.value}
                                </FieldLabel>
                            </Field>
                        );
                    })}
                    {children}
                    {effectiveAccess ? (
                        <section
                            className="grid gap-2"
                            aria-labelledby={effectiveAccessTitleId}
                        >
                            <h3
                                id={effectiveAccessTitleId}
                                className="text-sm font-medium"
                            >
                                {t('mcpOAuth.consent.effectiveAccess')}
                            </h3>
                            {effectiveAccess}
                        </section>
                    ) : null}
                </>
            ) : (
                <FieldDescription>
                    {t('mcpOAuth.consent.unavailable')}
                </FieldDescription>
            )}

            <FieldError>{errors.auth_token}</FieldError>

            <div className="flex flex-wrap justify-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    disabled={isProcessing}
                    onClick={onDeny}
                >
                    {t('mcpOAuth.consent.deny')}
                </Button>
                <Button type="submit" disabled={!canApprove}>
                    {t('mcpOAuth.consent.approve')}
                </Button>
            </div>
        </form>
    );
}
