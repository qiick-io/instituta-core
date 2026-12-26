import { Form, Head } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import InstanceSettingsController from '@/actions/App/Http/Controllers/Settings/InstanceSettingsController';
import Heading from '@/components/heading';
import { ActivityRetentionSection } from '@/components/settings/activity-retention-section';
import { PushSettingSection } from '@/components/settings/push-setting-section';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import { Textarea } from '@/components/ui/textarea';
import { edit as editInstance } from '@/routes/instance';
import type {
    ActivityRetention,
    ActivityRetentionReadiness,
    InstanceSettingsForm,
} from '@/types';
import AppLayout from '@/layouts/app-layout';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';

type GeneralInstanceSettings = Pick<
    InstanceSettingsForm,
    | 'app_name'
    | 'description'
    | 'report_bug_url'
    | 'activity_keep_latest'
    | 'activity_retention_days'
    | 'activity_max_rows'
    | 'is_push_enabled'
>;

type Props = {
    instance: GeneralInstanceSettings;
    organisationName: string | null;
    isPushConfigured: boolean;
    activityRetention: ActivityRetention;
    activityRetentionReadiness?: ActivityRetentionReadiness;
};

function buildFormState(
    instance: GeneralInstanceSettings,
    organisationName: string | null,
) {
    return {
        organisation_name: organisationName ?? '',
        app_name: instance.app_name ?? '',
        description: instance.description ?? '',
        report_bug_url: instance.report_bug_url ?? '',
        activity_keep_latest: String(instance.activity_keep_latest),
        activity_retention_days: String(instance.activity_retention_days),
        activity_max_rows: String(instance.activity_max_rows ?? ''),
        is_push_enabled: instance.is_push_enabled,
    };
}

/**
 * Settings → General: the instance name and description, the bug report link, and
 * activity log retention. Copied from Excubia's project settings.
 */
