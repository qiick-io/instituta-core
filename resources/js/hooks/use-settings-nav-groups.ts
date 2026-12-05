import type { ElementType } from 'react';
import { Database } from 'lucide-react';
import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { settingsNavigationIcons } from '@/components/settings-navigation';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useCurrentUrl } from '@/hooks/use-current-url';
import navigation from '@/layouts/settings/settings-navigation.json';
import { edit as editAiModels } from '@/routes/ai-settings/models';
import { edit as editAiTools } from '@/routes/ai-settings/tools';
import { index as apiKeysIndex } from '@/routes/api-keys';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editInstance } from '@/routes/instance';
import { edit as editIntegrations } from '@/routes/instance/integrations';
import { edit as editLocalization } from '@/routes/instance/localization';
import { edit as editMail } from '@/routes/instance/mail';
import { edit as editPerformance } from '@/routes/instance/performance';
import { edit as editInstanceSecurity } from '@/routes/instance/security';
import { edit as editSidebar } from '@/routes/instance/sidebar';
import { index as integrationsIndex } from '@/routes/integrations';
import { index as jobsIndex } from '@/routes/jobs';
import connectedApps from '@/routes/mcp-oauth/connected-apps';
import permissions from '@/routes/permissions';
import { edit as editProfile } from '@/routes/profile';
import { index as repositoriesIndex } from '@/routes/repositories';
import roles from '@/routes/roles';
import { edit as editSecurity } from '@/routes/security';
import { index as sessions } from '@/routes/sessions';
import { index as systemIndex } from '@/routes/system';

type SettingsLink = {
    href: string;
    icon: ElementType;
    isActive?: boolean;
};

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/instituta-core/issues/new';

/** Resolve the shared manifest's routes and access checks for both navigation surfaces. */
export function useSettingsNavLinks(): Record<
    string,
    SettingsLink | undefined
> & {
    'report-a-bug': SettingsLink;
} {
    const { can, auth } = useCan();
    const { isCurrentUrl } = useCurrentUrl();
    const { instanceSettings } = usePage().props;

    const link = (href: string, icon: ElementType): SettingsLink => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    const canManageGitCredentials = can(
        PermissionEnum.CanManageGitCredentials,
    );

    // Instance Integrations is the fleet stub for settings managers. Organisation
    // admins reuse the same nav slot for Git credentials (#492 / settings map v2).
    const integrationsLink = auth.canManageSettings
        ? link(editIntegrations.url(), settingsNavigationIcons.integrations)
        : canManageGitCredentials
          ? link(
                integrationsIndex.url(),
                settingsNavigationIcons.integrations,
            )
          : undefined;

    return {
        profile: link(editProfile.url(), settingsNavigationIcons.profile),
        security: link(editSecurity.url(), settingsNavigationIcons.security),
        sessions: link(sessions.url(), settingsNavigationIcons.sessions),
        'connected-apps': link(
            connectedApps.index.url(),
            settingsNavigationIcons['connected-apps'],
        ),
        'api-keys': link(
            apiKeysIndex.url(),
            settingsNavigationIcons['api-keys'],
        ),
        ...(auth.canManageSettings && {
            general: link(editInstance.url(), settingsNavigationIcons.general),
            localization: link(
                editLocalization.url(),
                settingsNavigationIcons.localization,
            ),
            'authentication-security': link(
                editInstanceSecurity.url(),
                settingsNavigationIcons['authentication-security'],
            ),
            mail: link(editMail.url(), settingsNavigationIcons.mail),
            appearance: link(
                editAppearance.url(),
                settingsNavigationIcons.appearance,
            ),
            sidebar: link(editSidebar.url(), settingsNavigationIcons.sidebar),
            performance: link(
                editPerformance.url(),
                settingsNavigationIcons.performance,
            ),
            jobs: link(jobsIndex.url(), settingsNavigationIcons.jobs),
            system: link(systemIndex.url(), settingsNavigationIcons.system),
            models: link(editAiModels.url(), settingsNavigationIcons.models),
            tools: link(editAiTools.url(), settingsNavigationIcons.tools),
        }),
        integrations: integrationsLink,
        roles: can(PermissionEnum.CanShowRoles)
            ? link(roles.index.url(), settingsNavigationIcons.roles)
            : undefined,
        permissions: can(PermissionEnum.CanShowPermissions)
            ? link(permissions.index.url(), settingsNavigationIcons.permissions)
            : undefined,
        repositories: link(repositoriesIndex.url(), Database),
        'report-a-bug': {
            href:
                instanceSettings?.reportBugUrl?.trim() ||
                DEFAULT_REPORT_BUG_URL,
            icon: settingsNavigationIcons['report-a-bug'],
        },
    };
}

/** Give the command palette the same visible settings pages in manifest order. */
export function useSettingsNavGroups() {
    const { t } = useTranslation();
    const links = useSettingsNavLinks();

    return navigation.groups
        .map((group) => ({
            label: t(`settingsNavigation.groups.${group.id}`, {
                defaultValue: group.label,
            }),
            items: group.items.flatMap((item) => {
                const link = links[item.id];

                return link
                    ? [
                          {
                              title: t(`settingsNavigation.items.${item.id}`, {
                                  defaultValue: item.label,
                              }),
                              href: link.href,
                          },
                      ]
                    : [];
            }),
        }))
        .filter((group) => group.items.length > 0);
}
