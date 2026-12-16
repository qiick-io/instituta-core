import { Form, Head, router } from '@inertiajs/react';
import { UserCancelledError } from '@laravel/passkeys';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { confirm, confirmOptions } from '@/routes/passkey';
import { request as requestPasswordReset } from '@/routes/password';
import { store } from '@/routes/password/confirm';
import AuthLayout from '@/layouts/auth-layout';

type Props = {
    canRecoverAccount?: boolean;
    canManagePasskeys?: boolean;
    hasPasskeys?: boolean;
};

/**
 * Confirm password before sensitive actions, with optional passkey confirmation.
 * Copied from excubia-app `pages/auth/confirm-password.tsx`.
 */
export default function ConfirmPassword({
    canRecoverAccount = false,
    canManagePasskeys = false,
    hasPasskeys = false,
}: Props) {
    const { t } = useTranslation();

    const layoutProps = {
        title: t('auth.confirmPassword.title'),
        description: t('auth.confirmPassword.description'),
    };

    const {
        verify,
        isLoading: verifyingPasskey,
        error: passkeyError,
        errorInstance: passkeyErrorInstance,
        isSupported: passkeysSupported,
    } = usePasskeyVerify({
        // ponytail: no autofill on confirm — package isLoading would block the CTA
        // until a hung ceremony resolves; upgrade path: Passkeys.autofill() separately.
        autofill: false,
        routes: {
            options: confirmOptions.url(),
            submit: confirm.url(),
        },
        onSuccess: (response) => {
            if (response.redirect) {
                router.visit(response.redirect);
            } else {
                router.visit('/');
            }
        },
    });

    const showPasskeyConfirm =
        canManagePasskeys && hasPasskeys && passkeysSupported;

    const passkeyErrorMessage =
        passkeyErrorInstance instanceof UserCancelledError
            ? t('auth.confirmPassword.passkeyCancelled')
            : passkeyError;

    return (
        <AuthLayout {...layoutProps}>
            <Head title={t('auth.confirmPassword.head')} />

            <Form {...store.form()} resetOnSuccess={['password']} noValidate>
                {({ processing, errors }) => (
                    <FieldGroup className="gap-6">
                        <Field
                            data-invalid={errors.password ? true : undefined}
                        >
                            <FieldLabel htmlFor="password">
                                {t('common.password')}
                            </FieldLabel>
                            <PasswordInput
                                id="password"
                                name="password"
                                placeholder={t('common.password')}
                                autoComplete="current-password"
                                autoFocus
                                aria-invalid={
                                    errors.password ? true : undefined
                                }
                                aria-describedby={
                                    errors.password
                                        ? 'password-error'
                                        : undefined
                                }
                            />
                            <FieldError id="password-error">
                                {errors.password}
                            </FieldError>
                        </Field>

                        <div className="flex items-center">
                            <Button
                                className="w-full"
                                disabled={processing}
                                data-test="confirm-password-button"
                            >
                                {processing && <Spinner />}
                                {t('auth.confirmPassword.submit')}
                            </Button>
                        </div>
                    </FieldGroup>
                )}
            </Form>

            {showPasskeyConfirm && (
                <div className="mt-6 flex flex-col gap-3">
                    <div className="relative py-1">
                        <div className="absolute inset-0 flex items-center">
                            <span className="w-full border-t" />
                        </div>
                        <div className="relative flex justify-center text-xs uppercase">
                            <span className="bg-background px-2 text-muted-foreground">
                                {t('auth.confirmPassword.orConfirmWithPasskey')}
                            </span>
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        className="w-full"
                        disabled={verifyingPasskey}
                        data-test="passkey-confirm-button"
                        aria-busy={verifyingPasskey}
                        onClick={() => void verify()}
                    >
                        {verifyingPasskey ? <Spinner /> : <KeyRound />}
                        {t('auth.confirmPassword.passkey')}
                    </Button>
                    <FieldError id="passkey-confirm-error">
                        {passkeyErrorMessage}
                    </FieldError>
                </div>
            )}

            {canRecoverAccount && (
                <Form
                    {...logout.form()}
                    onSuccess={() => router.visit(requestPasswordReset.url())}
                    className="mt-6 grid gap-2"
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
            )}
        </AuthLayout>
    );
}
