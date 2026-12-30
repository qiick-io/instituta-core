import { Link } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    SettingsNavigation,
    settingsNavigationIcons,
} from '@/components/settings-navigation';
import { Separator } from '@/components/ui/separator';
import { useScrollRegion } from '@/hooks/use-scroll-region';
import { useSettingsNavLinks } from '@/hooks/use-settings-nav-groups';
import { cn } from '@/lib/utils';
import navigation from './settings-navigation.json';

type SettingsLayoutProps = PropsWithChildren<{
    /** Wider content pane for tables and matrices. */
    wide?: boolean;
}>;

/** Render the fleet settings menu and keep the active form reachable on narrow screens. */
export default function SettingsLayout({
    children,
    wide = false,
}: SettingsLayoutProps) {
    const { t } = useTranslation();
    const mobileScrollRef = useScrollRegion<HTMLDivElement>();
    const desktopScrollRef = useScrollRegion<HTMLDivElement>();
    const resolvedLinks = useSettingsNavLinks();
    const links = { ...resolvedLinks };

    // The shared settings composition takes fleet glyphs from this map so
    // every product renders the same Lucide icons. Product-only pages keep
    // the icons the hook already assigned.
    for (const itemId of Object.keys(settingsNavigationIcons) as Array<
        keyof typeof settingsNavigationIcons
    >) {
        const link = links[itemId];

        if (link) {
            links[itemId] = {
                ...link,
                icon: settingsNavigationIcons[itemId],
            };
        }
    }

    return (
        <div
            ref={mobileScrollRef}
            className="flex min-h-0 flex-1 flex-col overflow-x-hidden overflow-y-auto px-4 py-6 outline-none focus-visible:ring-2 focus-visible:ring-ring lg:overflow-hidden"
        >
            <Heading
                title={t('settingsNavigation.title')}
                description={t('settings.layout.description')}
            />

            <div className="flex flex-col lg:min-h-0 lg:flex-1 lg:flex-row lg:space-x-12">
                <aside className="w-full max-w-xl shrink-0 lg:w-48">
                    <SettingsNavigation
                        navigation={navigation}
                        links={links}
                        linkComponent={Link}
                    />
                </aside>

                <Separator className="my-6 shrink-0 lg:hidden" />

                <div
                    ref={desktopScrollRef}
                    data-test="settings-content"
                    className={cn(
                        'min-w-0 outline-none focus-visible:ring-2 focus-visible:ring-ring lg:min-h-0 lg:flex-1 lg:overflow-x-hidden lg:overflow-y-auto',
                        wide ? 'md:max-w-4xl' : 'md:max-w-2xl',
                    )}
                >
                    <section
                        className={cn(
                            'min-w-0 space-y-12 pb-6',
                            wide ? 'max-w-4xl' : 'max-w-xl',
                        )}
                    >
                        {children}
                    </section>
                </div>
            </div>
        </div>
    );
}
