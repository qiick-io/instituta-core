import { Head, router } from '@inertiajs/react';
import { Plug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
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
    const [selectedApp, setSelectedApp] = useState<ConnectedApp | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const title = t('settingsNavigation.items.connected-apps');
    const appName = (app: ConnectedApp) =>
        app.client.name || t('settings.connectedApps.unknownClient');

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
                    {connectedApps.length === 0 ? (
                        <PageEmptyState
                            compact
                            icon={Plug}
                            title={t('settings.connectedApps.emptyTitle')}
                            description={t(
                                'settings.connectedApps.emptyDescription',
                            )}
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
                                            {app.client.redirectHosts.join(
                                                ', ',
                                            )}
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
