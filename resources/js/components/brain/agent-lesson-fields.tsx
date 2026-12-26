import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';

const SIGNALS = [
    'user_correction',
    'reopened_ticket',
    'failed_test',
    'review_comment',
] as const;

/** Limits that all products share. Only an organisation has them. */
const SHARED_LIMITS = [
    'person_draft_limit',
    'organisation_draft_limit',
    'open_draft_limit',
] as const;

type SharedLimit = (typeof SHARED_LIMITS)[number];

type LessonSwitches = {
    is_capture_enabled: boolean;
    is_recall_enabled: boolean;
    signals: Record<(typeof SIGNALS)[number], boolean>;
    daily_draft_limit: number;
};

/** The settings form of one scope, as `AgentLessonSettingsService::form()` sends it. */
export type AgentLessonSettings = {
    scope: {
        type: 'organisation' | 'company' | 'product';
        id: string;
        name: string;
    };
    /** The client or organisation this scope follows. Null for an organisation. */
    parentName: string | null;
    settings: LessonSwitches;
    defaults: LessonSwitches | null;
    isInheriting: boolean;
    /** Clients and products below that have their own settings. */
    overrideCount: number;
    maximumDailyDrafts: number;
    sharedLimits: Record<
        SharedLimit,
        { value: number; maximum: number }
    > | null;
};

type LessonFormValues = Omit<LessonSwitches, 'daily_draft_limit'> & {
    is_inheriting: boolean;
    // Text, so the field can be empty while typing.
    daily_draft_limit: string;
} & Partial<Record<SharedLimit, string>>;

function formValues(
    switches: LessonSwitches,
    isInheriting: boolean,
): LessonFormValues {
    return {
        ...switches,
        is_inheriting: isInheriting,
        daily_draft_limit: String(switches.daily_draft_limit),
    };
}

/** Holds the edited switches until they are saved. */
export function useAgentLessonForm(lessons: AgentLessonSettings) {
    const initialValues = useMemo(
        () => ({
            ...formValues(lessons.settings, lessons.isInheriting),
            ...(lessons.sharedLimits !== null && {
                person_draft_limit: String(
                    lessons.sharedLimits.person_draft_limit.value,
                ),
                organisation_draft_limit: String(
                    lessons.sharedLimits.organisation_draft_limit.value,
                ),
                open_draft_limit: String(
                    lessons.sharedLimits.open_draft_limit.value,
                ),
            }),
        }),
        [lessons.settings, lessons.isInheriting, lessons.sharedLimits],
    );
    const [values, setValues] = useState<LessonFormValues>(initialValues);

    return {
        values,
        setValues,
        isDirty: JSON.stringify(values) !== JSON.stringify(initialValues),
        reset: () => setValues(initialValues),
    };
}

function SwitchField({
    id,
    label,
    description,
    checked,
    disabled = false,
    onChange,
    error,
}: {
    id: string;
    label: string;
    description: string;
    checked: boolean;
    disabled?: boolean;
    onChange: (checked: boolean) => void;
    error?: string;
}) {
    return (
        <Field
            data-invalid={error ? true : undefined}
            data-disabled={disabled ? true : undefined}
        >
            <div className="flex items-center gap-3">
                <Switch
                    id={id}
                    checked={checked}
                    disabled={disabled}
                    onCheckedChange={onChange}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={
                        error ? `${id}-error ${id}-hint` : `${id}-hint`
                    }
                />
                <FieldLabel htmlFor={id}>{label}</FieldLabel>
            </div>
            <FieldDescription id={`${id}-hint`}>{description}</FieldDescription>
            <FieldError id={`${id}-error`}>{error}</FieldError>
        </Field>
    );
}

function LimitField({
    id,
    label,
    description,
    maximum,
    value,
    disabled = false,
    onChange,
    error,
}: {
    id: string;
    label: string;
    description: string;
    maximum: number;
    value: string;
    disabled?: boolean;
    onChange: (value: string) => void;
    error?: string;
}) {
    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={id}>{label}</FieldLabel>
            <Input
                id={id}
                type="number"
                min={1}
                max={maximum}
                required
                disabled={disabled}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={error ? true : undefined}
                aria-describedby={
                    error ? `${id}-error ${id}-hint` : `${id}-hint`
                }
            />
            <FieldDescription id={`${id}-hint`}>{description}</FieldDescription>
            <FieldError id={`${id}-error`}>{error}</FieldError>
        </Field>
    );
}

