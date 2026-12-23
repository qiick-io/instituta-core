import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppWindow } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { ConnectedAppsAdmin } from '@/components/settings/connected-apps-admin';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import {
    activateLinkedTabOnSpace,
    connectedAppsTabFromUrl,
} from '@/lib/connected-apps-tab';
import { oauthRequest, oauthResponseStatus } from '@/lib/mcp-oauth-http';
import { toast } from '@/lib/toast';
import connectedAppRoutes from '@/routes/mcp-oauth/connected-apps';
import { edit as editProfile } from '@/routes/profile';

type ConnectedApp = {
    id: string;
    client: { name: string | null; redirectHosts: string[] };
    revocationReason?: string | null;
};

/** Lets the signed-in user review and revoke the MCP clients they authorised. */
export default function ConnectedApps({
    connectedApps,
    revokedApps,
    pendingGrantIds,
    adminOrganisations,
}: {
    connectedApps: ConnectedApp[];
    revokedApps: ConnectedApp[];
    pendingGrantIds: string[];
    adminOrganisations: { id: string; name: string }[];
}) {
    const { t } = useTranslation();
    const { auth } = useCan();
    const { url } = usePage();
    const [selectedApp, setSelectedApp] = useState<ConnectedApp | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const [pendingResponses, setPendingResponses] = useState<string[]>([]);
    const title = t('settingsNavigation.items.connected-apps');
    const canManageClients =
        Boolean(auth.canManageSettings) || adminOrganisations.length > 0;
    const activeTab = connectedAppsTabFromUrl(url);
    const appsTabHref = connectedAppRoutes.index.url();
    const clientsTabHref = connectedAppRoutes.index.url({
        query: { tab: 'clients' },
    });
    const appName = (app: ConnectedApp) =>
        app.client.name || t('settings.connectedApps.unknownClient');
    const pending = new Set([...pendingGrantIds, ...pendingResponses]);
    const revoked = new Set(revokedApps.map((app) => app.id));
    const apps = [...connectedApps, ...revokedApps];
    const hasPending = apps.some((app) => pending.has(app.id));

    function refresh(shouldRestoreFocus = false) {
        router.reload({
            only: ['connectedApps', 'revokedApps', 'pendingGrantIds'],
            onSuccess: () => {
                setPendingResponses([]);
                if (shouldRestoreFocus) {
                    requestAnimationFrame(() => {
                        if (document.activeElement === document.body) {
                            document
                                .querySelector<HTMLElement>('#main-content')
                                ?.focus({ preventScroll: true });
                        }
                    });
                }
            },
        });
    }

    async function revoke(app: ConnectedApp) {
        setIsRevoking(true);
        try {
            await oauthRequest(connectedAppRoutes.destroy(app.id));
            refresh(true);
        } catch (error) {
            if (oauthResponseStatus(error) === 409) {
                setPendingResponses((current) => [...current, app.id]);
            } else {
                toast.error(t('settings.connectedApps.revokeFailed'));
            }
        } finally {
            setIsRevoking(false);
            setSelectedApp(null);
        }
    }

    const appsList =
        apps.length === 0 ? (
            <PageEmptyState
                compact
                icon={AppWindow}
                title={t('settings.connectedApps.emptyTitle')}
                description={t('settings.connectedApps.emptyDescription')}
            />
        ) : (
            <div className="space-y-3">
                {hasPending && (
                    <Alert role="status">
                        <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
                            {t('settings.connectedApps.credentialsDisabled')}
                            <Button
                                variant="outline"
                                type="button"
                                onClick={() => refresh()}
                            >
                                {t('settings.connectedApps.refresh')}
                            </Button>
                        </AlertDescription>
                    </Alert>
                )}
                <ul className="divide-y">
                    {apps.map((app) => (
                        <li
                            key={app.id}
                            className={`flex flex-wrap items-center justify-between gap-2 py-3 ${revoked.has(app.id) ? 'text-muted-foreground' : ''}`}
                        >
                            <div className="min-w-0 wrap-break-word">
                                <p className="text-sm font-medium">
                                    {appName(app)}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {app.client.redirectHosts.join(', ')}
                                </p>
                            </div>
                            {pending.has(app.id) ? (
                                <Badge variant="secondary">
                                    {t('settings.connectedApps.pending')}
                                </Badge>
                            ) : revoked.has(app.id) ? (
                                <span className="text-sm">
                                    {t(
                                        'settings.connectedApps.revokedWithReason',
                                        {
                                            reason: t(
                                                `settings.connectedApps.reasons.${app.revocationReason ?? 'unknown'}`,
                                                {
                                                    defaultValue: t(
                                                        'settings.connectedApps.reasons.unknown',
                                                    ),
                                                },
                                            ),
                                        },
                                    )}
                                </span>
                            ) : (
                                <Button
                                    variant="destructive-outline"
                                    aria-label={t(
                                        'settings.connectedApps.revokeApp',
                                        {
                                            name: appName(app),
                                        },
                                    )}
                                    onClick={() => setSelectedApp(app)}
                                >
                                    {t('settings.connectedApps.revoke')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
        );

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: connectedAppRoutes.index() },
            ]}
        >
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
                        <Tabs
                            value={activeTab}
                            activationMode="manual"
                            className="overflow-x-auto border-b"
                        >
                            <TabsList
                                variant="line"
                                aria-label={t(
                                    'settings.connectedApps.tabsLabel',
                                )}
                            >
                                <TabsTrigger
                                    value="apps"
                                    asChild
                                    aria-controls={undefined}
                                >
                                    <Link
                                        href={appsTabHref}
                                        preserveScroll
                                        preserveState
                                        onKeyDown={activateLinkedTabOnSpace}
                                    >
                                        {t('settings.connectedApps.tabApps')}
                                    </Link>
                                </TabsTrigger>
                                <TabsTrigger
                                    value="clients"
                                    asChild
                                    aria-controls={undefined}
                                >
                                    <Link
                                        href={clientsTabHref}
                                        preserveScroll
                                        preserveState
                                        onKeyDown={activateLinkedTabOnSpace}
                                    >
                                        {t('settings.connectedApps.tabClients')}
                                    </Link>
                                </TabsTrigger>
                            </TabsList>
                            <TabsContent value="apps" className="mt-6">
                                {appsList}
                            </TabsContent>
                            <TabsContent value="clients" className="mt-6">
                                {adminOrganisations.length > 0 ? (
                                    <ConnectedAppsAdmin
                                        organisations={adminOrganisations}
                                    />
                                ) : (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'settings.connectedApps.admin.noOrganisations',
                                        )}
                                    </p>
                                )}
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
                        if (selectedApp) {
                            void revoke(selectedApp);
                        }
                    }}
                />
            </SettingsLayout>
        </AppLayout>
    );
}
