import { Head, Link, router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import PasskeyRegistration from '@/components/passkey-register';
import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';

/**
 * Passkey enrollment for a new invitee before the invitation is consumed.
 */
export default function InvitationPasskey({
    email,
    completeHref,
    backHref,
}: {
    email: string;
    completeHref: string;
    backHref: string;
}) {
    const { t } = useTranslation();
    const title = t('invitationPasskey.title');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <div className="space-y-4">
                <p className="text-center text-muted-foreground">
                    {t('invitationPasskey.description', { email })}
                </p>
                <PasskeyRegistration
                    onSuccess={() => {
                        router.post(completeHref);
                    }}
                />
                <Button asChild variant="outline" className="w-full">
                    <Link href={backHref}>{t('invitationPasskey.back')}</Link>
                </Button>
            </div>
        </AuthLayout>
    );
}
