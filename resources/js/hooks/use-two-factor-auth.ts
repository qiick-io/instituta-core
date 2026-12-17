import { useHttp } from '@inertiajs/react';
import { useCallback, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { identityFetch } from '@/lib/identity-confirmation';
import { qrCode, recoveryCodes, secretKey } from '@/routes/two-factor';

type SetupLoadResult = 'loaded' | 'failed' | 'cancelled' | 'restart';

export type UseTwoFactorAuthReturn = {
    qrCodeSvg: string | null;
    manualSetupKey: string | null;
    recoveryCodesList: string[];
    errors: string[];
    clearErrors: () => void;
    clearSetupData: () => void;
    clearTwoFactorAuthData: () => void;
    fetchSetupData: () => Promise<SetupLoadResult>;
    fetchRecoveryCodes: () => Promise<void>;
};

export const OTP_MAX_LENGTH = 6;

const PASSWORD_CONFIRMATION_REQUIRED = 423;
const SETUP_KEY_NOT_FOUND = 404;

/** Preserves Fortify's status so the caller can re-enter its Enable flow. */
class SetupResponseError extends Error {
    constructor(readonly status: number) {
        super(`Setup request failed with status ${status}`);
    }
}

/**
 * Same-origin JSON GET for 2FA setup payloads. Uses `fetch` (not Inertia
 * `useHttp`) so the secret/QR never linger in the shared HTTP form response
 * and so close can abort without racing another submit on that hook.
 */
async function getSetupJson<ResponseBody>(
    url: string,
    signal: AbortSignal,
): Promise<ResponseBody> {
    const response = await identityFetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            // Keep these reads out of Laravel's previous-page tracking.
            'X-Requested-With': 'XMLHttpRequest',
        },
        signal,
    });

    if (!response.ok) {
        throw new SetupResponseError(response.status);
    }

    return (await response.json()) as ResponseBody;
}

export const useTwoFactorAuth = (): UseTwoFactorAuthReturn => {
    const { submit } = useHttp();
    const { t } = useTranslation();

    const [qrCodeSvg, setQrCodeSvg] = useState<string | null>(null);
    const [manualSetupKey, setManualSetupKey] = useState<string | null>(null);
    const [recoveryCodesList, setRecoveryCodesList] = useState<string[]>([]);
    const [errors, setErrors] = useState<string[]>([]);

    const setupRequestIdRef = useRef(0);
    const setupAbortRef = useRef<AbortController | null>(null);
    const isSetupFetchInFlightRef = useRef(false);

    const clearErrors = useCallback((): void => {
        setErrors([]);
    }, []);

    const clearSetupData = useCallback((): void => {
        setupRequestIdRef.current += 1;
        setupAbortRef.current?.abort();
        setupAbortRef.current = null;
        isSetupFetchInFlightRef.current = false;
        setManualSetupKey(null);
        setQrCodeSvg(null);
        setErrors([]);
    }, []);

    const clearTwoFactorAuthData = useCallback((): void => {
        clearSetupData();
        setRecoveryCodesList([]);
    }, [clearSetupData]);

    const fetchRecoveryCodes = useCallback(async (): Promise<void> => {
        try {
            setErrors([]);
            const codes = (await submit(recoveryCodes())) as string[];
            setRecoveryCodesList(codes);
        } catch {
            setErrors((prev) => [...prev, 'Failed to fetch recovery codes']);
            setRecoveryCodesList([]);
        }
    }, [submit]);

    /**
     * Loads a complete QR and key pair before exposing either value.
     * A cleared enrollment or expired password confirmation needs an Enable visit.
     */
    const fetchSetupData = useCallback(async (): Promise<SetupLoadResult> => {
        if (isSetupFetchInFlightRef.current) {
            return 'cancelled';
        }

        isSetupFetchInFlightRef.current = true;
        const requestId = setupRequestIdRef.current + 1;
        setupRequestIdRef.current = requestId;
        setupAbortRef.current?.abort();
        const controller = new AbortController();
        setupAbortRef.current = controller;
        setErrors([]);

        try {
            const loadErrors: string[] = [];
            let svg: string | null = null;
            let key: string | null = null;

            try {
                const qrPayload = await getSetupJson<
                    { svg?: string; url?: string } | unknown[]
                >(qrCode.url(), controller.signal);

                if (
                    qrPayload !== null &&
                    !Array.isArray(qrPayload) &&
                    typeof qrPayload.svg === 'string' &&
                    qrPayload.svg !== ''
                ) {
                    svg = qrPayload.svg;
                } else {
                    loadErrors.push(t('settings.security.setupQrFetchFailed'));
                }
            } catch (error) {
                if (
                    controller.signal.aborted ||
                    (error instanceof SetupResponseError &&
                        error.status === PASSWORD_CONFIRMATION_REQUIRED)
                ) {
                    throw error;
                }

                loadErrors.push(t('settings.security.setupQrFetchFailed'));
            }

            try {
                const keyPayload = await getSetupJson<{ secretKey?: string }>(
                    secretKey.url(),
                    controller.signal,
                );

                if (
                    typeof keyPayload.secretKey === 'string' &&
                    keyPayload.secretKey !== ''
                ) {
                    key = keyPayload.secretKey;
                } else {
                    loadErrors.push(t('settings.security.setupKeyFetchFailed'));
                }
            } catch (error) {
                if (
                    controller.signal.aborted ||
                    (error instanceof SetupResponseError &&
                        (error.status === PASSWORD_CONFIRMATION_REQUIRED ||
                            error.status === SETUP_KEY_NOT_FOUND))
                ) {
                    throw error;
                }

                loadErrors.push(t('settings.security.setupKeyFetchFailed'));
            }

            if (
                requestId !== setupRequestIdRef.current ||
                controller.signal.aborted
            ) {
                return 'cancelled';
            }

            if (svg !== null && key !== null) {
                setQrCodeSvg(svg);
                setManualSetupKey(key);
                setErrors([]);

                return 'loaded';
            }

            setQrCodeSvg(null);
            setManualSetupKey(null);
            setErrors(loadErrors);

            return 'failed';
        } catch (error) {
            if (
                requestId !== setupRequestIdRef.current ||
                controller.signal.aborted
            ) {
                return 'cancelled';
            }

            setQrCodeSvg(null);
            setManualSetupKey(null);
            setErrors([t('settings.security.setupDataFetchFailed')]);

            return error instanceof SetupResponseError ? 'restart' : 'failed';
        } finally {
            if (requestId === setupRequestIdRef.current) {
                isSetupFetchInFlightRef.current = false;

                if (setupAbortRef.current === controller) {
                    setupAbortRef.current = null;
                }
            }
        }
    }, [t]);

    return {
        qrCodeSvg,
        manualSetupKey,
        recoveryCodesList,
        errors,
        clearErrors,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        fetchRecoveryCodes,
    };
};