export default function InstanceSettingsPage({
    instance,
    organisationName,
    isPushConfigured,
    activityRetention,
    activityRetentionReadiness,
}: Props) {
    const { t } = useTranslation();
    const layoutProps = {
        breadcrumbs: [
            { title: t('settingsNavigation.title'), href: editProfile() },
            {
                title: t('settingsNavigation.items.general'),
                href: editInstance(),
            },
        ],
    };
    const [form, setForm] = useState(() =>
        buildFormState(instance, organisationName),
    );
    const initialForm = useMemo(
        () => buildFormState(instance, organisationName),
        [instance, organisationName],
    );
    const isDirty =
        form.organisation_name !== initialForm.organisation_name ||
        form.app_name !== initialForm.app_name ||
        form.description !== initialForm.description ||
        form.report_bug_url !== initialForm.report_bug_url ||
        form.activity_keep_latest !== initialForm.activity_keep_latest ||
        form.activity_retention_days !== initialForm.activity_retention_days ||
        form.activity_max_rows !== initialForm.activity_max_rows ||
        form.is_push_enabled !== initialForm.is_push_enabled;

    return (
        <AppLayout {...layoutProps}>
            <SettingsLayout>
                <Head title={t('settingsNavigation.items.general')} />

                <h1 className="sr-only">
                    {t('settingsNavigation.items.general')}
                </h1>

                <UnsavedChangesGuard
                    isDirty={isDirty}
                    onDiscard={() => setForm(initialForm)}
                >
                    {() => (
                        <Form
                            {...InstanceSettingsController.update.form()}
                            options={{ preserveScroll: true }}
                            className="space-y-12"
                            noValidate
                        >
                            {({ processing, recentlySuccessful, errors }) => (
                                <>
                                    <div className="space-y-6">
                                        <Heading
                                            variant="small"
                                            title={t(
                                                'settingsNavigation.items.general',
                                            )}
                                            description={t(
                                                'settings.instance.generalDescription',
                                            )}
                                        />

                                        <FieldGroup className="gap-6">
                                            {organisationName !== null && (
                                                <OrganisationNameField
                                                    value={
                                                        form.organisation_name
                                                    }
                                                    error={
                                                        errors.organisation_name
                                                    }
                                                    onChange={(name) =>
                                                        setForm((current) => ({
                                                            ...current,
                                                            organisation_name:
                                                                name,
                                                        }))
                                                    }
                                                />
                                            )}
                                            <Field
                                                data-invalid={
                                                    errors.app_name
                                                        ? true
                                                        : undefined
                                                }
                                            >
                                                <FieldLabel htmlFor="app_name">
                                                    {t(
                                                        'settings.instance.name',
                                                    )}
                                                </FieldLabel>
                                                <Input
                                                    id="app_name"
                                                    name="app_name"
                                                    value={form.app_name}
                                                    onChange={(event) =>
                                                        setForm((current) => ({
                                                            ...current,
                                                            app_name:
                                                                event.target
                                                                    .value,
                                                        }))
                                                    }
                                                    aria-invalid={
                                                        errors.app_name
                                                            ? true
                                                            : undefined
                                                    }
                                                    aria-describedby={
                                                        errors.app_name
                                                            ? 'instance-name-error'
                                                            : undefined
                                                    }
                                                />
                                                <FieldError id="instance-name-error">
                                                    {errors.app_name}
                                                </FieldError>
                                            </Field>

                                            <Field
                                                data-invalid={
                                                    errors.description
                                                        ? true
                                                        : undefined
                                                }
                                            >
                                                <FieldLabel htmlFor="description">
                                                    {t(
                                                        'settings.instance.description',
                                                    )}
                                                </FieldLabel>
                                                <Textarea
                                                    id="description"
                                                    name="description"
                                                    value={form.description}
                                                    onChange={(event) =>
                                                        setForm((current) => ({
                                                            ...current,
                                                            description:
                                                                event.target
                                                                    .value,
                                                        }))
                                                    }
                                                    aria-invalid={
                                                        errors.description
                                                            ? true
                                                            : undefined
                                                    }
                                                    aria-describedby={
                                                        errors.description
                                                            ? 'instance-description-error'
                                                            : undefined
                                                    }
                                                />
                                                <FieldError id="instance-description-error">
                                                    {errors.description}
                                                </FieldError>
                                            </Field>
                                        </FieldGroup>
                                    </div>

                                    <Separator />

                                    <div className="space-y-6">
                                        <Heading
                                            variant="small"
                                            title={t(
                                                'settings.instance.reportingTitle',
                                            )}
                                            description={t(
                                                'settings.instance.reportingDescription',
                                            )}
                                        />

                                        <FieldGroup className="gap-6">
                                            <Field
                                                data-invalid={
                                                    errors.report_bug_url
                                                        ? true
                                                        : undefined
                                                }
                                            >
                                                <FieldLabel htmlFor="report_bug_url">
                                                    {t(
                                                        'settings.instance.reportBugUrl',
                                                    )}
                                                </FieldLabel>
                                                <Input
                                                    id="report_bug_url"
                                                    name="report_bug_url"
                                                    type="url"
                                                    value={form.report_bug_url}
                                                    onChange={(event) =>
                                                        setForm((current) => ({
                                                            ...current,
                                                            report_bug_url:
                                                                event.target
                                                                    .value,
                                                        }))
                                                    }
                                                    aria-invalid={
                                                        errors.report_bug_url
                                                            ? true
                                                            : undefined
                                                    }
                                                    aria-describedby={
                                                        errors.report_bug_url
                                                            ? 'instance-report-bug-url-error'
                                                            : 'instance-report-bug-url-hint'
                                                    }
                                                />
                                                <FieldDescription id="instance-report-bug-url-hint">
                                                    {t(
                                                        'settings.instance.reportBugUrlHint',
                                                    )}
                                                </FieldDescription>
                                                <FieldError id="instance-report-bug-url-error">
                                                    {errors.report_bug_url}
                                                </FieldError>
                                            </Field>
                                        </FieldGroup>
                                    </div>

                                    <Separator />

                                    <PushSettingSection
                                        isEnabled={form.is_push_enabled}
                                        isConfigured={isPushConfigured}
                                        onChange={(isEnabled) =>
                                            setForm((current) => ({
                                                ...current,
                                                is_push_enabled: isEnabled,
                                            }))
                                        }
                                        error={errors.is_push_enabled}
                                    />

                                    <Separator />

                                    <ActivityRetentionSection
                                        values={form}
                                        onChange={(field, value) =>
                                            setForm((current) => ({
                                                ...current,
                                                [field]: value,
                                            }))
                                        }
                                        retention={activityRetention}
                                        readiness={activityRetentionReadiness}
                                        errors={errors}
                                    />

                                    <SettingsFormActions
                                        processing={processing}
                                        recentlySuccessful={recentlySuccessful}
                                        data-test="instance-settings-save"
                                    />
                                </>
                            )}
                        </Form>
                    )}
                </UnsavedChangesGuard>
            </SettingsLayout>
        </AppLayout>
    );
}

/** Edits the active person's organisation name with the general settings form. */
function OrganisationNameField({
    value,
    onChange,
    error,
}: {
    value: string;
    onChange: (name: string) => void;
    error?: string;
}) {
    const { t } = useTranslation();

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor="organisation_name">
                {t('settings.instance.organisationName')}
            </FieldLabel>
            <Input
                id="organisation_name"
                name="organisation_name"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                required
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? 'organisation-name-error' : undefined}
            />
            <FieldError id="organisation-name-error">{error}</FieldError>
        </Field>
    );
}
