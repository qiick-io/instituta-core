import { useTranslation } from 'react-i18next';
import { AreaLimitsFields } from '@/components/brain/area-limits-fields';
import type { AreaNames } from '@/hooks/use-area-label';
import { ChoiceCards } from '@/components/choice-cards';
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
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { STRING_LIMITS } from '@/lib/string-limits';
import {
    visibilityChoiceCards,
    visibilityFieldHelp,
} from '@/lib/visibility-choices';

type BrainAccessFormValues = {
    principal: string;
    agent_name: string;
    role: string;
    max_visibility: string;
    areas: string[];
    path_prefix: string;
};

type BrainAccessFieldsProps = {
    values: BrainAccessFormValues;
    errors: Partial<Record<string, string>>;
    areaOptions: string[];
    areaNames?: AreaNames;
    isProcessing: boolean;
    onFieldChange: (
        field: keyof BrainAccessFormValues,
        value: string | string[],
    ) => void;
    onClearErrors: (...fields: string[]) => void;
};

/**
 * Instituta-only scoping for a new API key (after Permissions on the shared form).
 */
export function BrainAccessFields({
    values,
    errors,
    areaOptions,
    areaNames,
    isProcessing,
    onFieldChange,
    onClearErrors,
}: BrainAccessFieldsProps) {
    const { t } = useTranslation();

    const selectField = (
        key: 'principal' | 'role',
        label: string,
        options: { value: string; label: string }[],
        hint?: string,
    ) => {
        const hintId = `api-key-${key}-hint`;
        const errorId = `api-key-${key}-error`;
        const descriptionIds = [hint && hintId, errors[key] && errorId]
            .filter(Boolean)
            .join(' ');

        return (
            <Field data-invalid={errors[key] ? true : undefined}>
                <FieldLabel htmlFor={`api_key_${key}`}>
                    {label}
                    {key === 'role' ? (
                        <span aria-hidden="true">{' *'}</span>
                    ) : null}
                </FieldLabel>
                <Select
                    name={key}
                    required
                    value={values[key]}
                    disabled={isProcessing}
                    onValueChange={(value) => {
                        onFieldChange(key, value);

                        if (key === 'role') {
                            onClearErrors('role', 'scopes');
                        } else {
                            onClearErrors(key);
                        }
                    }}
                >
                    <SelectTrigger
                        id={`api_key_${key}`}
                        aria-invalid={Boolean(errors[key])}
                        aria-describedby={descriptionIds || undefined}
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {options.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {hint ? (
                    <FieldDescription id={hintId}>{hint}</FieldDescription>
                ) : null}
                <FieldError id={errorId}>{errors[key]}</FieldError>
            </Field>
        );
    };

    return (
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

            {values.principal === 'agent' ? (
                <Field data-invalid={errors.agent_name ? true : undefined}>
                    <FieldLabel htmlFor="api_key_agent_name">
                        {t('brain.keys.fieldAgentName')}
                        <span aria-hidden="true">{' *'}</span>
                    </FieldLabel>
                    <Input
                        id="api_key_agent_name"
                        name="agent_name"
                        value={values.agent_name}
                        onChange={(event) =>
                            onFieldChange('agent_name', event.target.value)
                        }
                        required
                        disabled={isProcessing}
                        maxLength={STRING_LIMITS.NAME}
                        placeholder={t('brain.keys.agentNamePlaceholder')}
                        aria-invalid={Boolean(errors.agent_name)}
                        aria-describedby={
                            errors.agent_name
                                ? 'api-key-agent-name-error'
                                : undefined
                        }
                    />
                    <FieldError id="api-key-agent-name-error">
                        {errors.agent_name}
                    </FieldError>
                </Field>
            ) : null}

            <Field data-invalid={errors.max_visibility ? true : undefined}>
                <ChoiceCards
                    label={t('brain.keys.fieldMaxVisibility')}
                    choices={visibilityChoiceCards(t)}
                    value={values.max_visibility}
                    onChange={(choice) => {
                        onFieldChange('max_visibility', choice);
                        onClearErrors('max_visibility');
                    }}
                    help={visibilityFieldHelp(t)}
                    disabled={isProcessing}
                    isInvalid={Boolean(errors.max_visibility)}
                    errorId="api-key-max_visibility-error"
                />
                <FieldError id="api-key-max_visibility-error">
                    {errors.max_visibility}
                </FieldError>
            </Field>

            <AreaLimitsFields
                idPrefix="api_key"
                areaOptions={areaOptions}
                areaNames={areaNames}
                areas={values.areas}
                onAreasChange={(areas) => onFieldChange('areas', areas)}
                pathPrefix={values.path_prefix}
                onPathPrefixChange={(pathPrefix) =>
                    onFieldChange('path_prefix', pathPrefix)
                }
                disabled={isProcessing}
                areasError={
                    errors.areas ??
                    (errors as Record<string, string>)['areas.0']
                }
                pathPrefixError={errors.path_prefix}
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
    );
}
