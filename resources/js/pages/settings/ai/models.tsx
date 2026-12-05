import { Head } from '@inertiajs/react';
import { Bot } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editAiModels } from '@/routes/ai-settings/models';

type AssistantStatus = {
    enabled: boolean;
    provider: string;
    online: boolean;
    model: string | null;
    contextWindow: number | null;
};

/**
 * AI → Models: configured assistant provider and model status.
 */
export default function AiModelsSettingsPage({
    assistant,
}: {
    assistant: AssistantStatus;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.ai-models');

    return (
        <AppLayout breadcrumbs={[{ title, href: editAiModels.url() }]}>
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.aiModels.description')}
                    />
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
                                    {assistant.provider}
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
