import { router, usePage } from '@inertiajs/react';
import type { NavUserData } from '@/components/user-info';
import { UserMenuContent } from '@/components/user-menu-content';
import { useAccessibilityPreferences } from '@/hooks/use-accessibility-preferences';
import { useAppearance } from '@/hooks/use-appearance';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { clearCommandPaletteRecents } from '@/lib/command-palette-recents';
import i18n from '@/lib/i18n';
import { clearGraph } from '@/lib/graph-session-store';
import { logout } from '@/routes';
import { update as updateLocale } from '@/routes/locale';
import { edit as editProfile } from '@/routes/profile';

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/instituta-core/issues/new';

/**
 * Wires the registry user-menu body to Instituta's locale, appearance and
 * accessibility hooks, plus the instance Report a Bug URL.
 */
export function AppUserMenuContent({ user }: { user: NavUserData }) {
    const cleanup = useMobileNavigation();
    const { locale, availableLocales, instanceSettings } = usePage().props;
    const { appearance, updateAppearance } = useAppearance();
    const {
        highContrastEnabled,
        reduceMotionEnabled,
        toggleHighContrast,
        toggleReduceMotion,
    } = useAccessibilityPreferences();

    const changeLocale = (next: string): void => {
        if (next === locale) {
            return;
        }

        router.patch(
            updateLocale.url(),
            { locale: next },
            {
                preserveScroll: true,
                onSuccess: () => {
                    void i18n.changeLanguage(next).then(() => {
                        document.documentElement.lang = next.replace('_', '-');
                    });
                },
            },
        );
    };

    const reportBugHref =
        instanceSettings?.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL;

    return (
        <UserMenuContent
            user={user}
            settingsHref={editProfile()}
            logoutHref={logout()}
            reportBugHref={reportBugHref}
            onNavigate={cleanup}
            onLogout={() => {
                clearCommandPaletteRecents();
                clearGraph();
            }}
            locale={{
                current: locale,
                options: availableLocales,
                onChange: changeLocale,
            }}
            appearance={{
                value: appearance,
                onChange: updateAppearance,
            }}
            accessibility={{
                highContrast: highContrastEnabled,
                reduceMotion: reduceMotionEnabled,
                onToggleHighContrast: toggleHighContrast,
                onToggleReduceMotion: toggleReduceMotion,
            }}
        />
    );
}
