import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import { FieldHelp } from '@/components/ui/field-help';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type {
    ApiKeyAccessLevel,
    ApiKeyScopeAction,
} from '@/lib/api-key-scopes';
import {
    apiKeyAccessLevel,
    cappedApiKeyAccessLevel,
    highestGrantableApiKeyAccessLevel,
    withApiKeyAccessLevel,
} from '@/lib/api-key-scopes';

/** One resource a key can be given access to, as the app names and describes it. */
export type ApiKeyScopeResource = {
    /** The resource half of the scope (`posts` in `posts:read`). */
    resource: string;
    label: string;
    /**
     * One-line plain-language explanation under the label: what the agent or client can do
     * with this resource, matching server-side authorization exactly, and what No access /
     * Read / Write mean for this row (omit levels the select does not offer).
     */
    description: string;
    /** Accessible name for the optional per-row help control. */
    helpLabel?: string;
    /** Longer explanation shown in FieldHelp, so the visible description can stay short. */
    help?: string;
    /** The actions the product offers on it; a resource that cannot be written passes `['read']`. */
    availableActions?: readonly ApiKeyScopeAction[];
    /**
     * Actions shown in the select but not choosable (for example Write while a kill switch is off).
     * Must also appear in `availableActions` so the option stays visible.
     */
    disabledActions?: readonly ApiKeyScopeAction[];
};

/** Extra detail when a scope change came from Set all to, not from one row. */
export type ApiKeyScopePickerChange = {
    preset?: ApiKeyAccessLevel | 'maximum';
};

export type ApiKeyScopePickerProps = {
    resources: readonly ApiKeyScopeResource[];
    /** The selected scopes, `<resource>:(read|write)`, one per resource. */
    value: readonly string[];
    /**
     * Scope changes. Set all to also reports the chosen preset, so a product
     * can grant a later row only after an earlier one becomes Write.
     */
    onChange: (scopes: string[], change?: ApiKeyScopePickerChange) => void;
    /** The server's validation message for the scopes. */
    error?: string;
    isDisabled?: boolean;
    /** Replaces the key wording where another grant reuses the picker (MCP OAuth consent). */
    legend?: string;
    description?: string;
};

type QuickSetLevel = ApiKeyAccessLevel | 'maximum';

/** Choosable actions for a resource row (available minus disabled). */
function choosableActionsFor(
    scopeResource: ApiKeyScopeResource,
): ApiKeyScopeAction[] {
    const availableActions = scopeResource.availableActions ?? [
        'read',
        'write',
    ];
    const disabledActions = new Set(scopeResource.disabledActions ?? []);

    return availableActions.filter((action) => !disabledActions.has(action));
}

/**
 * Apply a quick-set choice to every resource, capping each row at what the user may grant.
 */
function scopesForQuickSet(
    resources: readonly ApiKeyScopeResource[],
    currentScopes: readonly string[],
    quickSetLevel: QuickSetLevel,
): string[] {
    let nextScopes = [...currentScopes];

    for (const scopeResource of resources) {
        const choosableActions = choosableActionsFor(scopeResource);
        const desiredLevel =
            quickSetLevel === 'maximum'
                ? highestGrantableApiKeyAccessLevel(choosableActions)
                : cappedApiKeyAccessLevel(quickSetLevel, choosableActions);

        nextScopes = withApiKeyAccessLevel(
            nextScopes,
            scopeResource.resource,
            desiredLevel,
        );
    }

    return nextScopes;
}

/**
 * Each resource has a short Select (No access / Read / Write). Write includes read, so
 * the value carries at most one scope per resource. Uses the registry Select, not a
 * native <select> (F50 / docs/forms.md). A “Set all to” control above the rows applies
 * one level to every resource, capped at each row's grantable maximum.
 */
