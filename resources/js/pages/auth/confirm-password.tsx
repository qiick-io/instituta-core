import { Form, Head, Link, router } from '@inertiajs/react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { StepUpForm } from '@/components/step-up-dialog';
import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';
import { identityTransport } from '@/lib/identity-confirmation';
import { finish, recoverPasskey } from '@/routes/identity-confirmation';
import { dashboard, logout } from '@/routes';
import { request as requestPasswordReset } from '@/routes/password';

/** Renders the shared confirmation form for direct access to a protected page. */
export default function ConfirmIdentityPage({
    canRecoverAccount = false,
    context = 'recent',
}: {
    canRecoverAccount?: boolean;
    context?: string;
}) {
    const { t } = useTranslation();
    const transport = useMemo(() => identityTransport(context), [context]);

    return (
        <AuthLayout
            title={t('stepUp.title')}
            description={t('stepUp.continueDescription')}
        >
            <Head title={t('stepUp.title')} />
            <StepUpForm
                transport={transport}
                onCancel={() => router.visit(dashboard.url())}
                onConfirmed={({ proof }) =>
                    router.visit(finish.url(), {
                        headers: proof
                            ? { 'X-Identity-Confirmation': proof }
                            : {},
                    })
                }
            />
            <Link
                href={recoverPasskey.url()}
                className="block text-center text-sm underline"
            >
                {t('stepUp.recovery.title')}
            </Link>
            {canRecoverAccount ? (
                <Form
                    {...logout.form()}
                    aria-label={t('auth.confirmPassword.recoverAccount')}
                    onSuccess={() => router.visit(requestPasswordReset.url())}
                    className="grid gap-2"
                >
                    {({ processing }) => (
                        <>
                            <p className="text-sm text-muted-foreground">
                                {t('auth.confirmPassword.recoveryHelp')}
                            </p>
                            <Button
                                variant="outline"
                                type="submit"
                                disabled={processing}
                            >
                                {t('auth.confirmPassword.recoverAccount')}
                            </Button>
                        </>
                    )}
                </Form>
            ) : null}
        </AuthLayout>
    );
}
