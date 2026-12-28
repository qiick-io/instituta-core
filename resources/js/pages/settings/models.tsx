import { Form, Head } from '@inertiajs/react';
import { Bot } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Badge } from '@/components/ui/badge';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import {
    edit as editAiModels,
    update as updateAiModels,
} from '@/routes/ai-settings/models';
import { edit as editProfile } from '@/routes/profile';

type AssistantStatus = {
    enabled: boolean;
    provider: string;
    online: boolean;
    model: string | null;
    contextWindow: number | null;
};

/**
 * AI → Models: the audited assistant switch, then provider and model status.
 */
export default function AiModelsSettingsPage({
    assistant,
}: {
    assistant: AssistantStatus;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.models');
    const [isEnabledSelection, setIsEnabledSelection] = useState(
        assistant.enabled,
    );
    const toggleId = useId();
    const descriptionId = useId();

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: editAiModels.url() },
            ]}
        >
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.aiModels.description')}
                    />
                    <Form
                        {...updateAiModels.form()}
                        className="space-y-4"
                        transform={() => ({ is_enabled: isEnabledSelection })}
                        options={{ preserveScroll: true }}
                    >
                        {({ errors, processing, recentlySuccessful }) => (
                            <>
                                <Field
                                    data-invalid={Boolean(errors.is_enabled)}
                                >
                                    <div className="flex items-center gap-3">
                                        <Switch
                                            id={toggleId}
                                            checked={isEnabledSelection}
                                            onCheckedChange={
                                                setIsEnabledSelection
                                            }
                                            aria-describedby={descriptionId}
                                            disabled={processing}
                                        />
                                        <FieldLabel htmlFor={toggleId}>
                                            {t('settings.aiModels.enable')}
                                        </FieldLabel>
                                    </div>
                                    <FieldDescription id={descriptionId}>
                                        {t(
                                            'settings.aiModels.enableDescription',
                                        )}
                                    </FieldDescription>
                                    <FieldError>{errors.is_enabled}</FieldError>
                                </Field>
                                <SettingsFormActions
                                    processing={processing}
                                    recentlySuccessful={recentlySuccessful}
                                />
                            </>
                        )}
                    </Form>
                    {!assistant.enabled ? (
                        <PageEmptyState
                            compact
                            icon={Bot}
                            title={t('settings.aiModels.disabledTitle')}
                            description={t(
                                'settings.aiModels.disabledDescription',
                            )}
                        />
                    ) : (
                        <dl className="divide-y rounded-md border">
                            <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                                <dt className="text-sm text-muted-foreground">
                                    {t('settings.aiModels.provider')}
                                </dt>
                                <dd className="font-mono text-sm">
                                    {assistant.provider !== ''
                                        ? assistant.provider
                                        : t(
                                              'settings.aiModels.providerNotConfigured',
                                          )}
                                </dd>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                                <dt className="text-sm text-muted-foreground">
                                    {t('settings.aiModels.status')}
                                </dt>
                                <dd>
                                    <Badge
                                        variant={
                                            assistant.online
                                                ? 'success'
                                                : 'destructive'
                                        }
                                    >
                                        {assistant.online
                                            ? t('settings.aiModels.online')
                                            : t('settings.aiModels.offline')}
                                    </Badge>
                                </dd>
                            </div>
                            <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                                <dt className="text-sm text-muted-foreground">
                                    {t('settings.aiModels.model')}
                                </dt>
                                <dd className="font-mono text-sm">
                                    {assistant.model ??
                                        t('settings.aiModels.modelUnknown')}
                                </dd>
                            </div>
                            {assistant.contextWindow !== null ? (
                                <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                                    <dt className="text-sm text-muted-foreground">
                                        {t('settings.aiModels.contextWindow')}
                                    </dt>
                                    <dd className="font-mono text-sm">
                                        {assistant.contextWindow}
                                    </dd>
                                </div>
                            ) : null}
                        </dl>
                    )}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
