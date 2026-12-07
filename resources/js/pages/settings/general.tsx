import { Form, Head } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import InstanceSettingsController from '@/actions/App/Http/Controllers/Settings/InstanceSettingsController';
import Heading from '@/components/heading';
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
import type { InstanceSettingsForm } from '@/types';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';

type GeneralInstanceSettings = Pick<
    InstanceSettingsForm,
    'app_name' | 'description' | 'report_bug_url' | 'activity_retention_days'
>;

type Props = {
    instance: GeneralInstanceSettings;
    organisationName: string | null;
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
        activity_retention_days: instance.activity_retention_days,
    };
}

/**
 * Settings → General: the instance name and description, the bug report link, and
 * activity log retention. Copied from Excubia's project settings.
 */
export default function InstanceSettingsPage({
    instance,
    organisationName,
}: Props) {
    const { t } = useTranslation();
    const layoutProps = {
        breadcrumbs: [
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
        form.activity_retention_days !== initialForm.activity_retention_days;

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
                                                <Field
                                                    data-invalid={
                                                        errors.organisation_name
                                                            ? true
                                                            : undefined
                                                    }
                                                >
                                                    <FieldLabel htmlFor="organisation_name">
                                                        {t(
                                                            'settings.instance.organisationName',
                                                        )}
                                                    </FieldLabel>
                                                    <Input
                                                        id="organisation_name"
                                                        name="organisation_name"
                                                        value={
                                                            form.organisation_name
                                                        }
                                                        onChange={(event) =>
                                                            setForm(
                                                                (current) => ({
                                                                    ...current,
                                                                    organisation_name:
                                                                        event
                                                                            .target
                                                                            .value,
                                                                }),
                                                            )
                                                        }
                                                        required
                                                        aria-invalid={
                                                            errors.organisation_name
                                                                ? true
                                                                : undefined
                                                        }
                                                        aria-describedby={
                                                            errors.organisation_name
                                                                ? 'organisation-name-error'
                                                                : undefined
                                                        }
                                                    />
                                                    <FieldError id="organisation-name-error">
                                                        {
                                                            errors.organisation_name
                                                        }
                                                    </FieldError>
                                                </Field>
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

                                    <div className="space-y-6">
                                        <Heading
                                            variant="small"
                                            title={t(
                                                'settings.instance.retentionTitle',
                                            )}
                                            description={t(
                                                'settings.instance.retentionDescription',
                                            )}
                                        />

                                        <FieldGroup className="gap-6">
                                            <Field
                                                data-invalid={
                                                    errors.activity_retention_days
                                                        ? true
                                                        : undefined
                                                }
                                            >
                                                <FieldLabel htmlFor="activity_retention_days">
                                                    {t(
                                                        'settings.instance.activityRetentionDays',
                                                    )}
                                                </FieldLabel>
                                                <Input
                                                    id="activity_retention_days"
                                                    name="activity_retention_days"
                                                    type="number"
                                                    min={1}
                                                    max={3650}
                                                    value={
                                                        form.activity_retention_days
                                                    }
                                                    onChange={(event) =>
                                                        setForm((current) => ({
                                                            ...current,
                                                            activity_retention_days:
                                                                Number(
                                                                    event.target
                                                                        .value,
                                                                ),
                                                        }))
                                                    }
                                                    aria-invalid={
                                                        errors.activity_retention_days
                                                            ? true
                                                            : undefined
                                                    }
                                                    aria-describedby={
                                                        errors.activity_retention_days
                                                            ? 'instance-activity-retention-error'
                                                            : 'instance-activity-retention-hint'
                                                    }
                                                />
                                                <FieldDescription id="instance-activity-retention-hint">
                                                    {t(
                                                        'settings.instance.activityRetentionDaysHint',
                                                    )}
                                                </FieldDescription>
                                                <FieldError id="instance-activity-retention-error">
                                                    {
                                                        errors.activity_retention_days
                                                    }
                                                </FieldError>
                                            </Field>
                                        </FieldGroup>
                                    </div>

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
