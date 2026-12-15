import { useForm, usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import KeysController from '@/actions/App/Http/Controllers/Settings/KeysController';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import {
    ApiKeyForm,
    apiKeyExpiryBounds,
} from '@/components/api-keys/api-key-form';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
import { BrainAccessFields } from '@/components/brain/brain-access-fields';
import { FormFooterActions } from '@/components/form-footer-actions';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import { Button } from '@/components/ui/button';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { FieldHelp } from '@/components/ui/field-help';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { apiKeyAccessLevel } from '@/lib/api-key-scopes';
import { effectiveAccess } from '@/routes/api-keys';

type BrainKeyFormValues = ApiKeyFormValues & {
    principal: string;
    agent_name: string;
    role: string;
    max_visibility: string;
    areas: string[];
    path_prefix: string;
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
};

/**
 * Issue an API key in the active Brain perimeter from a right drawer (forms.md:
 * more than ~3 fields). The plain-text secret is shown once afterwards in
 * ApiKeySecretDialog.
 */
export function ApiKeyCreateDialog({
    open,
    onOpenChange,
    areaOptions,
    canIssueWriteKey,
    canIssuePublishKey = false,
    canIssueDeleteKey = false,
    keyExpiry,
    timeZone,
    onIssued,
}: {
    open: boolean;
    onOpenChange: (isOpen: boolean) => void;
    areaOptions: string[];
    canIssueWriteKey: boolean;
    canIssuePublishKey?: boolean;
    canIssueDeleteKey?: boolean;
    keyExpiry: ApiKeyExpiry;
    timeZone: string;
    onIssued: (flash: Record<string, unknown>) => void;
}) {
    const returnFocus = useReturnFocus();
    const { t } = useTranslation();
    const { instituta } = usePage().props;
    const form = useForm<BrainKeyFormValues>(EMPTY_API_KEY_FORM);
    const perimeter = instituta?.perimeter;
    const perimeterName =
        instituta?.label ??
        instituta?.scopes.find(
            (scopeOption) =>
                perimeter !== null &&
                perimeter !== undefined &&
                scopeOption.scope_type === perimeter.scope_type &&
                scopeOption.scope_id === perimeter.scope_id,
        )?.label ??
        null;
    const perimeterType = perimeter?.scope_type;
    const canChangePerimeter = (instituta?.scopes.length ?? 0) > 1;
    const canGrantWrite = canIssueWriteKey && form.data.role !== 'guest';
    const previewQuery = new URLSearchParams({
        principal: form.data.principal,
        role: form.data.role,
        max_visibility: form.data.max_visibility,
        path_prefix: form.data.path_prefix,
    });

    for (const scope of form.data.scopes) {
        previewQuery.append('scopes[]', scope);
    }

    for (const area of form.data.areas) {
        previewQuery.append('areas[]', area);
    }

    const scopeDescription =
        form.data.role === 'guest'
            ? t('brain.keys.guestWriteDisabled')
            : !canIssueWriteKey
              ? t('brain.keys.issuerWriteDisabled')
              : t('brain.keys.scopeDescription');

    const hasIssuedKey = useRef(false);

    useEffect(() => {
        if (open) {
            const { initialValue } = apiKeyExpiryBounds(new Date(), {
                timeZone,
                maximumDays: keyExpiry.maximumDays,
            });
            const seeded = {
                ...EMPTY_API_KEY_FORM,
                expires_at: initialValue,
            };
            form.setDefaults(seeded);
            form.setData(seeded);
            form.clearErrors();
            hasIssuedKey.current = false;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [open, keyExpiry.maximumDays, timeZone]);

    const submit = (expiryInstant: Date): void => {
        const access = apiKeyAccessLevel(form.data.scopes, 'brain');

        if (access === 'none' || (access === 'write' && !canGrantWrite)) {
            form.setError(
                'scopes',
                access === 'none'
                    ? t('brain.keys.scopeRequired')
                    : t('apiKeys.scopes.unavailableLevel'),
            );

            return;
        }

        const ipAddresses = form.data.ip_allowlist
            .split(/[\s,]+/)
            .filter((ipAddress) => ipAddress !== '');

        // The issuing endpoint maps this consent flag to the existing Brain scopes.
        // Its role, scope, visibility and expiry checks remain authoritative.
        form.transform((values) => ({
            name: values.name,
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
            sources_access: apiKeyAccessLevel(values.scopes, 'sources'),
        }));

        form.post(KeysController.store.url(), {
            preserveScroll: true,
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

                        <DrawerBody>
                            {perimeterName !== null &&
                            perimeterType !== undefined ? (
                                <div
                                    className="mb-6 space-y-1"
                                    data-test="api-key-perimeter"
                                >
                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <p className="text-sm text-foreground">
                                            {t(
                                                'apiKeys.form.perimeterWorksIn',
                                                {
                                                    name: perimeterName,
                                                    type: t(
                                                        `brain.scope.types.${perimeterType}`,
                                                    ),
                                                },
                                            )}
                                        </p>
                                        <FieldHelp
                                            label={t(
                                                'apiKeys.form.perimeterHelpLabel',
                                            )}
                                        >
                                            {t('apiKeys.form.perimeterHelp')}
                                        </FieldHelp>
                                        {canChangePerimeter ? (
                                            <Button
                                                type="button"
                                                variant="link"
                                                className="h-auto px-0 text-sm"
                                                data-test="api-key-perimeter-change"
                                                onClick={() => {
                                                    form.reset();
                                                    onOpenChange(false);
                                                    window.setTimeout(() => {
                                                        document
                                                            .querySelector<HTMLElement>(
                                                                '[data-test="scope-switcher"]',
                                                            )
                                                            ?.click();
                                                    }, 150);
                                                }}
                                            >
                                                {t(
                                                    'apiKeys.form.perimeterChange',
                                                )}
                                            </Button>
                                        ) : null}
                                    </div>
                                </div>
                            ) : null}

                            <ApiKeyForm
                                id="api-key-create-form"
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
                                isProcessing={form.processing}
                                resources={[
                                    {
                                        resource: 'brain',
                                        label: t('brain.keys.resourceLabel'),
                                        description: scopeDescription,
                                        availableActions: ['read', 'write'],
                                        disabledActions: canGrantWrite
                                            ? []
                                            : ['write'],
                                    },
                                    {
                                        resource: 'sources',
                                        label: t(
                                            'brain.keys.sourcesResourceLabel',
                                        ),
                                        description: t(
                                            'brain.keys.sourcesScopeDescription',
                                        ),
                                        availableActions: ['read', 'write'],
                                        disabledActions:
                                            form.data.role === 'owner'
                                                ? []
                                                : ['write'],
                                    },
                                    ...(
                                        [
                                            [
                                                'brain-publish',
                                                t('brain.keys.nativePublish'),
                                                canIssuePublishKey,
                                            ],
                                            [
                                                'brain-delete',
                                                t('brain.keys.nativeDelete'),
                                                canIssueDeleteKey,
                                            ],
                                        ] as const
                                    )
                                        .filter(([, , isAllowed]) => isAllowed)
                                        .map(([resource, label]) => ({
                                            resource,
                                            label,
                                            availableActions: [
                                                'write',
                                            ] as const,
                                            disabledActions:
                                                canGrantWrite &&
                                                apiKeyAccessLevel(
                                                    form.data.scopes,
                                                    'brain',
                                                ) === 'write'
                                                    ? []
                                                    : (['write'] as const),
                                        })),
                                ]}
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
                                            areaOptions={areaOptions}
                                            isProcessing={form.processing}
                                            onFieldChange={(field, value) => {
                                                form.setData(
                                                    field,
                                                    value as BrainKeyFormValues[typeof field],
                                                );
                                            }}
                                            onClearErrors={(...fields) => {
                                                form.clearErrors(
                                                    ...(fields as (keyof BrainKeyFormValues)[]),
                                                );
                                            }}
                                        />
                                        <ApiKeyEffectiveAccessPreview
                                            url={`${effectiveAccess.url()}?${previewQuery}`}
                                        />
                                    </>
                                }
                            />
                        </DrawerBody>

                        <DrawerFooter>
                            <FormFooterActions
                                primaryLabel={t('apiKeys.form.create')}
                                primaryIcon={<KeyRound />}
                                primaryType="submit"
                                primaryForm="api-key-create-form"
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
