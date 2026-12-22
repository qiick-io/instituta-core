import { Link, usePage } from '@inertiajs/react';
import { FolderGit2, PanelRight, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { index as assistantIndex } from '@/routes/ai';
import { toggleAssistantPanel } from '@/components/ai/assistant-panel';
import AppLogo from '@/components/app-logo';
import { AppUserMenuContent } from '@/components/app-user-menu-content';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { NotificationsBell } from '@/components/notifications/notifications-bell';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuAction,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { Kbd } from '@/components/ui/kbd';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useCan } from '@/hooks/use-can';
import { useMainNavItems } from '@/hooks/use-main-nav-items';
import {
    heldBadgePermissionKey,
    heldNotificationsShare,
} from '@/lib/held-shared-badges';
import { notificationsSource } from '@/lib/notifications';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';

/**
 * Primary application sidebar: logo, Platform nav, footer links, user menu, version.
 * Users and Groups appear when the actor can show them (Access), as in externa-core.
 */
export function AppSidebar() {
    const { t } = useTranslation();
    const { can } = useCan();
    const { auth, appVersion, appBuild, notifications, instituta } =
        usePage().props;
    const heldNotifications = heldNotificationsShare(
        auth.user?.id ?? null,
        heldBadgePermissionKey(
            instituta.perimeter?.role ?? null,
            auth.permissions,
        ),
        notifications,
    );
    const unreadCount = heldNotifications?.unread_count ?? 0;
    const isSoundEnabled = heldNotifications?.sound_enabled ?? false;

    const mainNavItems = useMainNavItems();

    // Docs site is not public yet; keep the repository link only.
    const footerNavItems: NavItem[] = [
        {
            title: t('nav.repository'),
            href: 'https://github.com/qiick-io/instituta-core',
            icon: FolderGit2,
        },
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            {/*
              Real <nav> (not role=navigation on a div) so desktop chrome and the
              mobile Sheet both expose a labelled navigation landmark.
            */}
            <nav
                aria-label={t('a11y.mainNav')}
                className="flex h-full w-full flex-col"
            >
                <SidebarHeader>
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton size="lg" asChild>
                                <Link href={dashboard()} prefetch>
                                    <AppLogo />
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarHeader>

                <SidebarContent>
                    {can(PermissionEnum.CanUseAi) ? (
                        <SidebarGroup className="px-2 py-0">
                            <SidebarMenu>
                                <AssistantNavItem />
                            </SidebarMenu>
                        </SidebarGroup>
                    ) : null}
                    <NavMain items={mainNavItems} />
                </SidebarContent>

                <SidebarFooter>
                    <NavFooter items={footerNavItems} className="mt-auto" />
                    <NotificationsBell
                        source={notificationsSource}
                        unreadCount={unreadCount}
                        isSoundEnabled={isSoundEnabled}
                        timeZone={auth.user?.timezone}
                    />
                    <NavUser
                        user={auth.user}
                        connectionState="disabled"
                        version={appVersion || 'dev'}
                        build={
                            appBuild
                                ? {
                                      id: appBuild.id,
                                      url: appBuild.url ?? undefined,
                                  }
                                : undefined
                        }
                    >
                        {auth.user ? (
                            <AppUserMenuContent user={auth.user} />
                        ) : null}
                    </NavUser>
                </SidebarFooter>
            </nav>
        </Sidebar>
    );
}

/** Keyboard shortcut hint of the assistant side panel (handled in the panel). */
const ASSISTANT_PANEL_SHORTCUT =
    typeof navigator !== 'undefined' &&
    /Mac|iPhone|iPad|iPod/.test(navigator.userAgent)
        ? '⌘J'
        : 'Ctrl+J';

/**
 * The Assistant, pinned above the Platform group (app-ui `docs/shell.md`, copied from
 * externa-core `app-sidebar.tsx`): the item opens `/ai`; on other pages it shows the ⌘J hint,
 * which gives way on hover to an action that opens the side panel in place.
 */
function AssistantNavItem() {
    const { t } = useTranslation();
    const { isCurrentUrl } = useCurrentUrl();
    const isOnAssistantPage = isCurrentUrl(assistantIndex.url());

    return (
        <SidebarMenuItem>
            <SidebarMenuButton
                asChild
                isActive={isOnAssistantPage}
                tooltip={{ children: t('assistant.title') }}
                className="sidebar-ai-nav"
            >
                <Link href={assistantIndex.url()} prefetch>
                    <Sparkles />
                    <span>{t('assistant.title')}</span>
                    {!isOnAssistantPage ? (
                        <Kbd className="ml-auto transition-opacity group-focus-within/menu-item:opacity-0 group-hover/menu-item:opacity-0 group-data-[collapsible=icon]:hidden">
                            {ASSISTANT_PANEL_SHORTCUT}
                        </Kbd>
                    ) : null}
                </Link>
            </SidebarMenuButton>
            {!isOnAssistantPage ? (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <SidebarMenuAction
                            showOnHover
                            onClick={toggleAssistantPanel}
                            aria-label={t('assistant.openPanel')}
                        >
                            <PanelRight />
                        </SidebarMenuAction>
                    </TooltipTrigger>
                    <TooltipContent side="right">
                        {t('assistant.openPanel')} ({ASSISTANT_PANEL_SHORTCUT})
                    </TooltipContent>
                </Tooltip>
            ) : null}
        </SidebarMenuItem>
    );
}
