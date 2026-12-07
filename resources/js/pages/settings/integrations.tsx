import { Head } from '@inertiajs/react';
import { Plug } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { GitCredentialsSection } from '@/components/settings/git-credentials-section';
import { McpOAuthSection } from '@/components/settings/mcp-oauth-section';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProfile } from '@/routes/profile';

export type GitCredentialRow = {
    id: string;
    name: string;
    host: string;
    kind: string;
    username: string | null;
    secret_hint: string;
    expires_at: string;
    last_used_at: string | null;
    is_expired: boolean;
    is_expiring_soon: boolean;
    sources_count: number;
};

type Props = {
    canManageGitCredentials: boolean;
    credentials: GitCredentialRow[];
    allowedHosts: string[];
    hasOrganisation: boolean;
    canAddSource: boolean;
    integrationsUrl: string;
    mcpOAuth: { isAllowed: boolean; hasValidIssuer: boolean; url: string };
};

/**
 * Instance → Integrations: remote AI clients and organisation Git credentials.
 */
export default function InstanceIntegrationsSettingsPage({
    canManageGitCredentials,
    credentials,
    allowedHosts,
    hasOrganisation,
    canAddSource,
    integrationsUrl,
    mcpOAuth,
}: Props) {
    const { t } = useTranslation();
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
                    href: integrationsUrl,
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
                {canManageGitCredentials ? (
                    <GitCredentialsSection
                        credentials={credentials}
                        allowedHosts={allowedHosts}
                        hasOrganisation={hasOrganisation}
                        canAddSource={canAddSource}
                    />
                ) : (
                    <PageEmptyState
                        compact
                        icon={Plug}
                        title={t('settings.integrations.emptyTitle')}
                        description={t(
                            'settings.integrations.emptyDescription',
                        )}
                    />
                )}
            </SettingsLayout>
        </AppLayout>
    );
}
