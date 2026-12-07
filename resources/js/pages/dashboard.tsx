import { Deferred, Head } from '@inertiajs/react';
import { Brain } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { DashboardOverviewPanel } from '@/components/dashboard/dashboard-overview-panel';
import type { DashboardOverviewMetrics } from '@/components/dashboard/dashboard-types';
import { PageLayout } from '@/components/layout/page-layout';
import { Skeleton } from '@/components/ui/skeleton';
import { dashboard } from '@/routes';
import AppLayout from '@/layouts/app-layout';

type DashboardProps =
    | ({
          hasPerimeter: true;
          canAddSource: boolean;
      } & Partial<DashboardOverviewMetrics>)
    | { hasPerimeter: false };

/**
 * The first screen after sign-in: key numbers and short lists for the session perimeter.
 * Page structure copied from externa-core `pages/dashboard.tsx` (one view, so no tabs);
 * without a perimeter it shows the empty state instead of zeros. Overview metrics load in
 * one deferred Inertia group so the first paint skips the ACL aggregations.
 */
export default function Dashboard(props: DashboardProps) {
    const { t } = useTranslation();

    const layoutProps = {
        breadcrumbs: [{ title: t('dashboard.title'), href: dashboard() }],
    };

    return (
        <AppLayout {...layoutProps}>
            <Head title={t('dashboard.title')} />
            <PageLayout scrollContent>
                {props.hasPerimeter ? (
                    <Deferred
                        data={[
                            'contentStats',
                            'areaCounts',
                            'sources',
                            'proposals',
                            'apiKeys',
                            'latestActivity',
                            'health',
                        ]}
                        fallback={<DashboardOverviewFallback />}
                    >
                        <DashboardOverviewPanel
                            canAddSource={props.canAddSource}
                            contentStats={props.contentStats!}
                            areaCounts={props.areaCounts!}
                            sources={props.sources!}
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
            </PageLayout>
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
