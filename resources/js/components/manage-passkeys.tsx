import { router } from '@inertiajs/react';
import { UserCancelledError } from '@laravel/passkeys';
import { usePasskeyRegister } from '@laravel/passkeys/react';
import { useState } from 'react';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import { ManagePasskeys as ManagePasskeysSection } from '@/components/auth/manage-passkeys';
import type { ManagePasskeysItem } from '@/components/auth/manage-passkeys';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

/**
 * Wires Fortify passkey registration and deletion into the shared
 * `@qiick/manage-passkeys` section. WebAuthn options stay with Fortify.
 */
export default function ManagePasskeys({
    canManagePasskeys = false,
    passkeys = [],
}: Props) {
    const [deletingPasskeyId, setDeletingPasskeyId] = useState<number | null>(
        null,
    );

    const {
        register: registerPasskey,
        isLoading: registeringPasskey,
        error: registerPasskeyError,
        errorInstance: registerPasskeyErrorInstance,
        isSupported: passkeysSupported,
    } = usePasskeyRegister({
        onSuccess: () => {
            router.reload({ only: ['passkeys'] });
        },
    });

    const registerErrorMessage =
        registerPasskeyErrorInstance instanceof UserCancelledError
            ? null
            : registerPasskeyError;

    if (!canManagePasskeys) {
        return null;
    }

    const unsupportedReason =
        typeof window !== 'undefined' && !window.isSecureContext
            ? 'https'
            : 'browser';

    return (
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
                void registerPasskey(name);
            }}
            onDelete={(passkeyId) => {
                setDeletingPasskeyId(passkeyId);
                router.delete(destroy.url(passkeyId), {
                    preserveScroll: true,
                    onFinish: () => {
                        setDeletingPasskeyId(null);
                    },
                });
            }}
        />
    );
}
