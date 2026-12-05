import { Head } from '@inertiajs/react';
import { Plug } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editIntegrations } from '@/routes/instance/integrations';

/**
 * Instance → Integrations: outgoing webhooks and messaging have no UI yet.
 */
export default function InstanceIntegrationsSettingsPage() {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.integrations');

    return (
        <AppLayout breadcrumbs={[{ title, href: editIntegrations.url() }]}>
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.integrations.description')}
                    />
                    <PageEmptyState
                        compact
                        icon={Plug}
                        title={t('settings.integrations.emptyTitle')}
                        description={t(
                            'settings.integrations.emptyDescription',
                        )}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
