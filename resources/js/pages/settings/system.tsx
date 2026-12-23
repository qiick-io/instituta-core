import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { appLocale } from '@/lib/format';
import { index as systemIndex } from '@/routes/system';
import { edit as editProfile } from '@/routes/profile';

/**
 * System → System: readiness checks and runtime versions.
 */
export default function SystemSettingsPage({
    status,
    checks,
    version,
    phpVersion,
    laravelVersion,
    environment,
}: {
    status: 'ok' | 'fail';
    checks: Record<string, string>;
    version: string;
    phpVersion: string;
    laravelVersion: string;
    environment: string;
}) {
    const { t, i18n } = useTranslation();
    const title = t('settingsNavigation.items.system');
    const locale = appLocale(i18n.language);

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: systemIndex.url() },
            ]}
        >
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.system.description')}
                    />
                    <p className="sr-only">{locale}</p>
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-sm text-muted-foreground">
                            {t('settings.system.readiness')}
                        </span>
                        <Badge
                            variant={
                                status === 'ok' ? 'success' : 'destructive'
                            }
                        >
                            {status === 'ok'
                                ? t('settings.system.ready')
                                : t('settings.system.notReady')}
                        </Badge>
                    </div>
                    <dl className="divide-y rounded-md border">
                        {Object.entries(checks).map(([name, checkStatus]) => (
                            <div
                                key={name}
                                className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3"
                            >
                                <dt className="text-sm text-muted-foreground">
                                    {name}
                                </dt>
                                <dd className="font-mono text-sm">
                                    {checkStatus}
                                </dd>
                            </div>
                        ))}
                        <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                            <dt className="text-sm text-muted-foreground">
                                {t('settings.system.environment')}
                            </dt>
                            <dd className="font-mono text-sm">{environment}</dd>
                        </div>
                        <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                            <dt className="text-sm text-muted-foreground">
                                {t('settings.system.appVersion')}
                            </dt>
                            <dd className="font-mono text-sm">{version}</dd>
                        </div>
                        <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                            <dt className="text-sm text-muted-foreground">
                                {t('settings.system.phpVersion')}
                            </dt>
                            <dd className="font-mono text-sm">{phpVersion}</dd>
                        </div>
                        <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3">
                            <dt className="text-sm text-muted-foreground">
                                {t('settings.system.laravelVersion')}
                            </dt>
                            <dd className="font-mono text-sm">
                                {laravelVersion}
                            </dd>
                        </div>
                    </dl>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
