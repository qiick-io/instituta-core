import { createInertiaApp, router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { FlashToasts } from '@/components/flash-toasts';
import { IdentityConfirmation } from '@/components/identity-confirmation';
import { PhoneRegistrationCheck } from '@/components/phone-registration-check';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeAccessibilityPreferences } from '@/hooks/use-accessibility-preferences';
import { initializeTheme } from '@/hooks/use-appearance';
import { initializeTextPreferences } from '@/hooks/use-text-display-preferences';
import { initI18n } from '@/lib/i18n';
import { identityHttpClient } from '@/lib/identity-confirmation';
import { installNonInertiaErrorToast } from '@/lib/non-inertia-error';
import { installPrivateInertiaHistoryGuard } from '@/lib/private-inertia-history';
import { routeProgress } from '@/lib/route-progress';

const appName = import.meta.env.VITE_APP_NAME || 'Instituta';

/** Keeps confirmation in the same Inertia page context as the form that requests it. */
function IdentityLayout({ children }: { children: ReactNode }) {
    return (
        <>
            {children}
            <IdentityConfirmation />
            <PhoneRegistrationCheck />
        </>
    );
}

installPrivateInertiaHistoryGuard(() => router.clearHistory());
installNonInertiaErrorToast();

// Pages wrap themselves in AppLayout / AuthLayout / SettingsLayout, as in externa-core and
// excubia-app. A persistent layout fed through setLayoutProps re-rendered pages in a loop
// when they passed header actions, and wrapped the admin pages twice (#210).
void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    strictMode: true,
    withApp(app, { page }) {
        initI18n(
            typeof page.props.locale === 'string' ? page.props.locale : 'en',
        );

        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
                {/* Every layout, so a toast flashed before a redirect to sign-in still shows. */}
                <FlashToasts />
            </TooltipProvider>
        );
    },
    // Not a page layout: it only mounts the confirmation dialog and the phone check next to every page.
    layout: () => IdentityLayout,
    // Sensitive requests are challenged by the server and retried once the person confirms.
    http: identityHttpClient(),
    progress: routeProgress,
});

// This will set light / dark mode on load...
initializeTheme();
initializeTextPreferences();
initializeAccessibilityPreferences();
