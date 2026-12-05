import { useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useEffect } from 'react';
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

export type AgentKeyExpiry = {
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

/** Issue an API key in the active Brain perimeter, with the shared form and Brain-specific fields. */
export function ApiKeyCreateDialog({
    open,
    onOpenChange,
    areaOptions,
    canIssueWriteKey,
    agentKeyExpiry,
    onIssued,
}: {
    open: boolean;
    onOpenChange: (isOpen: boolean) => void;
    areaOptions: string[];
    canIssueWriteKey: boolean;
    agentKeyExpiry: AgentKeyExpiry;
    onIssued: (flash: Record<string, unknown>) => void;
}) {
    const returnFocus = useReturnFocus();
    const { t } = useTranslation();
    const form = useForm<BrainKeyFormValues>(EMPTY_API_KEY_FORM);
    const isAgentKey = form.data.principal === 'agent';
    const canGrantWrite = canIssueWriteKey && form.data.role !== 'guest';
    const scopeDescription = !canIssueWriteKey
        ? t('brain.keys.writeDisabled')
        : form.data.role === 'guest'
          ? t('brain.keys.guestWriteDisabled')
          : t('brain.keys.scopeDescription');

    useEffect(() => {
        if (open) {
            form.setData({
                ...EMPTY_API_KEY_FORM,
                expires_at: agentKeyExpiry.defaultDate,
            });
            form.clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Inertia form identity is unstable
    }, [open, agentKeyExpiry.defaultDate]);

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
            expires_at: values.expires_at || null,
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
        key: 'principal' | 'max_visibility',
        label: string,
        options: { value: string; label: string }[],
        hint?: string,
    ) => (
        <Field data-invalid={form.errors[key] ? true : undefined}>
            <FieldLabel htmlFor={`api_key_${key}`}>{label}</FieldLabel>
            <NativeSelect
                id={`api_key_${key}`}
                value={form.data[key]}
                disabled={form.processing}
                onChange={(event) => {
                    const value = event.target.value;

                    if (key === 'principal') {
                        form.setData((values) => ({
                            ...values,
                            principal: value,
                            expires_at:
                                value === 'agent'
                                    ? agentKeyExpiry.defaultDate
                                    : '',
                        }));
                        form.clearErrors(
                            'principal',
                            'agent_name',
                            'expires_at',
                        );

                        return;
                    }

                    form.setData(key, value);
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
            >
                <DialogHeader>
                    <DialogTitle>{t('brain.keys.create')}</DialogTitle>
                    <DialogDescription>
                        {t('brain.keys.createDescription')}
                    </DialogDescription>
                </DialogHeader>

                <ApiKeyForm
                    id="api-key-create-form"
                    values={form.data}
                    errors={form.errors}
                    onFieldChange={(field, value) => {
                        form.setData((current) => ({
                            ...current,
                            [field]: value,
                        }));
                        form.clearErrors(field);
                    }}
                    isProcessing={form.processing}
                    role={{
                        value: form.data.role,
                        options: ['owner', 'member', 'guest'].map((role) => ({
                            value: role,
                            label: t(`brain.keys.roles.${role}`),
                        })),
                        onChange: (role) => {
                            form.setData('role', role);
                            form.clearErrors('role', 'scopes');
                        },
                        error: form.errors.role,
                    }}
                    resources={[
                        {
                            resource: 'brain',
                            label: t('settingsNavigation.groups.domain'),
                            description: scopeDescription,
                            availableActions: canGrantWrite
                                ? ['read', 'write']
                                : ['read'],
                        },
                    ]}
                    expiry={{
                        hasTime: false,
                        isRequired: isAgentKey,
                        max: isAgentKey
                            ? agentKeyExpiry.maximumDate
                            : undefined,
                    }}
                    hiddenRestrictions={[
                        'ip_allowlist',
                        'rate_limit_per_minute',
                    ]}
                    onSubmit={submit}
                >
                    {selectField(
                        'principal',
                        t('brain.keys.fieldPrincipal'),
                        [
                            {
                                value: 'agent',
                                label: t('brain.keys.principalAgent'),
                            },
                            { value: 'me', label: t('brain.keys.principalMe') },
                        ],
                        t('brain.keys.principalHint'),
                    )}

                    {form.data.principal === 'agent' ? (
                        <Field
                            data-invalid={
                                form.errors.agent_name ? true : undefined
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
                                aria-invalid={Boolean(form.errors.agent_name)}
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
                        onAreasChange={(areas) => form.setData('areas', areas)}
                        pathPrefix={form.data.path_prefix}
                        onPathPrefixChange={(pathPrefix) =>
                            form.setData('path_prefix', pathPrefix)
                        }
                        disabled={form.processing}
                        areasError={
                            form.errors.areas ??
                            (form.errors as Record<string, string>)['areas.0']
                        }
                        pathPrefixError={form.errors.path_prefix}
                    />

                    <FieldDescription>
                        {isAgentKey
                            ? t('brain.keys.agentExpiryHint', {
                                  count: agentKeyExpiry.maximumDays,
                              })
                            : t('brain.keys.personalExpiryHint')}
                    </FieldDescription>
                </ApiKeyForm>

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
                    >
                        <KeyRound />
                        {t('brain.keys.create')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
