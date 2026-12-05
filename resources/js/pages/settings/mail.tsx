import { Head } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editMail } from '@/routes/instance/mail';

/**
 * Instance → Mail: SMTP and sender live in environment variables for now.
 */
export default function InstanceMailSettingsPage() {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.mail');

    return (
        <AppLayout breadcrumbs={[{ title, href: editMail.url() }]}>
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.mail.description')}
                    />
                    <PageEmptyState
                        compact
                        icon={Mail}
                        title={t('settings.mail.emptyTitle')}
                        description={t('settings.mail.emptyDescription')}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
