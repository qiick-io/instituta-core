import type { TFunction } from 'i18next';
import { useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import KeysController from '@/actions/App/Http/Controllers/Settings/KeysController';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import { ApiKeyForm } from '@/components/api-keys/api-key-form';
import type {
    ApiKeyScopePickerChange,
    ApiKeyScopeResource,
} from '@/components/api-keys/api-key-scope-picker';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
import {
    ApiKeyCreationScopeField,
    useApiKeyScopeOptions,
} from '@/components/brain/api-key-creation-scope';
import type { ApiKeyCreationScope } from '@/components/brain/api-key-creation-scope';
import { BrainAccessFields } from '@/components/brain/brain-access-fields';
import { FormFooterActions } from '@/components/form-footer-actions';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { apiKeyExpiryBounds } from '@/lib/api-key-expiry';
import { apiKeyAccessLevel, withApiKeyAccessLevel } from '@/lib/api-key-scopes';
import { scheduleFocusFirstInvalidField } from '@/lib/focus-first-invalid';
import { effectiveAccess } from '@/routes/api-keys';

type BrainKeyFormValues = ApiKeyFormValues & {
    principal: string;
    agent_name: string;
    role: string;
    max_visibility: string;
    areas: string[];
    path_prefix: string;
    scope_type: string;
    scope_id: string;
};

export type ApiKeyExpiry = {
    defaultDate: string;
    maximumDate: string;
    maximumDays: number;
};

const EMPTY_API_KEY_FORM: BrainKeyFormValues = {
    name: '',
    scopes: ['brain:read'],
    expires_at: '',
    ip_allowlist: '',
    rate_limit_per_minute: '',
    principal: 'agent',
    agent_name: '',
    role: 'member',
    max_visibility: 'internal',
    areas: [],
    path_prefix: '',
    scope_type: '',
    scope_id: '',
};

const CREATE_FORM_ID = 'api-key-create-form';

/**
 * Publish and delete stay disabled until Brain is Write, so the picker's
 * Maximum available pass cannot grant them on the same click that raises Brain.
 * A Set all to Write or Maximum available preset may grant them after Brain is
 * Write, and only when the issuer can currently delegate those scopes. Changing
 * one row never grants them. Lowering Brain drops them again. A new form still
 * starts at Brain Read with both grants off.
 */
function scopesAfterPermissionChange(
    nextScopes: readonly string[],
    options: ReturnType<typeof useApiKeyScopeOptions>['options'],
    role: string,
    change?: ApiKeyScopePickerChange,
): string[] {
    if (apiKeyAccessLevel(nextScopes, 'brain') !== 'write') {
        return nextScopes.filter(
            (scope) =>
                !scope.startsWith('brain-publish:') &&
                !scope.startsWith('brain-delete:'),
        );
    }

    const isGrantingPreset =
        change?.preset === 'maximum' || change?.preset === 'write';
    const canGrantWrite =
        (options?.canIssueWriteKey ?? false) && role !== 'guest';

    if (!isGrantingPreset || !canGrantWrite) {
        return [...nextScopes];
    }

    let scopes = [...nextScopes];

    if (options?.canIssuePublishKey) {
        scopes = withApiKeyAccessLevel(scopes, 'brain-publish', 'write');
    }

    if (options?.canIssueDeleteKey) {
        scopes = withApiKeyAccessLevel(scopes, 'brain-delete', 'write');
    }

    return scopes;
}

function accessPreviewQuery(values: BrainKeyFormValues): string {
    const previewQuery = new URLSearchParams({
        scope_type: values.scope_type,
        scope_id: values.scope_id,
        principal: values.principal,
        role: values.role,
        max_visibility: values.max_visibility,
        path_prefix: values.path_prefix,
    });

    for (const scope of values.scopes) {
        previewQuery.append('scopes[]', scope);
    }

    for (const area of values.areas) {
        previewQuery.append('areas[]', area);
    }

    return previewQuery.toString();
}

function permissionResources(
    values: BrainKeyFormValues,
    options: ReturnType<typeof useApiKeyScopeOptions>['options'],
    t: TFunction,
): ApiKeyScopeResource[] {
    const canIssueWriteKey = options?.canIssueWriteKey ?? false;
    const canIssuePublishKey = options?.canIssuePublishKey ?? false;
    const canIssueDeleteKey = options?.canIssueDeleteKey ?? false;
    const canGrantWrite = canIssueWriteKey && values.role !== 'guest';
    const scopeDescription =
        values.role === 'guest'
            ? t('brain.keys.scopeDescriptionGuest')
            : !canIssueWriteKey
              ? t('brain.keys.scopeDescriptionIssuerReadOnly')
              : t('brain.keys.scopeDescription');

    return [
        {
            resource: 'brain',
            label: t('brain.keys.resourceLabel'),
            description: scopeDescription,
            availableActions: ['read', 'write'],
            disabledActions: canGrantWrite ? [] : ['write'],
        },
        {
            resource: 'sources',
            label: t('brain.keys.sourcesResourceLabel'),
            description: t('brain.keys.sourcesScopeDescription'),
            availableActions: ['read', 'write'],
            disabledActions: values.role === 'owner' ? [] : ['write'],
        },
        ...(options?.canIssueReviewKey
            ? [
                  {
                      resource: 'brain-review',
                      label: t('brain.keys.reviewResourceLabel'),
                      description: t('brain.keys.reviewScopeDescription'),
                      availableActions: ['read', 'write'] as const,
                  },
              ]
            : []),
        ...(options?.canIssueAdminKey
            ? [
                  {
                      resource: 'admin',
                      label: t('brain.keys.adminResourceLabel'),
                      description: t('brain.keys.adminScopeDescription'),
                      availableActions: ['read', 'write'] as const,
                      // The server refuses the scope on a key limited to areas or a folder.
                      disabledActions:
                          values.areas.length > 0 ||
                          values.path_prefix.trim() !== ''
                              ? (['read', 'write'] as const)
                              : [],
                  },
              ]
            : []),
        ...(
            [
                [
                    'brain-publish',
                    t('brain.keys.nativePublish'),
                    t('brain.keys.nativePublishDescription'),
                    t('brain.keys.nativePublishHelpLabel'),
                    t('brain.keys.nativePublishHelp'),
                    canIssuePublishKey,
                ],
                [
                    'brain-delete',
                    t('brain.keys.nativeDelete'),
                    t('brain.keys.nativeDeleteDescription'),
                    t('brain.keys.nativeDeleteHelpLabel'),
                    t('brain.keys.nativeDeleteHelp'),
                    canIssueDeleteKey,
                ],
            ] as const
        )
            .filter(([, , , , , isAllowed]) => isAllowed)
            .map(([resource, label, description, helpLabel, help]) => ({
                resource,
                label,
                description,
                helpLabel,
                help,
                availableActions: ['write'] as const,
                disabledActions:
                    canGrantWrite &&
                    apiKeyAccessLevel(values.scopes, 'brain') === 'write'
                        ? []
                        : (['write'] as const),
            })),
    ];
}

/**
 * Brain No access and Read both become `can_write: false` on the wire, and the
 * issuing endpoint always grants at least `brain:read`. Refuse No access here
 * so the shared form cannot issue a key the picker described as withheld.
 */
function createApiKeyFormErrors(
    values: BrainKeyFormValues,
    options: ReturnType<typeof useApiKeyScopeOptions>['options'],
    resources: readonly ApiKeyScopeResource[],
    t: TFunction,
): Partial<Record<keyof BrainKeyFormValues, string>> {
    const errors: Partial<Record<keyof BrainKeyFormValues, string>> = {};

    if (values.scope_id === '') {
        errors.scope_id = t('brain.keys.selectScope');
    } else if (options === undefined) {
        errors.scope_id = t('brain.keys.scopeLoading');
    } else if (options === null) {
        errors.scope_id = t('brain.keys.scopeUnavailable');
    }

    if (apiKeyAccessLevel(values.scopes, 'brain') === 'none') {
        errors.scopes = t('brain.keys.scopeRequired');
    } else if (
        options &&
        values.scopes.some((scope) => {
            const resource = resources.find((option) =>
                scope.startsWith(`${option.resource}:`),
            );

            if (!resource) {
                return true;
            }

            const level = apiKeyAccessLevel(values.scopes, resource.resource);

            return (
                level !== 'none' &&
                Boolean(resource.disabledActions?.includes(level))
            );
        })
    ) {
        errors.scopes = t('apiKeys.scopes.unavailableLevel');
    }

    if (values.principal === 'agent' && values.agent_name.trim() === '') {
        errors.agent_name = t('brain.keys.agentNameRequired');
    }

    return errors;
}

function issuePayload(values: BrainKeyFormValues, expiryInstant: Date) {
    const access = apiKeyAccessLevel(values.scopes, 'brain');
    const ipAddresses = values.ip_allowlist
        .split(/[\s,]+/)
        .filter((ipAddress) => ipAddress !== '');

    // The issuing endpoint maps this consent flag to the existing Brain scopes.
    // Its role, scope, visibility and expiry checks remain authoritative.
    return {
        name: values.name,
        scope_type: values.scope_type,
        scope_id: values.scope_id,
        principal: values.principal,
        agent_name: values.agent_name,
        role: values.role,
        max_visibility: values.max_visibility,
        areas: values.areas,
        path_prefix: values.path_prefix,
        expires_at: expiryInstant.toISOString(),
        ip_allowlist: ipAddresses.length === 0 ? null : ipAddresses,
        rate_limit_per_minute:
            values.rate_limit_per_minute === ''
                ? null
                : Number(values.rate_limit_per_minute),
        can_write: access === 'write',
        can_publish:
            access === 'write' &&
            apiKeyAccessLevel(values.scopes, 'brain-publish') === 'write',
        can_delete:
            access === 'write' &&
            apiKeyAccessLevel(values.scopes, 'brain-delete') === 'write',
        review_access: apiKeyAccessLevel(values.scopes, 'brain-review'),
        admin_access: apiKeyAccessLevel(values.scopes, 'admin'),
        sources_access: apiKeyAccessLevel(values.scopes, 'sources'),
    };
}

/**
 * Issue an API key in the chosen Brain scope from a right drawer (forms.md:
 * more than ~3 fields). The plain-text secret is shown once afterwards in
 * ApiKeySecretDialog.
 */
export function ApiKeyCreateDialog({
    open,
    onOpenChange,
    creationScopes,
    initialScope,
    keyExpiry,
    timeZone,
    onIssued,
}: {
    open: boolean;
    onOpenChange: (isOpen: boolean) => void;
    creationScopes: ApiKeyCreationScope[];
    initialScope?: ApiKeyCreationScope;
    keyExpiry: ApiKeyExpiry;
    timeZone: string;
    onIssued: (flash: Record<string, unknown>) => void;
}) {
    const returnFocus = useReturnFocus();
    const { t } = useTranslation();
    const form = useForm<BrainKeyFormValues>(EMPTY_API_KEY_FORM);
    const { scope_type, scope_id } = form.data;
    const { options, refreshOptions } = useApiKeyScopeOptions(
        scope_type,
        open ? scope_id : '',
    );
    const resources = permissionResources(form.data, options, t);
    const hasIssuedKey = useRef(false);
    const initialScopeType = initialScope?.scope_type ?? '';
    const initialScopeId = initialScope?.scope_id ?? '';

    useEffect(() => {
        if (open) {
            const { initialValue } = apiKeyExpiryBounds(new Date(), {
                timeZone,
                maximumDays: keyExpiry.maximumDays,
            });
            const seeded = {
                ...EMPTY_API_KEY_FORM,
                expires_at: initialValue,
                scope_type: initialScopeType,
                scope_id: initialScopeId,
            };
            form.setDefaults(seeded);
            form.setData(seeded);
            form.clearErrors();
            hasIssuedKey.current = false;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [
        open,
        keyExpiry.maximumDays,
        timeZone,
        initialScopeType,
        initialScopeId,
    ]);

    const changeScope = (scope: ApiKeyCreationScope): void => {
        refreshOptions();
        form.setData((current) => ({
            ...current,
            scope_type: scope.scope_type,
            scope_id: scope.scope_id,
            scopes: EMPTY_API_KEY_FORM.scopes,
            areas: [],
            path_prefix: '',
        }));
        form.clearErrors(
            'scope_type',
            'scope_id',
            'scopes',
            'areas',
            'path_prefix',
            'max_visibility',
        );
    };

    const submit = (expiryInstant: Date): void => {
        form.transform((values) => issuePayload(values, expiryInstant));

        form.post(KeysController.store.url(), {
            preserveScroll: true,
            onError: (errors) =>
                scheduleFocusFirstInvalidField({
                    getRoot: () => document.getElementById(CREATE_FORM_ID),
                    errors,
                    summary: t('a11y.fixHighlightedFields'),
                }),
            onSuccess: (page) => {
                hasIssuedKey.current = true;
                onOpenChange(false);
                onIssued(page.flash);
            },
        });
    };

    const ipAllowlistError =
        form.errors.ip_allowlist ??
        Object.entries(form.errors).find(([field]) =>
            field.startsWith('ip_allowlist'),
        )?.[1];
    const createFormErrorMessages = Object.entries(form.errors).filter(
        ([, message]) => Boolean(message),
    );

    const refuseInvalidCreate = (event: FormEvent<HTMLDivElement>): void => {
        if (
            !(event.target instanceof HTMLFormElement) ||
            event.target.id !== CREATE_FORM_ID
        ) {
            return;
        }

        const nextErrors = createApiKeyFormErrors(
            form.data,
            options,
            resources,
            t,
        );

        if (Object.keys(nextErrors).length === 0) {
            return;
        }

        // The shared form only runs native validity. Product rules such as Brain
        // No access and the agent name must stop submit before that handler.
        event.preventDefault();
        event.stopPropagation();
        form.clearErrors();
        form.setError(nextErrors);
        scheduleFocusFirstInvalidField({
            getRoot: () => document.getElementById(CREATE_FORM_ID),
            errors: nextErrors,
            summary: t('a11y.fixHighlightedFields'),
            fallbackSelector: `#${CREATE_FORM_ID}-validation-summary`,
        });
    };

    return (
        <UnsavedChangesGuard
            isDirty={form.isDirty}
            onDiscard={() => form.reset()}
        >
            {(confirmLeave) => (
                <Drawer
                    direction="right"
                    open={open}
                    onOpenChange={(isOpen) => {
                        if (isOpen) {
                            onOpenChange(true);

                            return;
                        }

                        if (form.processing) {
                            return;
                        }

                        confirmLeave(() => onOpenChange(false));
                    }}
                >
                    <DrawerContent
                        onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                        onCloseAutoFocus={(event) => {
                            if (hasIssuedKey.current) {
                                event.preventDefault();

                                return;
                            }

                            returnFocus.onCloseAutoFocus(event);
                        }}
                        className="sm:max-w-lg"
                        data-test="api-key-create-dialog"
                    >
                        <DrawerHeader>
                            <DrawerTitle>
                                {t('apiKeys.form.create')}
                            </DrawerTitle>
                            <DrawerDescription>
                                {t('apiKeys.form.createDescription', {
                                    maximum: keyExpiry.maximumDays,
                                })}
                            </DrawerDescription>
                        </DrawerHeader>

                        <DrawerBody onSubmitCapture={refuseInvalidCreate}>
                            {createFormErrorMessages.length > 0 && (
                                <div
                                    id={`${CREATE_FORM_ID}-validation-summary`}
                                    tabIndex={-1}
                                    className="mb-4 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive"
                                >
                                    <p className="font-medium">
                                        {t('a11y.fixHighlightedFields')}
                                    </p>
                                    <ul className="mt-2 list-disc space-y-1 pl-5">
                                        {createFormErrorMessages.map(
                                            ([field, message]) => (
                                                <li key={field}>{message}</li>
                                            ),
                                        )}
                                    </ul>
                                </div>
                            )}
                            <ApiKeyForm
                                id={CREATE_FORM_ID}
                                values={form.data}
                                errors={{
                                    ...form.errors,
                                    ip_allowlist: ipAllowlistError,
                                }}
                                onFieldChange={(field, value) => {
                                    form.setData((current) => ({
                                        ...current,
                                        [field]: value,
                                    }));
                                    form.clearErrors(field);
                                }}
                                onScopesChange={(scopes, change) => {
                                    form.setData((current) => ({
                                        ...current,
                                        scopes: scopesAfterPermissionChange(
                                            scopes,
                                            options,
                                            current.role,
                                            change,
                                        ),
                                    }));
                                    form.clearErrors('scopes');
                                }}
                                isProcessing={form.processing}
                                resources={resources}
                                expiry={{
                                    timeZone,
                                    maximumDays: keyExpiry.maximumDays,
                                }}
                                onSubmit={submit}
                                afterPermissions={
                                    <>
                                        <BrainAccessFields
                                            values={form.data}
                                            errors={form.errors}
                                            areaOptions={
                                                options?.areaOptions ?? []
                                            }
                                            areaNames={options?.areaNames}
                                            isProcessing={form.processing}
                                            onFieldChange={(field, value) => {
                                                form.setData(
                                                    field,
                                                    value as BrainKeyFormValues[typeof field],
                                                );
                                                form.clearErrors(field);
                                            }}
                                            onClearErrors={(...fields) => {
                                                form.clearErrors(
                                                    ...(fields as (keyof BrainKeyFormValues)[]),
                                                );
                                            }}
                                        />
                                        {options && (
                                            <ApiKeyEffectiveAccessPreview
                                                url={`${effectiveAccess.url()}?${accessPreviewQuery(form.data)}`}
                                            />
                                        )}
                                    </>
                                }
                            >
                                <ApiKeyCreationScopeField
                                    scopes={creationScopes}
                                    scopeType={scope_type}
                                    scopeId={scope_id}
                                    onChange={changeScope}
                                    error={
                                        form.errors.scope_id ??
                                        form.errors.scope_type
                                    }
                                    status={
                                        scope_id === ''
                                            ? 'idle'
                                            : options === null
                                              ? 'unavailable'
                                              : options === undefined
                                                ? 'loading'
                                                : 'idle'
                                    }
                                    onRetry={() => {
                                        form.clearErrors('scope_id');
                                        refreshOptions();
                                    }}
                                    isProcessing={form.processing}
                                />
                            </ApiKeyForm>
                        </DrawerBody>

                        <DrawerFooter>
                            <FormFooterActions
                                primaryLabel={t('apiKeys.form.create')}
                                primaryIcon={<KeyRound />}
                                primaryType="submit"
                                primaryForm={CREATE_FORM_ID}
                                isProcessing={form.processing}
                                onCancel={() =>
                                    confirmLeave(() => onOpenChange(false))
                                }
                                data-test="api-key-create"
                                primaryDataTest="api-key-create-submit"
                            />
                        </DrawerFooter>
                    </DrawerContent>
                </Drawer>
            )}
        </UnsavedChangesGuard>
    );
}
