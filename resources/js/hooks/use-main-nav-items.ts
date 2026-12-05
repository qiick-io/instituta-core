import { usePage } from '@inertiajs/react';
import {
    Building2,
    FolderTree,
    GitFork,
    Inbox,
    LayoutGrid,
    ScrollText,
    Settings,
    Users,
    UsersRound,
} from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { dashboard, graph } from '@/routes';
import { index as activityIndex } from '@/routes/activity';
import { index as clientsIndex } from '@/routes/clients';
import { index as explorerIndex } from '@/routes/explorer';
import groups from '@/routes/groups';
import { edit as editProfile } from '@/routes/profile';
import { index as reviewIndex } from '@/routes/review';
import users from '@/routes/users';
import type { NavItem } from '@/types';

/**
 * The Platform group of the sidebar the current user sees. The sidebar renders it and the
 * command palette lists it as pages (app-ui optional pattern `command-palette`, provider
 * contract), so a page added here appears in both. Users and Groups appear when the actor can
 * show them (Access), as in externa-core.
 */
export function useMainNavItems(): NavItem[] {
    const { t } = useTranslation();
    const { can } = useCan();
    const { review } = usePage().props;

    const mainNavItems: NavItem[] = [
        {
            title: t('brain.nav.dashboard'),
            href: dashboard(),
            icon: LayoutGrid,
        },
        {
            title: t('brain.nav.explorer'),
            href: explorerIndex.url(),
            icon: FolderTree,
        },
        {
            title: t('brain.nav.graph'),
            href: graph.url(),
            icon: GitFork,
        },
        {
            title: t('review.title'),
            href: reviewIndex.url(),
            icon: Inbox,
            badgeCount:
                (review?.open_proposals ?? 0) + (review?.open_gaps ?? 0),
        },
        {
            title: t('brain.nav.clients'),
            href: clientsIndex.url(),
            icon: Building2,
        },
        {
            title: t('brain.nav.activity'),
            href: activityIndex.url(),
            icon: ScrollText,
        },
        ...(can(PermissionEnum.CanShowUsers)
            ? [
                  {
                      title: t('nav.users'),
                      href: users.index.url(),
                      icon: Users,
                  },
              ]
            : []),
        ...(can(PermissionEnum.CanShowGroups)
            ? [
                  {
                      title: t('nav.groups'),
                      href: groups.index.url(),
                      icon: UsersRound,
                  },
              ]
            : []),
        // Last of the Platform group, as in the app-ui shell (#319); every settings page keeps it active.
        {
            title: t('nav.settings'),
            href: editProfile(),
            icon: Settings,
            activePrefix: '/settings',
        },
    ];

    return mainNavItems;
}
