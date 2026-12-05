import { Head, Link, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { SetupClosed as RegistrySetupClosed } from '@/components/auth/setup-closed';
import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';
import { dashboard, login } from '@/routes';

/**
 * Directs visitors once the first-owner wizard has closed.
 * Guests use `@qiick/setup-closed`; a signed-in visitor goes to the dashboard.
 */
export default function SetupClosed() {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const isSignedIn = auth.user !== null;
    const title = isSignedIn
        ? t('auth.setup.closedTitle')
        : t('setupClosed.title');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            {isSignedIn ? (
                <div className="space-y-4 text-center">
                    <h1 className="text-xl font-semibold">{title}</h1>
                    <Button asChild>
                        <Link href={dashboard()}>
                            {t('auth.setup.goToDashboard')}
                        </Link>
                    </Button>
                </div>
            ) : (
                <RegistrySetupClosed signInHref={login.url()} />
            )}
        </AuthLayout>
    );
}
