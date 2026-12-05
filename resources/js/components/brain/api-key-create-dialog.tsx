import { useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import KeysController from '@/actions/App/Http/Controllers/Settings/KeysController';
import { ApiKeyForm } from '@/components/api-keys/api-key-form';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
import { AreaLimitsFields } from '@/components/brain/area-limits-fields';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    NativeSelect,
    NativeSelectOption,
} from '@/components/ui/native-select';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { apiKeyAccessLevel } from '@/lib/api-key-scopes';
import { STRING_LIMITS } from '@/lib/string-limits';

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

/** Base the form's default and bounds on the instant the dialog opens. */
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

/** Issue an API key in the active Brain perimeter, with the shared form and Brain-specific fields. */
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
    const writeDisabledReason = !canIssueWriteKey
        ? t('brain.keys.writeDisabled')
        : form.data.role === 'guest'
          ? t('brain.keys.guestWriteDisabled')
          : null;
    const scopeDescription =
        writeDisabledReason ?? t('brain.keys.scopeDescription');

    useEffect(() => {
        if (open) {
            const bounds = expiryWindow(keyExpiry.maximumDays);
            setExpiryBounds(bounds);
            form.setData({
                ...EMPTY_API_KEY_FORM,
                expires_at: bounds.defaultExpiry,
            });
            form.clearErrors();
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
                onOpenChange(false);
                onIssued(page.flash);
            },
        });
    };

    const selectField = (
        key: 'principal' | 'max_visibility' | 'role',
        label: string,
        options: { value: string; label: string }[],
        hint?: string,
    ) => (
        <Field data-invalid={form.errors[key] ? true : undefined}>
            <FieldLabel htmlFor={`api_key_${key}`}>
                {label}
                {key === 'role' ? (
                    <span aria-hidden="true">{' *'}</span>
                ) : null}
            </FieldLabel>
            <NativeSelect
                id={`api_key_${key}`}
                value={form.data[key]}
                disabled={form.processing}
                aria-required={key === 'role' ? 'true' : undefined}
                onChange={(event) => {
                    form.setData(key, event.target.value);

                    if (key === 'role') {
                        form.clearErrors('role', 'scopes');
                    } else {
                        form.clearErrors(key);
                    }
                }}
                aria-describedby={hint ? `api-key-${key}-hint` : undefined}
            >
                {options.map((option) => (
                    <NativeSelectOption key={option.value} value={option.value}>
                        {option.label}
                    </NativeSelectOption>
                ))}
            </NativeSelect>
            {hint ? (
                <FieldDescription id={`api-key-${key}-hint`}>
                    {hint}
                </FieldDescription>
            ) : null}
            <FieldError>{form.errors[key]}</FieldError>
        </Field>
    );

    const ipAllowlistError =
        form.errors.ip_allowlist ??
        Object.entries(form.errors).find(([field]) =>
            field.startsWith('ip_allowlist'),
        )?.[1];

    return (
        <Dialog
            open={open}
            onOpenChange={(isOpen) => {
                if (!form.processing) {
                    onOpenChange(isOpen);
                }
            }}
        >
            <DialogContent
                onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-2xl"
                data-test="api-key-create-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{t('brain.keys.create')}</DialogTitle>
                    <DialogDescription>
                        {t('brain.keys.createDescription', {
                            maximum: keyExpiry.maximumDays,
                        })}
                    </DialogDescription>
                </DialogHeader>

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
                            disabledActions: canGrantWrite ? [] : ['write'],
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
                        <FieldSet className="gap-4">
                            <FieldLegend variant="label" className="mb-0">
                                {t('brain.keys.brainAccess')}
                            </FieldLegend>
                            <FieldDescription>
                                {t('brain.keys.brainAccessDescription')}
                            </FieldDescription>

                            {selectField(
                                'principal',
                                t('brain.keys.fieldPrincipal'),
                                [
                                    {
                                        value: 'agent',
                                        label: t('brain.keys.principalAgent'),
                                    },
                                    {
                                        value: 'me',
                                        label: t('brain.keys.principalMe'),
                                    },
                                ],
                                t('brain.keys.principalHint'),
                            )}

                            {form.data.principal === 'agent' ? (
                                <Field
                                    data-invalid={
                                        form.errors.agent_name
                                            ? true
                                            : undefined
                                    }
                                >
                                    <FieldLabel htmlFor="api_key_agent_name">
                                        {t('brain.keys.fieldAgentName')}
                                        <span aria-hidden="true">{' *'}</span>
                                    </FieldLabel>
                                    <Input
                                        id="api_key_agent_name"
                                        value={form.data.agent_name}
                                        onChange={(event) =>
                                            form.setData(
                                                'agent_name',
                                                event.target.value,
                                            )
                                        }
                                        required
                                        disabled={form.processing}
                                        maxLength={STRING_LIMITS.NAME}
                                        placeholder={t(
                                            'brain.keys.agentNamePlaceholder',
                                        )}
                                        aria-invalid={Boolean(
                                            form.errors.agent_name,
                                        )}
                                        aria-describedby={
                                            form.errors.agent_name
                                                ? 'api-key-agent-name-error'
                                                : undefined
                                        }
                                    />
                                    <FieldError id="api-key-agent-name-error">
                                        {form.errors.agent_name}
                                    </FieldError>
                                </Field>
                            ) : null}

                            {selectField(
                                'max_visibility',
                                t('brain.keys.fieldMaxVisibility'),
                                ['public', 'internal', 'restricted'].map(
                                    (visibility) => ({
                                        value: visibility,
                                        label: t(
                                            `brain.sources.visibilities.${visibility}`,
                                        ),
                                    }),
                                ),
                            )}

                            <AreaLimitsFields
                                idPrefix="api_key"
                                areaOptions={areaOptions}
                                areas={form.data.areas}
                                onAreasChange={(areas) =>
                                    form.setData('areas', areas)
                                }
                                pathPrefix={form.data.path_prefix}
                                onPathPrefixChange={(pathPrefix) =>
                                    form.setData('path_prefix', pathPrefix)
                                }
                                disabled={form.processing}
                                areasError={
                                    form.errors.areas ??
                                    (form.errors as Record<string, string>)[
                                        'areas.0'
                                    ]
                                }
                                pathPrefixError={form.errors.path_prefix}
                            />

                            {selectField(
                                'role',
                                t('apiKeys.form.role'),
                                ['owner', 'member', 'guest'].map((role) => ({
                                    value: role,
                                    label: t(`brain.keys.roles.${role}`),
                                })),
                            )}
                        </FieldSet>
                    }
                />

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={form.processing}
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="submit"
                        form="api-key-create-form"
                        disabled={form.processing}
                        data-test="api-key-create-submit"
                    >
                        <KeyRound />
                        {t('brain.keys.create')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
