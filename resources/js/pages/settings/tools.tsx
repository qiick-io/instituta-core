import { Head } from '@inertiajs/react';
import { Wrench } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editAiTools } from '@/routes/ai-settings/tools';
import { edit as editProfile } from '@/routes/profile';

/**
 * AI → Tools: write-tool and approval controls are not configurable yet.
 */
export default function AiToolsSettingsPage() {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.tools');

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: editAiTools.url() },
            ]}
        >
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.aiTools.description')}
                    />
                    <PageEmptyState
                        compact
                        icon={Wrench}
                        title={t('settings.aiTools.emptyTitle')}
                        description={t('settings.aiTools.emptyDescription')}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
