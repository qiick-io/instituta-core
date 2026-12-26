import { useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import { DatePicker } from '@/components/admin/date-picker';
import { ApiKeyScopePicker } from '@/components/api-keys/api-key-scope-picker';
import type {
    ApiKeyScopePickerChange,
    ApiKeyScopeResource,
} from '@/components/api-keys/api-key-scope-picker';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { FieldHelp } from '@/components/ui/field-help';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import {
    apiKeyExpiryBounds,
    apiKeyExpiryInstant,
    DEFAULT_EXPIRY_DAYS,
    MAXIMUM_EXPIRY_DAYS,
} from '@/lib/api-key-expiry';
import type { ApiKeyExpirySettings } from '@/lib/api-key-expiry';
import { isDatePickerTimeZone } from '@/lib/date-picker';
import { scheduleFocusFirstInvalidField } from '@/lib/focus-first-invalid';
import { STRING_LIMITS } from '@/lib/string-limits';

/**
 * The baseline fields of a new key, keyed like the columns and the request payload
 * (docs/api-keys.md), as the strings the inputs hold. The app resolves the expiry
 * to an instant and converts the optional rate limit to a number when it submits.
 */
export type ApiKeyFormValues = {
    name: string;
    scopes: string[];
    /** ISO wall time (`YYYY-MM-DDTHH:mm`), or `YYYY-MM-DD` in date-only mode. */
    expires_at: string;
    /** Addresses and CIDR ranges, comma or space separated; empty allows every address. */
    ip_allowlist: string;
    rate_limit_per_minute: string;
};

export type ApiKeyFormProps = {
    /** The `<form>` id, for a submit button outside it (`DialogFooter`, a drawer footer). */
    id: string;
    values: ApiKeyFormValues;
    /** Same shape as Inertia's `setData(field, value)`, so `form.setData` can be passed as is. */
    onFieldChange: <FieldName extends keyof ApiKeyFormValues>(
        field: FieldName,
        value: ApiKeyFormValues[FieldName],
    ) => void;
    /**
     * Scope changes, including Set all to presets. Products that grant a later
     * row only after an earlier one is Write need the preset, not a guessed
     * count of changed rows.
     */
    onScopesChange?: (
        scopes: string[],
        change?: ApiKeyScopePickerChange,
    ) => void;
    onSubmit: (expiryInstant: Date) => void;
    validate?: () => Record<string, string>;
    onInvalid: (errors: Record<string, string>) => void;
    /** Validation messages, including the fields provided by the product. */
    errors?: Partial<Record<string, string>>;
    resources: readonly ApiKeyScopeResource[];
    isProcessing?: boolean;
    /** Omit when the key inherits its holder's role or the product only grants scopes. */
    role?: {
        options: readonly { value: string; label: string }[];
        value: string;
        onChange: (value: string) => void;
        error?: string;
    };
    /** Date precision and the zone used to interpret the required expiry. */
    expiry?: ApiKeyExpirySettings;
    /** Hide restrictions the issuing endpoint does not accept. */
    hiddenRestrictions?: readonly ('ip_allowlist' | 'rate_limit_per_minute')[];
    /** The app's own fields (owner, tenancy, collections), after the name. */
    children?: ReactNode;
    /**
     * Product scoping that belongs after Permissions (for example Instituta Brain access).
     * Prefer this over `children` when the fields are not owner/tenancy picks for the name.
     */
    afterPermissions?: ReactNode;
};

/** One titled block in the create form, separated from the next by a divider. */
function ApiKeyFormSection({
    title,
    testId,
    children,
}: {
    title: string;
    testId: string;
    children: ReactNode;
}) {
    return (
        <section className="space-y-4" data-test={testId}>
            <h3 className="text-sm font-medium text-foreground">{title}</h3>
            <div className="space-y-4">{children}</div>
        </section>
    );
}

/** Name, optional product children, and optional shared role selector. */
function ApiKeyKeyDetailsSection({
    id,
    name,
    nameError,
    isProcessing,
    role,
    children,
    onNameChange,
}: {
    id: string;
    name: string;
    nameError?: string;
    isProcessing: boolean;
    role?: ApiKeyFormProps['role'];
    children?: ReactNode;
    onNameChange: (value: string) => void;
}) {
    const { t } = useTranslation();

    return (
        <ApiKeyFormSection
            title={t('apiKeys.form.sections.keyDetails')}
            testId="api-key-section-key-details"
        >
            <Field data-invalid={nameError ? true : undefined}>
                <div className="flex items-center gap-1">
                    <FieldLabel htmlFor={`${id}-name`}>
                        {t('apiKeys.form.name')}
                        <span aria-hidden="true">{' *'}</span>
                    </FieldLabel>
                    <FieldHelp label={t('apiKeys.form.nameHelpLabel')}>
                        {t('apiKeys.form.nameDescription')}
                    </FieldHelp>
                </div>
                <Input
                    id={`${id}-name`}
                    name="name"
                    value={name}
                    autoComplete="off"
                    disabled={isProcessing}
                    required
                    maxLength={STRING_LIMITS.NAME}
                    aria-invalid={Boolean(nameError)}
                    aria-describedby={
                        nameError ? `${id}-name-error` : undefined
                    }
                    onChange={(event) => onNameChange(event.target.value)}
                />
                <FieldError id={`${id}-name-error`}>{nameError}</FieldError>
            </Field>

            {children}

            {role && (
                <Field data-invalid={role.error ? true : undefined}>
                    <FieldLabel htmlFor={`${id}-role`}>
                        {t('apiKeys.form.role')} *
                    </FieldLabel>
                    <Combobox
                        id={`${id}-role`}
                        name="role"
                        value={role.value}
                        options={role.options}
                        placeholder={t('apiKeys.form.selectRole')}
                        disabled={isProcessing}
                        required
                        aria-invalid={Boolean(role.error)}
                        aria-describedby={
                            role.error ? `${id}-role-error` : undefined
                        }
                        onValueChange={role.onChange}
                    />
                    <FieldError id={`${id}-role-error`}>
                        {role.error}
                    </FieldError>
                </Field>
            )}
        </ApiKeyFormSection>
    );
}

/** Required expiry picker with help behind FieldHelp. */
function ApiKeyExpirySection({
    value,
    error,
    hasTime,
    timeZone,
    maximumDays,
    min,
    max,
    isProcessing,
    onChange,
}: {
    value: string;
    error?: string;
    hasTime: boolean;
    timeZone: string;
    maximumDays: number;
    min?: string;
    max?: string;
    isProcessing: boolean;
    onChange: (value: string) => void;
}) {
    const { t } = useTranslation();

    return (
        <ApiKeyFormSection
            title={t('apiKeys.form.sections.expiry')}
            testId="api-key-section-expiry"
        >
            <div data-api-key-expiry className="space-y-2">
                <div className="flex items-center gap-1">
                    <span className="text-sm font-medium">
                        {t('apiKeys.form.expiresAt')}
                        <span aria-hidden="true">{' *'}</span>
                    </span>
                    <FieldHelp label={t('apiKeys.form.expiresAtHelpLabel')}>
                        {t('apiKeys.form.expiresAtDescription', {
                            maximum: maximumDays,
                        })}
                    </FieldHelp>
                </div>
                <DatePicker
                    label={t('apiKeys.form.expiresAt')}
                    isLabelHidden
                    value={value || null}
                    onChange={(nextValue) => onChange(nextValue ?? '')}
                    hasTime={hasTime}
                    required
                    timeZone={timeZone}
                    min={min}
                    max={max}
                    disabled={isProcessing}
                    error={error}
                />
            </div>
        </ApiKeyFormSection>
    );
}

/** Optional IP allowlist and rate limit fields. */
function ApiKeyRestrictionsSection({
    id,
    values,
    errors,
    hasIpAllowlist,
    hasRateLimit,
    isProcessing,
    onFieldChange,
}: {
    id: string;
    values: Pick<ApiKeyFormValues, 'ip_allowlist' | 'rate_limit_per_minute'>;
    errors: Partial<
        Pick<ApiKeyFormValues, 'ip_allowlist' | 'rate_limit_per_minute'>
    >;
    hasIpAllowlist: boolean;
    hasRateLimit: boolean;
    isProcessing: boolean;
    onFieldChange: ApiKeyFormProps['onFieldChange'];
}) {
    const { t } = useTranslation();

    return (
        <ApiKeyFormSection
            title={t('apiKeys.form.sections.restrictions')}
            testId="api-key-section-restrictions"
        >
            {hasIpAllowlist && (
                <Field data-invalid={errors.ip_allowlist ? true : undefined}>
                    <div className="flex items-center gap-1">
                        <FieldLabel htmlFor={`${id}-ip_allowlist`}>
                            {t('apiKeys.form.ipAllowlist')}
                        </FieldLabel>
                        <FieldHelp
                            label={t('apiKeys.form.ipAllowlistHelpLabel')}
                        >
                            {t('apiKeys.form.ipAllowlistDescription')}
                        </FieldHelp>
                    </div>
                    <Input
                        id={`${id}-ip_allowlist`}
                        value={values.ip_allowlist}
                        autoComplete="off"
                        spellCheck={false}
                        placeholder={t('apiKeys.form.ipAllowlistPlaceholder')}
                        disabled={isProcessing}
                        aria-invalid={Boolean(errors.ip_allowlist)}
                        aria-describedby={
                            errors.ip_allowlist
                                ? `${id}-ip_allowlist-error`
                                : undefined
                        }
                        onChange={(event) =>
                            onFieldChange('ip_allowlist', event.target.value)
                        }
                    />
                    <FieldError id={`${id}-ip_allowlist-error`}>
                        {errors.ip_allowlist}
                    </FieldError>
                </Field>
            )}

            {hasRateLimit && (
                <Field
                    data-invalid={
                        errors.rate_limit_per_minute ? true : undefined
                    }
                >
                    <div className="flex items-center gap-1">
                        <FieldLabel htmlFor={`${id}-rate_limit_per_minute`}>
                            {t('apiKeys.form.rateLimit')}
                        </FieldLabel>
                        <FieldHelp label={t('apiKeys.form.rateLimitHelpLabel')}>
                            {t('apiKeys.form.rateLimitDescription')}
                        </FieldHelp>
                    </div>
                    <Input
                        id={`${id}-rate_limit_per_minute`}
                        name="rate_limit_per_minute"
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={10000}
                        className="w-32"
                        value={values.rate_limit_per_minute}
                        disabled={isProcessing}
                        aria-invalid={Boolean(errors.rate_limit_per_minute)}
                        aria-describedby={
                            errors.rate_limit_per_minute
                                ? `${id}-rate_limit_per_minute-error`
                                : undefined
                        }
                        onChange={(event) =>
                            onFieldChange(
                                'rate_limit_per_minute',
                                event.target.value,
                            )
                        }
                    />
                    <FieldError id={`${id}-rate_limit_per_minute-error`}>
                        {errors.rate_limit_per_minute}
                    </FieldError>
                </Field>
            )}
        </ApiKeyFormSection>
    );
}

/** Use the native validity messages, including the date picker's localized draft errors. */
function nativeFieldErrors(form: HTMLFormElement): Record<string, string> {
    return Object.fromEntries(
        Array.from(form.elements).flatMap((element) => {
            if (
                !(
                    element instanceof HTMLInputElement ||
                    element instanceof HTMLSelectElement ||
                    element instanceof HTMLTextAreaElement
                ) ||
                !element.willValidate ||
                element.validity.valid
            ) {
                return [];
            }

            const field =
                element.name ||
                (element.closest('[data-api-key-expiry]')
                    ? 'expires_at'
                    : 'form');

            return [[field, element.validationMessage]];
        }),
    );
}

export function focusApiKeyFormError(
    id: string,
    errors: Record<string, string>,
    summary: string,
): void {
    scheduleFocusFirstInvalidField({
        getRoot: () => document.getElementById(id),
        errors,
        summary,
        fallbackSelector: `#${id}-validation-summary`,
    });
}

/**
 * Shared issuing fields and product-specific slots. Products pass data only; they
 * never fork this markup. The app supplies drawer chrome, the submit button and
 * server validation. The date picker's draft must be valid before the form can
 * submit its committed expiry value.
 */
export function ApiKeyForm({
    id,
    values,
    onFieldChange,
    onScopesChange,
    onSubmit,
    validate,
    onInvalid,
    errors = {},
    resources,
    isProcessing = false,
    role,
    expiry,
    hiddenRestrictions = [],
    children,
    afterPermissions,
}: ApiKeyFormProps) {
    const { t } = useTranslation();
    const [openedAt] = useState(() => new Date());
    const hasInitializedExpiry = useRef(false);
    const formRef = useRef<HTMLFormElement>(null);
    const hasExpiryTime = expiry?.hasTime ?? true;
    const expiryTimeZone = expiry?.timeZone ?? 'UTC';
    const defaultExpiryDays = expiry?.defaultDays ?? DEFAULT_EXPIRY_DAYS;
    const maximumExpiryDays = expiry?.maximumDays ?? MAXIMUM_EXPIRY_DAYS;
    const expiryBounds = useMemo(
        () =>
            isDatePickerTimeZone(expiryTimeZone)
                ? apiKeyExpiryBounds(openedAt, {
                      hasTime: hasExpiryTime,
                      timeZone: expiryTimeZone,
                      defaultDays: defaultExpiryDays,
                      maximumDays: maximumExpiryDays,
                  })
                : undefined,
        [
            openedAt,
            hasExpiryTime,
            expiryTimeZone,
            defaultExpiryDays,
            maximumExpiryDays,
        ],
    );
    const defaultExpiry = expiryBounds?.initialValue;

    useEffect(() => {
        if (hasInitializedExpiry.current || !defaultExpiry || isProcessing) {
            return;
        }

        hasInitializedExpiry.current = true;

        // Seed the controlled payload once. Clearing a required field must leave it empty.
        if (values.expires_at === '') {
            onFieldChange('expires_at', defaultExpiry);
        }
    }, [defaultExpiry, isProcessing, onFieldChange, values.expires_at]);

    // In a drawer or dialog, start on Name. Otherwise the overlay's focus trap lands on
    // the first "?" help button. Runs before the trap's own mount effect, which then
    // keeps focus where it is. A page form never steals focus.
    useEffect(() => {
        if (formRef.current?.closest('[role="dialog"]')) {
            document.getElementById(`${id}-name`)?.focus();
        }
    }, [id]);

    const hasIpAllowlist = !hiddenRestrictions.includes('ip_allowlist');
    const hasRateLimit = !hiddenRestrictions.includes('rate_limit_per_minute');
    const hasRestrictions = hasIpAllowlist || hasRateLimit;
    const errorMessages = Object.entries(errors).filter(
        ([, message]) => message,
    );
    const errorSummary = t('a11y.fixHighlightedFields');

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (isProcessing) {
            return;
        }

        const messages = {
            ...nativeFieldErrors(event.currentTarget),
            ...validate?.(),
        };
        if (values.name.trim() === '') {
            messages.name = t('apiKeys.form.nameRequired');
        }

        const expiryInstant = apiKeyExpiryInstant(
            values.expires_at,
            expiryTimeZone,
        );
        if (!expiryInstant && !messages.expires_at) {
            messages.expires_at =
                values.expires_at === ''
                    ? t('datePicker.required')
                    : t('apiKeys.form.expiryUnavailableTime');
        }

        if (Object.keys(messages).length > 0) {
            onInvalid(messages);
            focusApiKeyFormError(id, messages, errorSummary);
        } else if (expiryInstant) {
            onSubmit(expiryInstant);
        }
    };

    return (
        <form
            ref={formRef}
            id={id}
            noValidate
            data-test="api-key-form"
            onSubmit={submit}
        >
            <FieldGroup className="gap-6">
                {errorMessages.length > 0 && (
                    <div
                        id={`${id}-validation-summary`}
                        tabIndex={-1}
                        className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive"
                    >
                        <p className="font-medium">{errorSummary}</p>
                        <ul className="mt-2 list-disc space-y-1 pl-5">
                            {errorMessages.map(([field, message]) => (
                                <li key={field}>{message}</li>
                            ))}
                        </ul>
                    </div>
                )}
                <p className="text-sm text-muted-foreground">
                    {t('apiKeys.form.requiredHint')}
                </p>

                <ApiKeyKeyDetailsSection
                    id={id}
                    name={values.name}
                    nameError={errors.name}
                    isProcessing={isProcessing}
                    role={role}
                    onNameChange={(value) => onFieldChange('name', value)}
                >
                    {children}
                </ApiKeyKeyDetailsSection>

                <Separator />

                <ApiKeyFormSection
                    title={t('apiKeys.form.sections.permissions')}
                    testId="api-key-section-permissions"
                >
                    <ApiKeyScopePicker
                        resources={resources}
                        value={values.scopes}
                        error={errors.scopes}
                        isDisabled={isProcessing}
                        onChange={(scopes, change) => {
                            if (onScopesChange) {
                                onScopesChange(scopes, change);

                                return;
                            }

                            onFieldChange('scopes', scopes);
                        }}
                    />

                    {afterPermissions}
                </ApiKeyFormSection>

                <Separator />

                <ApiKeyExpirySection
                    value={values.expires_at}
                    error={errors.expires_at}
                    hasTime={hasExpiryTime}
                    timeZone={expiryTimeZone}
                    maximumDays={maximumExpiryDays}
                    min={expiryBounds?.min}
                    max={expiryBounds?.max}
                    isProcessing={isProcessing}
                    onChange={(value) => onFieldChange('expires_at', value)}
                />

                {hasRestrictions && (
                    <>
                        <Separator />
                        <ApiKeyRestrictionsSection
                            id={id}
                            values={values}
                            errors={errors}
                            hasIpAllowlist={hasIpAllowlist}
                            hasRateLimit={hasRateLimit}
                            isProcessing={isProcessing}
                            onFieldChange={onFieldChange}
                        />
                    </>
                )}
            </FieldGroup>
        </form>
    );
}
