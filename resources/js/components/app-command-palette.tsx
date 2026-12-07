import { router, usePage } from '@inertiajs/react';
import {
    BookOpen,
    Building2,
    MoonStar,
    Plus,
    ShieldCheck,
    Sparkles,
    Sun,
    User,
    UsersRound,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import {
    CommandPalette,
    type CommandPaletteGroup,
} from '@/components/command-palette';
import { PermissionEnum } from '@/enums/permission-enum';
import { useAppearance } from '@/hooks/use-appearance';
import { useCan } from '@/hooks/use-can';
import { useMainNavItems } from '@/hooks/use-main-nav-items';
import { useReviewViews } from '@/hooks/use-review-views';
import { useSettingsNavGroups } from '@/hooks/use-settings-nav-groups';
import {
    clearCommandPaletteRecents,
    commandPaletteRecentStorageKey,
} from '@/lib/command-palette-recents';
import {
    navigationCommandPaletteItems,
    type CommandPaletteNavigationEntry,
} from '@/lib/command-palette-search';
import { toUrl } from '@/lib/utils';
import { search as searchRoute } from '@/routes';
import { index as assistantIndex } from '@/routes/ai';
import { index as explorerIndex } from '@/routes/explorer';
import { index as reviewIndex } from '@/routes/review';
import { edit as editProfile } from '@/routes/profile';

/** Server result groups (`GlobalSearchService`) and how the palette shows them. */
const SEARCH_GROUP_ICONS: Record<string, LucideIcon> = {
    items: BookOpen,
    clients: Building2,
    users: User,
    groups: UsersRound,
    roles: ShieldCheck,
};

type SearchAnswer = {
    groups: {
        type: string;
        items: {
            id: string;
            label: string;
            description: string | null;
            url: string;
        }[];
    }[];
};

/**
 * Instituta command palette (#130, #430; app-ui optional pattern `command-palette`, provider
 * contract). Pages are generated from the menus the user sees (the sidebar, the Review views and
 * every Settings entry by section), so a page added to a menu is in the palette too; an
 * appearance action; and the records of `GET /search` (brain items in the perimeter, clients,
 * users, groups, roles), which returns only what the user may open. Recent keeps page ids only,
 * per signed-in user.
 */
export function AppCommandPalette({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();
    const { can } = useCan();
    const { auth } = usePage().props;
    const canAddSource = auth.canAddSource;
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const mainNavItems = useMainNavItems();
    const reviewViews = useReviewViews();
    const settingsNavGroups = useSettingsNavGroups();
    const recentStorageKey = commandPaletteRecentStorageKey(
        auth.user?.public_id ?? 'guest',
    );

    // Another user signed in on this browser: drop every recent list but theirs.
    useEffect(() => {
        clearCommandPaletteRecents(recentStorageKey);
    }, [recentStorageKey]);

    const groups = useMemo<CommandPaletteGroup[]>(() => {
        const isDark = resolvedAppearance === 'dark';
        const reviewHref = reviewIndex.url();
        const settingsHref = toUrl(editProfile());
        // The sidebar's entries, with the Review views and the Settings sections as children.
        const navigationEntries: CommandPaletteNavigationEntry[] = [
            ...(can(PermissionEnum.CanUseAi)
                ? [
                      {
                          title: t('assistant.title'),
                          href: assistantIndex.url(),
                          icon: Sparkles,
                      },
                  ]
                : []),
            ...mainNavItems.map((navItem) => {
                const href = toUrl(navItem.href);

                return {
                    title: navItem.title,
                    href,
                    icon: navItem.icon ?? undefined,
                    items:
                        href === reviewHref
                            ? reviewViews.map((view) => ({
                                  title: view.label,
                                  href: view.href,
                              }))
                            : href === settingsHref
                              ? settingsNavGroups.map((group) => ({
                                    title: group.label,
                                    items: group.items.map((item) => ({
                                        title: item.title,
                                        href: toUrl(item.href),
                                    })),
                                }))
                              : undefined,
                };
            }),
        ];

        return [
            {
                id: 'pages',
                heading: t('commandPalette.groups.pages'),
                items: navigationCommandPaletteItems(navigationEntries),
            },
            {
                id: 'actions',
                heading: t('commandPalette.groups.actions'),
                items: [
                    ...(canAddSource
                        ? [
                              {
                                  id: 'action:add-source',
                                  label: t('brain.sources.addSource'),
                                  icon: Plus,
                                  onSelect: () =>
                                      router.get(
                                          explorerIndex.url({
                                              query: { new: 1 },
                                          }),
                                      ),
                              },
                          ]
                        : []),
                    {
                        id: 'action:appearance',
                        label: isDark
                            ? t('commandPalette.actions.lightMode')
                            : t('commandPalette.actions.darkMode'),
                        icon: isDark ? Sun : MoonStar,
                        onSelect: () =>
                            updateAppearance(isDark ? 'light' : 'dark'),
                    },
                ],
            },
        ];
    }, [
        t,
        can,
        canAddSource,
        mainNavItems,
        reviewViews,
        settingsNavGroups,
        resolvedAppearance,
        updateAppearance,
    ]);

    const search = useCallback(
        async (
            query: string,
            signal: AbortSignal,
        ): Promise<CommandPaletteGroup[]> => {
            const response = await fetch(
                searchRoute.url({ query: { query } }),
                {
                    signal,
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                },
            );

            if (!response.ok) {
                throw new Error(`Search failed: ${response.status}`);
            }

            const answer = (await response.json()) as SearchAnswer;

            return answer.groups.map((group) => ({
                id: group.type,
                heading: t(`commandPalette.groups.${group.type}`),
                items: group.items.map((item) => ({
                    id: item.id,
                    label: item.label,
                    description: item.description ?? undefined,
                    icon: SEARCH_GROUP_ICONS[group.type],
                    href: item.url,
                })),
            }));
        },
        [t],
    );

    return (
        <CommandPalette
            open={open}
            onOpenChange={onOpenChange}
            groups={groups}
            search={search}
            onNavigate={(href) => router.visit(href)}
            recentStorageKey={recentStorageKey}
        />
    );
}
