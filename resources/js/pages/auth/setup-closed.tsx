import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { SetupClosed as SetupClosedContent } from '@/components/auth/setup-closed';
import AuthLayout from '@/layouts/auth-layout';
import { dashboard, login } from '@/routes';

/** Directs visitors to the app once the first-owner wizard has closed. */
export default function SetupClosed() {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const title = t('auth.setup.closedTitle');
    const isSignedIn = auth.user !== null;

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <SetupClosedContent
                signInHref={isSignedIn ? dashboard.url() : login.url()}
            />
        </AuthLayout>
    );
}
