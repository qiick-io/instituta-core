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
import {
    heldBadgePermissionKey,
    heldReviewShare,
} from '@/lib/held-shared-badges';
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
 * show them (Access), as in externa-core. Module order and visibility come from
 * Instance → Sidebar (`instanceSettings.sidebarModules`).
 */
export function useMainNavItems(): NavItem[] {
    const { t } = useTranslation();
    const { can } = useCan();
    const { auth, review, instituta, instanceSettings } = usePage().props;
    const sidebarModules = instanceSettings.sidebarModules;
    const perimeter = instituta.perimeter;
    const heldReview = heldReviewShare(
        auth.user?.id ?? null,
        perimeter ? `${perimeter.scope_type}:${perimeter.scope_id}` : null,
        heldBadgePermissionKey(perimeter?.role ?? null, auth.permissions),
        review,
    );
    const reviewCounts = review ?? heldReview;
    const isReviewBadgePending =
        review === undefined && heldReview === undefined;

    const isModuleEnabled = (id: string): boolean => {
        if (!sidebarModules || sidebarModules.length === 0) {
            return true;
        }

        const module = sidebarModules.find((entry) => entry.id === id);

        return module === undefined ? true : module.enabled || module.locked;
    };

    const orderedIds =
        sidebarModules && sidebarModules.length > 0
            ? sidebarModules.map((module) => module.id)
            : [
                  'dashboard',
                  'explorer',
                  'graph',
                  'review',
                  'clients',
                  'activity',
                  'users',
                  'groups',
                  'settings',
              ];

    const byId: Record<string, NavItem | null> = {
        dashboard: {
            title: t('brain.nav.dashboard'),
            href: dashboard(),
            icon: LayoutGrid,
        },
        explorer: {
            title: t('brain.nav.explorer'),
            href: explorerIndex.url(),
            icon: FolderTree,
        },
        graph: {
            title: t('brain.nav.graph'),
            href: graph.url(),
            icon: GitFork,
        },
        review: {
            title: t('review.title'),
            href: reviewIndex.url(),
            icon: Inbox,
            badgeCount: reviewCounts
                ? reviewCounts.open_proposals + reviewCounts.open_gaps
                : 0,
            isBadgeCountPending: isReviewBadgePending,
        },
        clients: {
            title: t('brain.nav.clients'),
            href: clientsIndex.url(),
            icon: Building2,
        },
        activity: {
            title: t('brain.nav.activity'),
            href: activityIndex.url(),
            icon: ScrollText,
        },
        users: can(PermissionEnum.CanShowUsers)
            ? {
                  title: t('nav.users'),
                  href: users.index.url(),
                  icon: Users,
              }
            : null,
        groups: can(PermissionEnum.CanShowGroups)
            ? {
                  title: t('nav.groups'),
                  href: groups.index.url(),
                  icon: UsersRound,
              }
            : null,
        settings: {
            title: t('nav.settings'),
            href: editProfile(),
            icon: Settings,
            activePrefix: '/settings',
        },
    };

    const mainNavItems: NavItem[] = [];

    for (const id of orderedIds) {
        if (!isModuleEnabled(id)) {
            continue;
        }

        const item = byId[id];

        if (item) {
            mainNavItems.push(item);
        }
    }

    return mainNavItems;
}
