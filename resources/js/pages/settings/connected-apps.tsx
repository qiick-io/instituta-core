import { Head, router, usePage } from '@inertiajs/react';
import { AppWindow, KeyRound } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import {
    Tabs,
    TabsContent,
    TabsList,
    TabsTrigger,
} from '@/components/ui/tabs';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import connectedAppRoutes from '@/routes/mcp-oauth/connected-apps';

type ConnectedApp = {
    id: string;
    client: { name: string | null; redirectHosts: string[] };
};

/** Lets the signed-in user review and revoke the MCP clients they authorised. */
export default function ConnectedApps({
    connectedApps,
}: {
    connectedApps: ConnectedApp[];
}) {
    const { t } = useTranslation();
    const { auth } = useCan();
    const { url } = usePage();
    const [selectedApp, setSelectedApp] = useState<ConnectedApp | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const title = t('settingsNavigation.items.connected-apps');
    const canManageClients = Boolean(auth.canManageSettings);
    const initialTab = url.includes('tab=clients') ? 'clients' : 'apps';
    const appName = (app: ConnectedApp) =>
        app.client.name || t('settings.connectedApps.unknownClient');

    const appsList =
        connectedApps.length === 0 ? (
            <PageEmptyState
                compact
                icon={AppWindow}
                title={t('settings.connectedApps.emptyTitle')}
                description={t('settings.connectedApps.emptyDescription')}
            />
        ) : (
            <ul className="divide-y">
                {connectedApps.map((app) => (
                    <li
                        key={app.id}
                        className="flex flex-wrap items-center justify-between gap-2 py-3"
                    >
                        <div className="min-w-0 wrap-break-word">
                            <p className="text-sm font-medium">
                                {appName(app)}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {app.client.redirectHosts.join(', ')}
                            </p>
                        </div>
                        <Button
                            variant="destructive-outline"
                            aria-label={t(
                                'settings.connectedApps.revokeApp',
                                { name: appName(app) },
                            )}
                            onClick={() => setSelectedApp(app)}
                        >
                            {t('settings.connectedApps.revoke')}
                        </Button>
                    </li>
                ))}
            </ul>
        );

    return (
        <AppLayout breadcrumbs={[{ title, href: connectedAppRoutes.index() }]}>
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.connectedApps.description')}
                    />
                    {canManageClients ? (
                        <Tabs defaultValue={initialTab}>
                            <TabsList>
                                <TabsTrigger value="apps">
                                    {t('settings.connectedApps.tabApps')}
                                </TabsTrigger>
                                <TabsTrigger value="clients">
                                    {t('settings.connectedApps.tabClients')}
                                </TabsTrigger>
                            </TabsList>
                            <TabsContent value="apps" className="mt-6">
                                {appsList}
                            </TabsContent>
                            <TabsContent value="clients" className="mt-6">
                                <PageEmptyState
                                    compact
                                    icon={KeyRound}
                                    title={t(
                                        'settings.connectedApps.clientsEmptyTitle',
                                    )}
                                    description={t(
                                        'settings.connectedApps.clientsEmptyDescription',
                                    )}
                                />
                            </TabsContent>
                        </Tabs>
                    ) : (
                        appsList
                    )}
                </div>

                <ConfirmDestructiveDialog
                    open={selectedApp !== null}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            setSelectedApp(null);
                        }
                    }}
                    title={t('settings.connectedApps.confirmTitle', {
                        name: selectedApp ? appName(selectedApp) : '',
                    })}
                    description={t('settings.connectedApps.confirmDescription')}
                    confirmLabel={t('settings.connectedApps.revoke')}
                    confirming={isRevoking}
                    onConfirm={() => {
                        if (!selectedApp) {
                            return;
                        }

                        setIsRevoking(true);
                        router.visit(
                            connectedAppRoutes.destroy(selectedApp.id),
                            {
                                preserveScroll: true,
                                onFinish: () => {
                                    setIsRevoking(false);
                                    setSelectedApp(null);
                                },
                            },
                        );
                    }}
                />
            </SettingsLayout>
        </AppLayout>
    );
}
