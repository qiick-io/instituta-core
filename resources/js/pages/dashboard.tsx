import { Deferred, Head } from '@inertiajs/react';
import { Brain } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useAddSource } from '@/components/brain/add-source';
import {
    FirstSourceSyncStatus,
    type FirstSourceSync,
} from '@/components/brain/first-source-sync-status';
import type { SourceCreationOptions } from '@/components/brain/source-form-drawer';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { DashboardOverviewPanel } from '@/components/dashboard/dashboard-overview-panel';
import { DashboardTabs } from '@/components/dashboard/dashboard-tabs';
import type { DashboardOverviewMetrics } from '@/components/dashboard/dashboard-types';
import { InstanceHealthCard } from '@/components/instance-health-card';
import type { InstanceHealthSnapshot } from '@/components/instance-health-card';
import { PageLayout } from '@/components/layout/page-layout';
import { Skeleton } from '@/components/ui/skeleton';
import { dashboard } from '@/routes';
import AppLayout from '@/layouts/app-layout';

type DashboardProps = (
    | ({
          hasPerimeter: true;
          sourceCreation: SourceCreationOptions | null;
          firstSync: FirstSourceSync | null;
      } & Partial<DashboardOverviewMetrics>)
    | { hasPerimeter: false }
) & {
    instanceHealth?: InstanceHealthSnapshot | null;
};

/**
 * The first screen after sign-in: key numbers and short lists for the session perimeter.
 * Page structure copied from externa-core `pages/dashboard.tsx`; Value and Activity are its other tabs;
 * without a perimeter it shows the empty state instead of zeros. Overview metrics load in
 * one deferred Inertia group so the first paint skips the ACL aggregations.
 */
export default function Dashboard(props: DashboardProps) {
    const { t } = useTranslation();
    const addSource = useAddSource(
        props.hasPerimeter ? props.sourceCreation : null,
        'dashboard',
    );

    const layoutProps = {
        breadcrumbs: [{ title: t('dashboard.title'), href: dashboard() }],
    };

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('dashboard.title')} />
            <DashboardTabs view="overview" />
            <PageLayout scrollContent>
                {props.hasPerimeter && props.firstSync ? (
                    <FirstSourceSyncStatus
                        key={props.firstSync.id}
                        sync={props.firstSync}
                        contentProps={[
                            'sources',
                            'sourcesTotal',
                            'contentStats',
                            'areaCounts',
                            'health',
                        ]}
                    />
                ) : null}
                {props.hasPerimeter ? (
                    <Deferred
                        data={[
                            'contentStats',
                            'areaCounts',
                            'manageableAreas',
                            'sources',
                            'sourcesTotal',
                            'proposals',
                            'apiKeys',
                            'latestActivity',
                            'health',
                        ]}
                        fallback={<DashboardOverviewFallback />}
                    >
                        <DashboardOverviewPanel
                            addSourceAction={addSource.action}
                            contentStats={props.contentStats!}
                            areaCounts={props.areaCounts!}
                            manageableAreas={props.manageableAreas ?? null}
                            sources={props.sources!}
                            sourcesTotal={props.sourcesTotal!}
                            proposals={props.proposals!}
                            apiKeys={props.apiKeys ?? null}
                            latestActivity={props.latestActivity ?? null}
                            health={props.health ?? null}
                        />
                    </Deferred>
                ) : (
                    <PageEmptyState
                        icon={Brain}
                        title={t('dashboard.noPerimeterTitle')}
                        description={t('dashboard.noPerimeterDescription')}
                    />
                )}
                {props.instanceHealth !== undefined ? (
                    <InstanceHealthCard
                        className="mt-4"
                        health={props.instanceHealth}
                    />
                ) : null}
            </PageLayout>
            {addSource.drawer}
        </AppLayout>
    );
}

/** Placeholder while the deferred overview group resolves. */
function DashboardOverviewFallback() {
    return (
        <div
            className="flex flex-col gap-4"
            aria-busy="true"
            aria-live="polite"
        >
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-12">
                {Array.from({ length: 4 }, (_, index) => (
                    <Skeleton key={index} className="h-28 xl:col-span-3" />
                ))}
            </div>
            <Skeleton className="h-64 w-full" />
        </div>
    );
}
