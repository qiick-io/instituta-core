import { csrfHeaders } from '@/lib/notifications-api';
import { identityFetch } from '@/lib/identity-confirmation';
import {
    beginRecoveredPasskey,
    completeRecoveredPasskey,
    recoveryOptions,
} from '@/routes/identity-confirmation';
import { registrationOptions, store } from '@/routes/passkey';

/** Runs the WebAuthn ceremony for the enrollment route selected by the page. */
export async function registerPasskey(
    name: string,
    mode: 'add' | 'replace' | 'restore' = 'add',
): Promise<Response> {
    const headers = { Accept: 'application/json', ...csrfHeaders() };
    const optionsUrl = {
        add: registrationOptions.url(),
        replace: recoveryOptions.url(),
        restore: beginRecoveredPasskey.url(),
    }[mode];
    const optionsResponse = await identityFetch(optionsUrl, {
        headers,
        cache: 'no-store',
    });

    if (!optionsResponse.ok) {
        throw new Error('registration-options');
    }

    const { options } = (await optionsResponse.json()) as {
        options: PublicKeyCredentialCreationOptionsJSON;
    };
    const credential = await navigator.credentials.create({
        publicKey: registrationOptionsForBrowser(options),
    });
    if (!(credential instanceof PublicKeyCredential)) {
        throw new DOMException('Passkey creation cancelled', 'AbortError');
    }
    const registration = await identityFetch(
        mode === 'restore' ? completeRecoveredPasskey.url() : store.url(),
        {
            method: 'POST',
            headers: { ...headers, 'Content-Type': 'application/json' },
            body: JSON.stringify({
                name,
                credential: registrationResponse(credential),
                replace_lost_passkey: mode === 'replace',
            }),
        },
    );

    if (!registration.ok) {
        throw new Error('registration');
    }

    return registration;
}

/** Older WebAuthn browsers accept the same binary fields without the JSON convenience methods. */
function registrationOptionsForBrowser(
    options: PublicKeyCredentialCreationOptionsJSON,
): PublicKeyCredentialCreationOptions {
    if (
        typeof PublicKeyCredential.parseCreationOptionsFromJSON === 'function'
    ) {
        return PublicKeyCredential.parseCreationOptionsFromJSON(options);
    }

    return {
        rp: options.rp,
        pubKeyCredParams: options.pubKeyCredParams,
        authenticatorSelection: options.authenticatorSelection,
        timeout: options.timeout,
        challenge: fromBase64Url(options.challenge),
        user: { ...options.user, id: fromBase64Url(options.user.id) },
        excludeCredentials: options.excludeCredentials?.map((credential) => ({
            type: 'public-key',
            id: fromBase64Url(credential.id),
        })),
    };
}

function registrationResponse(credential: PublicKeyCredential) {
    if (typeof credential.toJSON === 'function') {
        return credential.toJSON();
    }

    const response = credential.response as AuthenticatorAttestationResponse;
    return {
        id: credential.id,
        rawId: toBase64Url(credential.rawId),
        type: credential.type,
        clientExtensionResults: credential.getClientExtensionResults(),
        response: {
            clientDataJSON: toBase64Url(response.clientDataJSON),
            attestationObject: toBase64Url(response.attestationObject),
            transports: response.getTransports?.() ?? [],
        },
    };
}

function fromBase64Url(value: string): ArrayBuffer {
    return Uint8Array.from(
        atob(value.replaceAll('-', '+').replaceAll('_', '/')),
        (character) => character.charCodeAt(0),
    ).buffer;
}

function toBase64Url(value: ArrayBuffer): string {
    return btoa(String.fromCharCode(...new Uint8Array(value)))
        .replaceAll('+', '-')
        .replaceAll('/', '_')
        .replace(/=+$/, '');
}