/**
 * The lesson switches of a product, or the defaults of a client or organisation, shared by the
 * settings page and the drawer in a client's product list. A scope that follows the one above
 * shows its values without letting them change.
 */
export function AgentLessonFields({
    lessons,
    values,
    setValues,
    errors,
    clearErrors,
}: {
    lessons: AgentLessonSettings;
    values: LessonFormValues;
    setValues: (
        update: (current: LessonFormValues) => LessonFormValues,
    ) => void;
    errors: Record<string, string | undefined>;
    clearErrors: (...fields: string[]) => void;
}) {
    const { t } = useTranslation();
    const { defaults, parentName, scope, maximumDailyDrafts, sharedLimits } =
        lessons;
    const isDisabled = values.is_inheriting;
    const change = (changed: Partial<LessonFormValues>) => {
        setValues((current) => ({ ...current, ...changed }));
        // An error is about the value that was sent, so it goes as soon as that value changes.
        const outdated = Object.keys(errors).filter(
            (field) => field.split('.')[0] in changed,
        );
        if (outdated.length > 0) {
            clearErrors(...outdated);
        }
    };

    return (
        <div className="space-y-12">
            <FieldGroup className="gap-6">
                {defaults !== null && (
                    <SwitchField
                        id="is_inheriting"
                        label={t('settings.agentLessons.inherit', {
                            name: parentName,
                        })}
                        description={t('settings.agentLessons.inheritHint', {
                            name: scope.name,
                        })}
                        checked={values.is_inheriting}
                        onChange={(checked) =>
                            change(
                                checked
                                    ? formValues(defaults, true)
                                    : { is_inheriting: false },
                            )
                        }
                        error={errors.is_inheriting}
                    />
                )}
                <SwitchField
                    id="is_capture_enabled"
                    label={t('settings.agentLessons.capture')}
                    description={t('settings.agentLessons.captureHint')}
                    checked={values.is_capture_enabled}
                    disabled={isDisabled}
                    onChange={(checked) =>
                        change({ is_capture_enabled: checked })
                    }
                    error={errors.is_capture_enabled}
                />
                <SwitchField
                    id="is_recall_enabled"
                    label={t('settings.agentLessons.recall')}
                    description={t('settings.agentLessons.recallHint')}
                    checked={values.is_recall_enabled}
                    disabled={isDisabled}
                    onChange={(checked) =>
                        change({ is_recall_enabled: checked })
                    }
                    error={errors.is_recall_enabled}
                />
            </FieldGroup>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('settings.agentLessons.draftsTitle')}
                    description={t('settings.agentLessons.draftsDescription')}
                />
                <FieldGroup className="gap-6">
                    {SIGNALS.map((signal) => (
                        <SwitchField
                            key={signal}
                            id={`signal_${signal}`}
                            label={t(
                                `settings.agentLessons.signals.${signal}.label`,
                            )}
                            description={t(
                                `settings.agentLessons.signals.${signal}.hint`,
                            )}
                            checked={values.signals[signal]}
                            disabled={isDisabled}
                            onChange={(checked) =>
                                change({
                                    signals: {
                                        ...values.signals,
                                        [signal]: checked,
                                    },
                                })
                            }
                            error={errors[`signals.${signal}`]}
                        />
                    ))}
                    <LimitField
                        id="daily_draft_limit"
                        label={t('settings.agentLessons.dailyLimit')}
                        description={t('settings.agentLessons.dailyLimitHint', {
                            maximum: maximumDailyDrafts,
                        })}
                        maximum={maximumDailyDrafts}
                        value={values.daily_draft_limit}
                        disabled={isDisabled}
                        onChange={(value) =>
                            change({ daily_draft_limit: value })
                        }
                        error={errors.daily_draft_limit}
                    />
                    {sharedLimits !== null &&
                        SHARED_LIMITS.map((limit) => (
                            <LimitField
                                key={limit}
                                id={limit}
                                label={t(
                                    `settings.agentLessons.sharedLimits.${limit}.label`,
                                )}
                                description={t(
                                    `settings.agentLessons.sharedLimits.${limit}.hint`,
                                    { maximum: sharedLimits[limit].maximum },
                                )}
                                maximum={sharedLimits[limit].maximum}
                                value={values[limit] ?? ''}
                                onChange={(value) => change({ [limit]: value })}
                                error={errors[limit]}
                            />
                        ))}
                </FieldGroup>
            </div>
        </div>
    );
}
