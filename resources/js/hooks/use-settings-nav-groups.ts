import type { ElementType } from 'react';
import {
    AppWindow,
    Bot,
    Bug,
    Database,
    Gauge,
    Globe,
    History,
    Info,
    KeyRound,
    ListTodo,
    LockKeyhole,
    Palette,
    PanelLeft,
    Plug,
    Server,
    Shield,
    User,
    Users,
    Wrench,
} from 'lucide-react';
import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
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
import { edit as editPerformance } from '@/routes/instance/performance';
import { edit as editInstanceSecurity } from '@/routes/instance/security';
import { edit as editSidebar } from '@/routes/instance/sidebar';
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

    return {
        profile: link(editProfile.url(), User),
        security: link(editSecurity.url(), Shield),
        sessions: link(sessions.url(), History),
        'connected-apps': link(connectedApps.index.url(), AppWindow),
        'api-keys': link(apiKeysIndex.url(), KeyRound),
        ...(auth.canManageSettings && {
            general: link(editInstance.url(), Info),
            localization: link(editLocalization.url(), Globe),
            'authentication-security': link(
                editInstanceSecurity.url(),
                LockKeyhole,
            ),
            appearance: link(editAppearance.url(), Palette),
            sidebar: link(editSidebar.url(), PanelLeft),
            performance: link(editPerformance.url(), Gauge),
            integrations: link(editIntegrations.url(), Plug),
            jobs: link(jobsIndex.url(), ListTodo),
            system: link(systemIndex.url(), Server),
            'ai-models': link(editAiModels.url(), Bot),
            'ai-tools': link(editAiTools.url(), Wrench),
        }),
        roles: can(PermissionEnum.CanShowRoles)
            ? link(roles.index.url(), Users)
            : undefined,
        permissions: can(PermissionEnum.CanShowPermissions)
            ? link(permissions.index.url(), Shield)
            : undefined,
        repositories: link(repositoriesIndex.url(), Database),
        'report-a-bug': {
            href:
                instanceSettings?.reportBugUrl?.trim() ||
                DEFAULT_REPORT_BUG_URL,
            icon: Bug,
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
