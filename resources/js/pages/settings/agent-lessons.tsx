import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import AgentLessonSettingsController from '@/actions/App/Http/Controllers/Settings/AgentLessonSettingsController';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editAgentLessons } from '@/routes/agent-lessons';
import { edit as editProfile } from '@/routes/profile';

type Signal =
    | 'user_correction'
    | 'reopened_ticket'
    | 'failed_test'
    | 'review_comment';

type Props = {
    product: { id: string; name: string };
    settings: {
        is_capture_enabled: boolean;
        is_recall_enabled: boolean;
        signals: Record<Signal, boolean>;
        daily_draft_limit: number;
    };
    maximumDailyDrafts: number;
};

const SIGNALS: Signal[] = [
    'user_correction',
    'reopened_ticket',
    'failed_test',
    'review_comment',
];

function SwitchField({
    id,
    label,
    description,
    checked,
    onChange,
    error,
}: {
    id: string;
    label: string;
    description: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    error?: string;
}) {
    return (
        <Field data-invalid={error ? true : undefined}>
            <div className="flex items-center gap-3">
                <Switch
                    id={id}
                    checked={checked}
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

/**
 * Brain → Agent lessons: what agents may learn and propose in one product.
 */
export default function AgentLessonSettingsPage({
    product,
    settings,
    maximumDailyDrafts,
}: Props) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.agent-lessons');
    const [values, setValues] = useState({
        ...settings,
        // Text, so the field can be empty while typing.
        daily_draft_limit: String(settings.daily_draft_limit),
    });

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: editAgentLessons.url(product.id) },
            ]}
        >
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <Form
                    {...AgentLessonSettingsController.update.form(product.id)}
                    transform={(data) => ({ ...data, ...values })}
                    options={{ preserveScroll: true }}
                    className="space-y-12"
                    noValidate
                >
                    {({ errors, processing, recentlySuccessful }) => (
                        <>
                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t('settings.agentLessons.title', {
                                        product: product.name,
                                    })}
                                    description={t(
                                        'settings.agentLessons.description',
                                    )}
                                />
                                <FieldGroup className="gap-6">
                                    <SwitchField
                                        id="is_capture_enabled"
                                        label={t(
                                            'settings.agentLessons.capture',
                                        )}
                                        description={t(
                                            'settings.agentLessons.captureHint',
                                        )}
                                        checked={values.is_capture_enabled}
                                        onChange={(checked) =>
                                            setValues((current) => ({
                                                ...current,
                                                is_capture_enabled: checked,
                                            }))
                                        }
                                        error={errors.is_capture_enabled}
                                    />
                                    <SwitchField
                                        id="is_recall_enabled"
                                        label={t(
                                            'settings.agentLessons.recall',
                                        )}
                                        description={t(
                                            'settings.agentLessons.recallHint',
                                        )}
                                        checked={values.is_recall_enabled}
                                        onChange={(checked) =>
                                            setValues((current) => ({
                                                ...current,
                                                is_recall_enabled: checked,
                                            }))
                                        }
                                        error={errors.is_recall_enabled}
                                    />
                                </FieldGroup>
                            </div>

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.agentLessons.draftsTitle',
                                    )}
                                    description={t(
                                        'settings.agentLessons.draftsDescription',
                                    )}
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
                                            onChange={(checked) =>
                                                setValues((current) => ({
                                                    ...current,
                                                    signals: {
                                                        ...current.signals,
                                                        [signal]: checked,
                                                    },
                                                }))
                                            }
                                            error={errors[`signals.${signal}`]}
                                        />
                                    ))}
                                    <Field
                                        data-invalid={
                                            errors.daily_draft_limit
                                                ? true
                                                : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="daily_draft_limit">
                                            {t(
                                                'settings.agentLessons.dailyLimit',
                                            )}
                                        </FieldLabel>
                                        <Input
                                            id="daily_draft_limit"
                                            type="number"
                                            min={1}
                                            max={maximumDailyDrafts}
                                            required
                                            value={values.daily_draft_limit}
                                            onChange={(event) =>
                                                setValues((current) => ({
                                                    ...current,
                                                    daily_draft_limit:
                                                        event.target.value,
                                                }))
                                            }
                                            aria-invalid={
                                                errors.daily_draft_limit
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.daily_draft_limit
                                                    ? 'daily_draft_limit-error daily_draft_limit-hint'
                                                    : 'daily_draft_limit-hint'
                                            }
                                        />
                                        <FieldDescription id="daily_draft_limit-hint">
                                            {t(
                                                'settings.agentLessons.dailyLimitHint',
                                                { maximum: maximumDailyDrafts },
                                            )}
                                        </FieldDescription>
                                        <FieldError id="daily_draft_limit-error">
                                            {errors.daily_draft_limit}
                                        </FieldError>
                                    </Field>
                                </FieldGroup>
                            </div>

                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                data-test="agent-lesson-settings-save"
                            />
                        </>
                    )}
                </Form>
            </SettingsLayout>
        </AppLayout>
    );
}
