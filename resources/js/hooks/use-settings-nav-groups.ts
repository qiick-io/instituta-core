import { useTranslation } from 'react-i18next';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { index as apiKeysIndex } from '@/routes/api-keys';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editInstance } from '@/routes/instance';
import { edit as editLocalization } from '@/routes/instance/localization';
import { edit as editInstanceSecurity } from '@/routes/instance/security';
import connectedApps from '@/routes/mcp-oauth/connected-apps';
import permissions from '@/routes/permissions';
import { edit } from '@/routes/profile';
import { index as repositoriesIndex } from '@/routes/repositories';
import roles from '@/routes/roles';
import { edit as editSecurity } from '@/routes/security';
import { index as sessions } from '@/routes/sessions';
import type { NavItem } from '@/types';

export type SettingsNavGroup = {
    /** Already translated. */
    label: string;
    items: NavItem[];
};

/**
 * The Settings navigation the current user may open, by section (Account, Instance, Brain,
 * Access), empty sections left out. The settings layout renders it and the command palette lists
 * every entry as a page (app-ui optional pattern `command-palette`, provider contract), so a
 * settings page added here appears in both.
 */
export function useSettingsNavGroups(): SettingsNavGroup[] {
    const { t } = useTranslation();
    const { can } = useCan();

    const accountNavItems: NavItem[] = [
        {
            title: t('settings.layout.profile'),
            href: edit(),
            icon: null,
        },
        {
            title: t('settings.layout.security'),
            href: editSecurity(),
            icon: null,
        },
        {
            title: t('settings.layout.sessions'),
            href: sessions(),
            icon: null,
        },
        {
            title: t('settings.layout.appearance'),
            href: editAppearance(),
            icon: null,
        },
        {
            title: t('settings.connectedApps.title'),
            href: connectedApps.index(),
            icon: null,
        },
    ];

    const instanceNavItems: NavItem[] = can(PermissionEnum.CanManageSettings)
        ? [
              {
                  title: t('settings.layout.general'),
                  href: editInstance(),
                  icon: null,
              },
              {
                  title: t('settings.layout.localization'),
                  href: editLocalization(),
                  icon: null,
              },
              {
                  title: t('settings.layout.authSecurity'),
                  href: editInstanceSecurity(),
                  icon: null,
              },
          ]
        : [];

    // The brain's own settings (#252): what it reads from, and the keys agents use.
    const brainNavItems: NavItem[] = [
        {
            title: t('settings.layout.repositories'),
            href: repositoriesIndex(),
            icon: null,
        },
        {
            title: t('settings.layout.apiKeys'),
            href: apiKeysIndex(),
            icon: null,
        },
    ];

    const accessNavItems: NavItem[] = [
        ...(can(PermissionEnum.CanShowRoles)
            ? [
                  {
                      title: t('settings.layout.roles'),
                      href: roles.index.url(),
                      icon: null,
                  },
              ]
            : []),
        ...(can(PermissionEnum.CanShowPermissions)
            ? [
                  {
                      title: t('settings.layout.permissions'),
                      href: permissions.index.url(),
                      icon: null,
                  },
              ]
            : []),
    ];

    return [
        { label: t('settings.layout.sectionAccount'), items: accountNavItems },
        {
            label: t('settings.layout.sectionInstance'),
            items: instanceNavItems,
        },
        { label: t('settings.layout.sectionBrain'), items: brainNavItems },
        { label: t('settings.layout.sectionAccess'), items: accessNavItems },
    ].filter((group) => group.items.length > 0);
}
