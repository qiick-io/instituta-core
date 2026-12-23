import { Link } from '@inertiajs/react';
import { Activity, Gauge, LayoutDashboard } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { dashboard } from '@/routes';
import { activity, value } from '@/routes/dashboard';

type DashboardTabsProps = {
    view: 'overview' | 'value' | 'activity';
};

/** Line tabs under the header: each dashboard view keeps its own URL (app-ui docs/dashboard.md). */
export function DashboardTabs({ view }: DashboardTabsProps) {
    const { t } = useTranslation();
    const views = [
        { key: 'overview', href: dashboard.url(), icon: LayoutDashboard },
        { key: 'value', href: value.url(), icon: Gauge },
        { key: 'activity', href: activity.url(), icon: Activity },
    ] as const;

    return (
        <Tabs
            value={view}
            activationMode="manual"
            className="overflow-x-auto border-b px-4"
        >
            <TabsList variant="line" aria-label={t('dashboard.tabs.ariaLabel')}>
                {views.map(({ key, href, icon: Icon }) => (
                    <TabsTrigger
                        key={key}
                        asChild
                        aria-controls={undefined}
                        value={key}
                    >
                        <Link href={href}>
                            <Icon />
                            {t(`dashboard.tabs.${key}`)}
                        </Link>
                    </TabsTrigger>
                ))}
            </TabsList>
        </Tabs>
    );
}