export function ApiKeyScopePicker({
    resources,
    value,
    onChange,
    error,
    isDisabled = false,
    legend,
    description: helpText,
}: ApiKeyScopePickerProps) {
    const { t } = useTranslation();
    const pickerId = useId();
    const errorId = `${pickerId}-error`;
    const setAllId = `${pickerId}-set-all`;

    return (
        <FieldSet
            className="gap-3"
            data-invalid={error ? true : undefined}
            aria-describedby={error ? errorId : undefined}
            data-test="api-key-permissions"
        >
            <div className="flex items-center gap-1">
                <FieldLegend variant="label" className="mb-0">
                    {legend ?? t('apiKeys.scopes.legend')} *
                </FieldLegend>
                <FieldHelp label={t('apiKeys.scopes.helpLabel')}>
                    {helpText ?? t('apiKeys.scopes.description')}
                </FieldHelp>
            </div>

            {/* Same padding and select width as the rows below, so the quick-set select sits in their column. */}
            <div className="flex items-center justify-between gap-4 border-x border-transparent px-3">
                <FieldLabel
                    htmlFor={setAllId}
                    className="text-muted-foreground"
                >
                    {t('apiKeys.scopes.setAll')}
                </FieldLabel>
                {/* An action, not a state: reset to the placeholder so the same choice applies again. */}
                <Select
                    value=""
                    disabled={isDisabled || resources.length === 0}
                    onValueChange={(nextLevel) =>
                        onChange(
                            scopesForQuickSet(
                                resources,
                                value,
                                nextLevel as QuickSetLevel,
                            ),
                            { preset: nextLevel as QuickSetLevel },
                        )
                    }
                >
                    <SelectTrigger
                        id={setAllId}
                        className="w-[9.5rem] shrink-0"
                        data-test="api-key-set-all"
                    >
                        <SelectValue
                            placeholder={t('apiKeys.scopes.setAllPlaceholder')}
                        />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="none">
                            {t('apiKeys.scopes.none')}
                        </SelectItem>
                        <SelectItem value="read">
                            {t('apiKeys.scopes.read')}
                        </SelectItem>
                        <SelectItem value="write">
                            {t('apiKeys.scopes.write')}
                        </SelectItem>
                        <SelectItem value="maximum">
                            {t('apiKeys.scopes.maximum')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <div className="flex flex-col divide-y rounded-md border">
                {resources.map((scopeResource) => {
                    const selectId = `${pickerId}-${scopeResource.resource}`;
                    const descriptionId = `${selectId}-description`;
                    const availableActions = scopeResource.availableActions ?? [
                        'read',
                        'write',
                    ];
                    const disabledActions = new Set(
                        scopeResource.disabledActions ?? [],
                    );
                    const choosableActions = choosableActionsFor(scopeResource);
                    const hasActions = choosableActions.length > 0;
                    const level = apiKeyAccessLevel(
                        value,
                        scopeResource.resource,
                    );
                    // Keep a stale level visible until the user changes or clears it.
                    const isLevelUnavailable =
                        level !== 'none' && !choosableActions.includes(level);
                    const maximumLevel =
                        highestGrantableApiKeyAccessLevel(choosableActions);
                    // When nothing is grantable, the shared unavailable copy explains why;
                    // otherwise the product description (required) names what each level does.
                    const description = isLevelUnavailable
                        ? t('apiKeys.scopes.unavailableLevel')
                        : hasActions
                          ? scopeResource.description
                          : t('apiKeys.scopes.unavailable');

                    return (
                        <Field
                            key={scopeResource.resource}
                            orientation="horizontal"
                            // The horizontal Field top-aligns rows that have FieldContent; centre the select against one or two text lines.
                            className="justify-between gap-4 px-3 py-2 has-[>[data-slot=field-content]]:items-center"
                        >
                            <FieldContent>
                                <div className="flex items-center gap-1">
                                    <FieldLabel htmlFor={selectId}>
                                        {scopeResource.label}
                                    </FieldLabel>
                                    {scopeResource.help &&
                                    scopeResource.helpLabel ? (
                                        <FieldHelp
                                            label={scopeResource.helpLabel}
                                        >
                                            {scopeResource.help}
                                        </FieldHelp>
                                    ) : null}
                                </div>
                                {description ? (
                                    <FieldDescription id={descriptionId}>
                                        {description}
                                    </FieldDescription>
                                ) : null}
                                {hasActions && maximumLevel !== 'write' ? (
                                    <FieldDescription>
                                        {t('apiKeys.scopes.maximumAvailable', {
                                            level: t(
                                                `apiKeys.scopes.${maximumLevel}`,
                                            ),
                                        })}
                                    </FieldDescription>
                                ) : null}
                            </FieldContent>
                            <Select
                                value={level}
                                disabled={
                                    isDisabled ||
                                    (!hasActions && !isLevelUnavailable)
                                }
                                onValueChange={(nextLevel) =>
                                    onChange(
                                        withApiKeyAccessLevel(
                                            value,
                                            scopeResource.resource,
                                            nextLevel as ApiKeyAccessLevel,
                                        ),
                                    )
                                }
                            >
                                <SelectTrigger
                                    id={selectId}
                                    className="w-[9.5rem] shrink-0"
                                    aria-describedby={
                                        description ? descriptionId : undefined
                                    }
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        {t('apiKeys.scopes.none')}
                                    </SelectItem>
                                    {isLevelUnavailable &&
                                    !availableActions.includes(level) ? (
                                        <SelectItem value={level} disabled>
                                            {t(`apiKeys.scopes.${level}`)}
                                        </SelectItem>
                                    ) : null}
                                    {availableActions.map((action) => (
                                        <SelectItem
                                            key={action}
                                            value={action}
                                            disabled={disabledActions.has(
                                                action,
                                            )}
                                        >
                                            {t(`apiKeys.scopes.${action}`)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    );
                })}
            </div>
            <FieldError id={errorId}>{error}</FieldError>
        </FieldSet>
    );
}
