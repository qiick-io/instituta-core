import { Head, router } from '@inertiajs/react';
import { Brain } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { DashboardTabs } from '@/components/dashboard/dashboard-tabs';
import type { BrainStatsScope } from '@/components/dashboard/brain-stats';
import { PageLayout } from '@/components/layout/page-layout';
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { FieldHelp } from '@/components/ui/field-help';
import { Skeleton } from '@/components/ui/skeleton';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';

const PERIODS = [7, 14, 30, 90];
const DEFAULT_PERIOD = 14;
const ALL_PRODUCTS = 'all';

/** Tabs, product and period around a statistics view, or the empty state without brain access. */
export function BrainStatsPage({
    view,
    scope,
    pageUrl,
    query = {},
    filters,
    children,
}: {
    view: 'value' | 'activity';
    /** Null for an account without brain access. */
    scope: BrainStatsScope | null;
    pageUrl: string;
    /** Filters of this view that a change of product or period keeps. */
    query?: Record<string, string | undefined>;
    filters?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const title = t(
        view === 'value'
            ? 'dashboard.value.title'
            : 'dashboard.brainActivity.title',
    );
    const visit = (next: Partial<BrainStatsScope>) => {
        const { period, product } = { ...scope!, ...next };
        router.get(
            pageUrl,
            {
                ...query,
                product: product ?? undefined,
                period: period === DEFAULT_PERIOD ? undefined : period,
            },
            { preserveScroll: true, preserveState: true, replace: true },
        );
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('dashboard.title'), href: dashboard() },
                { title, href: pageUrl },
            ]}
        >
            <Head title={title} />
            <DashboardTabs view={view} />
            {scope === null ? (
                <PageLayout scrollContent>
                    <PageEmptyState
                        icon={Brain}
                        title={t('dashboard.noPerimeterTitle')}
                        description={t('dashboard.noPerimeterDescription')}
                    />
                </PageLayout>
            ) : (
                <PageLayout
                    scrollContent
                    filters={
                        <>
                            {scope.products.length > 0 ? (
                                <Combobox
                                    aria-label={t(
                                        'dashboard.stats.filterProduct',
                                    )}
                                    className="w-full sm:w-56"
                                    options={[
                                        {
                                            value: ALL_PRODUCTS,
                                            label: t(
                                                'dashboard.stats.allProducts',
                                            ),
                                        },
                                        ...scope.products.map((product) => ({
                                            value: product.id,
                                            label: product.name,
                                        })),
                                    ]}
                                    value={scope.product ?? ALL_PRODUCTS}
                                    onValueChange={(product) =>
                                        visit({
                                            product:
                                                product === ALL_PRODUCTS
                                                    ? null
                                                    : product,
                                        })
                                    }
                                />
                            ) : null}
                            {filters}
                        </>
                    }
                    filtersRight={
                        <ToggleGroup
                            type="single"
                            variant="outline"
                            aria-label={t('dashboard.stats.filterPeriod')}
                            value={String(scope.period)}
                            onValueChange={(period) =>
                                period && visit({ period: Number(period) })
                            }
                        >
                            {PERIODS.map((period) => (
                                <ToggleGroupItem
                                    key={period}
                                    value={String(period)}
                                    className="px-3"
                                >
                                    {t('dashboard.stats.periodDays', {
                                        count: period,
                                    })}
                                </ToggleGroupItem>
                            ))}
                        </ToggleGroup>
                    }
                >
                    {children}
                </PageLayout>
            )}
        </AppLayout>
    );
}

/** A flat dashboard card whose title carries its definition. */
export function StatsCard({
    title,
    help,
    action,
    className,
    children,
}: {
    title: string;
    help?: ReactNode;
    action?: ReactNode;
    className?: string;
    children: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <Card className={cn('min-w-0 gap-3 py-4', className)}>
            <CardHeader className="px-4">
                <CardTitle className="flex items-center gap-1 text-sm">
                    <h2>{title}</h2>
                    {help ? (
                        <FieldHelp
                            label={t('dashboard.stats.about', { title })}
                        >
                            {help}
                        </FieldHelp>
                    ) : null}
                </CardTitle>
                {action ? <CardAction>{action}</CardAction> : null}
            </CardHeader>
            <CardContent className="min-w-0 px-4">{children}</CardContent>
        </Card>
    );
}

/** Holds the height of a statistics view while its deferred numbers load. */
export function StatsFallback({ tileCount = 0 }: { tileCount?: number }) {
    return (
        <div className="flex flex-col gap-4" aria-busy="true">
            {tileCount > 0 ? (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    {Array.from({ length: tileCount }, (_, index) => (
                        <Skeleton key={index} className="h-28" />
                    ))}
                </div>
            ) : null}
            <Skeleton className="h-80 w-full" />
            <Skeleton className="h-64 w-full" />
        </div>
    );
}
