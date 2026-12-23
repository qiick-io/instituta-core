import { Head } from '@inertiajs/react';
import { ListTodo } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { index as jobsIndex } from '@/routes/jobs';
import { edit as editProfile } from '@/routes/profile';

type FailedJob = {
    uuid: string;
    queue: string;
    display_name: string;
    exception: string;
    failed_at: string;
};

/**
 * System → Jobs: pending count and recent failed queue rows.
 */
export default function JobsSettingsPage({
    pending_count: pendingCount,
    failed,
    queueConnection,
}: {
    pending_count: number;
    failed: FailedJob[];
    queueConnection: string;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.jobs');
    const isEmpty = pendingCount === 0 && failed.length === 0;

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: jobsIndex.url() },
            ]}
        >
            <SettingsLayout wide>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.jobs.description', {
                            connection: queueConnection,
                        })}
                    />
                    <p className="text-sm text-muted-foreground">
                        {t('settings.jobs.pendingCount', {
                            count: pendingCount,
                        })}
                    </p>
                    {isEmpty ? (
                        <PageEmptyState
                            compact
                            icon={ListTodo}
                            title={t('settings.jobs.emptyTitle')}
                            description={t('settings.jobs.emptyDescription')}
                        />
                    ) : (
                        <div className="space-y-3">
                            <h2 className="text-sm font-medium">
                                {t('settings.jobs.failedHeading')}
                            </h2>
                            {failed.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('settings.jobs.noFailed')}
                                </p>
                            ) : (
                                <ul className="divide-y rounded-md border">
                                    {failed.map((job) => (
                                        <li
                                            key={job.uuid}
                                            className="space-y-1 px-4 py-3"
                                        >
                                            <p className="font-mono text-sm">
                                                {job.display_name}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {job.queue} · {job.failed_at}
                                            </p>
                                            <p className="text-xs wrap-break-word text-muted-foreground">
                                                {job.exception}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    )}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
