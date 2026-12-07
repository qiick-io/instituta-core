import { useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import KeysController from '@/actions/App/Http/Controllers/Settings/KeysController';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import { ApiKeyForm } from '@/components/api-keys/api-key-form';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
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

/** Convert an expiry instant to a minute-precision value in the device's time zone. */
function expiryWallTime(timestamp: number): string {
    const expiresAt = new Date(timestamp);
    const offsetMilliseconds = expiresAt.getTimezoneOffset() * 60_000;

    return new Date(timestamp - offsetMilliseconds).toISOString().slice(0, 16);
}

/** Base the form's default and bounds on the instant the drawer opens. */
function expiryWindow(maximumDays: number) {
    const now = Date.now();
    const dayMilliseconds = 24 * 60 * 60 * 1_000;
    const defaultDays = Math.min(90, maximumDays);

    return {
        defaultExpiry: expiryWallTime(now + defaultDays * dayMilliseconds),
        min: expiryWallTime(now + 60_000),
        max: expiryWallTime(now + maximumDays * dayMilliseconds),
    };
}

/**
 * The expiry picker returns wall time in the browser's timezone.
 * Send ISO 8601 with the browser's offset so a 09:30 pick stays 09:30 in that zone.
 */
function datetimeLocalToIsoWithOffset(value: string): string {
    const localDate = new Date(value);
    const offsetMinutes = -localDate.getTimezoneOffset();
    const sign = offsetMinutes >= 0 ? '+' : '-';
    const absoluteMinutes = Math.abs(offsetMinutes);
    const offsetHours = String(Math.floor(absoluteMinutes / 60)).padStart(
        2,
        '0',
    );
    const offsetMins = String(absoluteMinutes % 60).padStart(2, '0');
    const pad = (part: number): string => String(part).padStart(2, '0');

    return (
        `${localDate.getFullYear()}-${pad(localDate.getMonth() + 1)}-${pad(localDate.getDate())}` +
        `T${pad(localDate.getHours())}:${pad(localDate.getMinutes())}:${pad(localDate.getSeconds())}` +
        `${sign}${offsetHours}:${offsetMins}`
    );
}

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
    keyExpiry,
    onIssued,
}: {
    open: boolean;
    onOpenChange: (isOpen: boolean) => void;
    areaOptions: string[];
    canIssueWriteKey: boolean;
    keyExpiry: ApiKeyExpiry;
    onIssued: (flash: Record<string, unknown>) => void;
}) {
    const returnFocus = useReturnFocus();
    const { t } = useTranslation();
    const form = useForm<BrainKeyFormValues>(EMPTY_API_KEY_FORM);
    const [expiryBounds, setExpiryBounds] = useState(() =>
        expiryWindow(keyExpiry.maximumDays),
    );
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
            const bounds = expiryWindow(keyExpiry.maximumDays);
            setExpiryBounds(bounds);
            const seeded = {
                ...EMPTY_API_KEY_FORM,
                expires_at: bounds.defaultExpiry,
            };
            form.setDefaults(seeded);
            form.setData(seeded);
            form.clearErrors();
            hasIssuedKey.current = false;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [open, keyExpiry.maximumDays]);

    const submit = (): void => {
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
            expires_at:
                values.expires_at === ''
                    ? null
                    : datetimeLocalToIsoWithOffset(values.expires_at),
            ip_allowlist: ipAddresses.length === 0 ? null : ipAddresses,
            rate_limit_per_minute:
                values.rate_limit_per_minute === ''
                    ? null
                    : Number(values.rate_limit_per_minute),
            can_write: access === 'write',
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
                            <DrawerTitle>{t('brain.keys.create')}</DrawerTitle>
                            <DrawerDescription>
                                {t('brain.keys.createDescription', {
                                    maximum: keyExpiry.maximumDays,
                                })}
                            </DrawerDescription>
                        </DrawerHeader>

                        <DrawerBody>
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
                                ]}
                                expiry={{
                                    hasTime: true,
                                    isRequired: true,
                                    min: expiryBounds.min,
                                    max: expiryBounds.max,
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
                                primaryLabel={t('brain.keys.create')}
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
