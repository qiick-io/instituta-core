import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editPerformance } from '@/routes/instance/performance';
import { edit as editProfile } from '@/routes/profile';

type PerformanceStatus = {
    cacheStore: string;
    queueConnection: string;
    appEnv: string;
    appDebug: boolean;
};

type BootstrapStatus = {
    configCached: boolean;
    routesCached: boolean;
    eventsCached: boolean;
};

/**
 * Instance → Performance: cache, queue and bootstrap cache status.
 */
export default function InstancePerformanceSettingsPage({
    status,
    bootstrap,
}: {
    status: PerformanceStatus;
    bootstrap: BootstrapStatus;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.performance');

    const rows: { label: string; value: string }[] = [
        {
            label: t('settings.performance.cacheStore'),
            value: status.cacheStore,
        },
        {
            label: t('settings.performance.queueConnection'),
            value: status.queueConnection,
        },
        {
            label: t('settings.performance.appEnv'),
            value: status.appEnv,
        },
        {
            label: t('settings.performance.appDebug'),
            value: status.appDebug
                ? t('settings.performance.on')
                : t('settings.performance.off'),
        },
        {
            label: t('settings.performance.configCached'),
            value: bootstrap.configCached
                ? t('settings.performance.on')
                : t('settings.performance.off'),
        },
        {
            label: t('settings.performance.routesCached'),
            value: bootstrap.routesCached
                ? t('settings.performance.on')
                : t('settings.performance.off'),
        },
        {
            label: t('settings.performance.eventsCached'),
            value: bootstrap.eventsCached
                ? t('settings.performance.on')
                : t('settings.performance.off'),
        },
    ];

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: editPerformance.url() },
            ]}
        >
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.performance.description')}
                    />
                    <dl className="divide-y rounded-md border">
                        {rows.map((row) => (
                            <div
                                key={row.label}
                                className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3"
                            >
                                <dt className="text-sm text-muted-foreground">
                                    {row.label}
                                </dt>
                                <dd className="font-mono text-sm">
                                    {row.value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
