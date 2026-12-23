import { Head, Link } from '@inertiajs/react';
import { FileText, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import {
    MailTemplatesEditor,
    type PlaceholdersMap,
    type TemplatesMap,
} from '@/components/settings/mail-templates-editor';
import AppLayout from '@/layouts/app-layout';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import type { BreadcrumbItem } from '@/types';

const MAIL_HREF = '/settings/instance/mail';
const MAIL_DELIVERY_HREF = '/settings/instance/mail?tab=delivery';

type Props = {
    templates: TemplatesMap;
    defaults: TemplatesMap;
    placeholders: PlaceholdersMap;
    availableLocales: Record<string, string>;
};

type MailTab = 'templates' | 'delivery';

/**
 * Instance → Mail: transactional templates (tab) and SMTP/sender (empty until wired).
 */
export default function MailSettingsPage({
    templates,
    defaults,
    placeholders,
    availableLocales,
    tab = 'templates',
}: Props & { tab?: MailTab }) {
    const { t } = useTranslation();

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settingsNavigation.title'), href: editProfile() },
        {
            title: t('settings.mail.breadcrumb'),
            href: MAIL_HREF,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.mail.head')} />

            <h1 className="sr-only">{t('settings.mail.head')}</h1>

            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.mail')}
                    description={t('settings.mail.pageDescription')}
                />
                <nav
                    aria-label={t('settings.mail.tabsLabel')}
                    className="flex flex-wrap gap-1 overflow-x-auto border-b"
                >
                    <Link
                        href={MAIL_HREF}
                        aria-current={tab === 'templates' ? 'page' : undefined}
                        className={
                            tab === 'templates'
                                ? 'relative inline-flex items-center gap-1.5 px-2 py-1 text-sm font-medium text-foreground after:absolute after:inset-x-0 after:bottom-[-1px] after:h-0.5 after:bg-foreground'
                                : 'inline-flex items-center gap-1.5 px-2 py-1 text-sm font-medium text-foreground/60 hover:text-foreground'
                        }
                    >
                        <FileText className="size-4" aria-hidden />
                        {t('settings.mail.tabs.templates')}
                    </Link>
                    <Link
                        href={MAIL_DELIVERY_HREF}
                        aria-current={tab === 'delivery' ? 'page' : undefined}
                        className={
                            tab === 'delivery'
                                ? 'relative inline-flex items-center gap-1.5 px-2 py-1 text-sm font-medium text-foreground after:absolute after:inset-x-0 after:bottom-[-1px] after:h-0.5 after:bg-foreground'
                                : 'inline-flex items-center gap-1.5 px-2 py-1 text-sm font-medium text-foreground/60 hover:text-foreground'
                        }
                    >
                        <Send className="size-4" aria-hidden />
                        {t('settings.mail.tabs.delivery')}
                    </Link>
                </nav>
                {tab === 'delivery' ? (
                    <PageEmptyState
                        icon={Send}
                        title={t('settings.mail.deliveryEmptyTitle')}
                        description={t(
                            'settings.mail.deliveryEmptyDescription',
                        )}
                    />
                ) : (
                    <MailTemplatesEditor
                        templates={templates}
                        defaults={defaults}
                        placeholders={placeholders}
                        availableLocales={availableLocales}
                    />
                )}
            </SettingsLayout>
        </AppLayout>
    );
}
