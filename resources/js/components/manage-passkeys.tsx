import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import { ManagePasskeys as ManagePasskeysSection } from '@/components/auth/manage-passkeys';
import type { ManagePasskeysItem } from '@/components/auth/manage-passkeys';
import { canUsePasskey } from '@/components/step-up-dialog-support';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import { firstInertiaError } from '@/lib/first-inertia-error';
import { registerPasskey } from '@/lib/register-passkey';
import { toast } from '@/lib/toast';
import { recoverPasskey } from '@/routes/identity-confirmation';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
    twoFactorEnabled?: boolean;
};

/**
 * Wires Fortify passkey registration and deletion into the shared
 * `@qiick/manage-passkeys` section. WebAuthn options stay with Fortify.
 */
export default function ManagePasskeys({
    canManagePasskeys = false,
    passkeys = [],
    twoFactorEnabled = false,
}: Props) {
    const { t } = useTranslation();
    const { recoveryCodesList, fetchRecoveryCodes, errors } =
        useTwoFactorAuth();
    const [deletingPasskeyId, setDeletingPasskeyId] = useState<number | null>(
        null,
    );

    const [registeringPasskey, setRegisteringPasskey] = useState(false);
    const [registerErrorMessage, setRegisterErrorMessage] = useState<
        string | null
    >(null);
    const passkeysSupported = canUsePasskey();

    /** Registration is challenged by the server, so it runs through the shared confirmation. */
    async function addPasskey(name: string) {
        setRegisteringPasskey(true);
        setRegisterErrorMessage(null);
        try {
            await registerPasskey(name);
            router.reload({ only: ['passkeys'] });
        } catch (error) {
            if (
                !(
                    error instanceof DOMException && error.name === 'AbortError'
                ) &&
                !(error instanceof Error && error.name === 'NotAllowedError')
            ) {
                setRegisterErrorMessage(t('stepUp.invalid'));
            }
        } finally {
            setRegisteringPasskey(false);
        }
    }

    if (!canManagePasskeys) {
        return null;
    }

    const unsupportedReason =
        typeof window !== 'undefined' && !window.isSecureContext
            ? 'https'
            : 'browser';

    return (
        <>
            <ManagePasskeysSection
                passkeys={passkeys.map((passkey): ManagePasskeysItem => ({
                    id: passkey.id,
                    name: passkey.name,
                    createdAtDiff: passkey.created_at_diff,
                    lastUsedAtDiff: passkey.last_used_at_diff,
                    authenticator: passkey.authenticator,
                }))}
                isSupported={passkeysSupported}
                isRegistering={registeringPasskey}
                registerErrorMessage={registerErrorMessage}
                deletingPasskeyId={deletingPasskeyId}
                unsupportedReason={unsupportedReason}
                onRegister={(name) => {
                    void addPasskey(name);
                }}
                onDelete={(passkeyId) => {
                    setDeletingPasskeyId(passkeyId);
                    router.delete(destroy.url(passkeyId), {
                        preserveScroll: true,
                        // The server refuses to remove the only way an account can sign in.
                        onError: (errors) => {
                            toast.error(
                                firstInertiaError(
                                    errors,
                                    t('settings.security.passkeyRemoveFailed'),
                                ),
                            );
                        },
                        onFinish: () => {
                            setDeletingPasskeyId(null);
                        },
                    });
                }}
            />
            {passkeys.length > 0 ? (
                <Link href={recoverPasskey.url()} className="text-sm underline">
                    {t('stepUp.replacePasskey')}
                </Link>
            ) : null}
            {passkeys.length > 0 && !twoFactorEnabled ? (
                <TwoFactorRecoveryCodes
                    recoveryCodesList={recoveryCodesList}
                    fetchRecoveryCodes={fetchRecoveryCodes}
                    errors={errors}
                />
            ) : null}
        </>
    );
}
