import { Head } from '@inertiajs/react';
import { PanelLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editSidebar } from '@/routes/instance/sidebar';

/**
 * Instance → Sidebar: placeholder until module order and pinning ship.
 */
export default function InstanceSidebarSettingsPage() {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.sidebar');

    return (
        <AppLayout breadcrumbs={[{ title, href: editSidebar.url() }]}>
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.sidebar.description')}
                    />
                    <PageEmptyState
                        compact
                        icon={PanelLeft}
                        title={t('settings.sidebar.emptyTitle')}
                        description={t('settings.sidebar.emptyDescription')}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
