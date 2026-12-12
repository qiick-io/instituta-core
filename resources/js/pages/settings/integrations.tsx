import { Head, router } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { McpOAuthSection } from '@/components/settings/mcp-oauth-section';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProfile } from '@/routes/profile';
import { edit as integrations } from '@/routes/instance/integrations';
import { index as sources } from '@/routes/repositories';
import { useCan } from '@/hooks/use-can';
import { PermissionEnum } from '@/enums/permission-enum';

type Props = {
    mcpOAuth: {
        isAllowed: boolean;
        isCimdEnabled: boolean;
        hasValidIssuer: boolean;
        url: string;
    };
};

/** Instance integrations manages remote AI clients. */
export default function InstanceIntegrationsSettingsPage({ mcpOAuth }: Props) {
    const { t } = useTranslation();
    const { can } = useCan();
    const canManageConnections = can(PermissionEnum.CanManageGitCredentials);
    useEffect(() => {
        if (
            canManageConnections &&
            window.location.hash === '#git-credentials'
        ) {
            router.get(
                sources.url({ query: { tab: 'connections' } }),
                {},
                { replace: true },
            );
        }
    }, [canManageConnections]);
    const title = t('settingsNavigation.items.integrations');

    return (
        <AppLayout
            breadcrumbs={[
                {
                    title: t('settingsNavigation.items.profile'),
                    href: editProfile.url(),
                },
                {
                    title: t('settingsNavigation.items.integrations'),
                    href: integrations.url(),
                },
            ]}
        >
            <Head title={title} />
            <SettingsLayout wide>
                <Heading
                    variant="small"
                    title={title}
                    description={t('settings.integrations.description')}
                />
                <McpOAuthSection {...mcpOAuth} />
            </SettingsLayout>
        </AppLayout>
    );
}
