import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FormFooterActions } from '@/components/form-footer-actions';
import { canUsePasskey } from '@/components/step-up-dialog-support';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import AuthLayout from '@/layouts/auth-layout';
import { csrfHeaders } from '@/lib/identity-confirmation';
import { registerPasskey } from '@/lib/register-passkey';
import { dashboard } from '@/routes';
import {
    beginRecoveredTotp,
    completeRecoveredTotp,
} from '@/routes/identity-confirmation';
import { edit } from '@/routes/security';

type Props = {
    canRestoreTotp: boolean;
    canRestorePasskey: boolean;
    canReplacePasskey: boolean;
    canOpenSecurity: boolean;
};

async function submitRecovery<ResponseData>(url: string, data: object) {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...csrfHeaders(),
        },
        body: JSON.stringify(data),
    });

    if (!response.ok) {
        throw new Error('factor-recovery');
    }

    return (await response.json()) as ResponseData;
}

/** Recovery material stays in component state and leaves with this page. */
export default function RecoverPasskey({
    canRestoreTotp,
    canRestorePasskey,
    canReplacePasskey,
    canOpenSecurity,
}: Props) {
    const { t } = useTranslation();
    const [name, setName] = useState('');
    const [code, setCode] = useState('');
    const [setupKey, setSetupKey] = useState('');
    const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
    const [isBusy, setIsBusy] = useState(false);
    const [hasError, setHasError] = useState(false);
    const setupInput = useRef<HTMLInputElement>(null);
    const continueLink = useRef<HTMLAnchorElement>(null);
    const showsPasskey =
        (canRestorePasskey || canReplacePasskey) && canUsePasskey();
    const passkeyActionLabel = t(
        canRestorePasskey ? 'managePasskeys.add' : 'stepUp.replacePasskey',
    );
    const title = t('stepUp.recovery.title');
    const description =
        recoveryCodes.length > 0
            ? t('stepUp.recovery.restored')
            : canReplacePasskey && showsPasskey
              ? t('stepUp.replacePasskeyDescription')
              : t(
                    canRestoreTotp || showsPasskey
                        ? 'stepUp.recovery.restore'
                        : canOpenSecurity
                          ? 'stepUp.recovery.localSetup'
                          : 'stepUp.recovery.operatorHelp',
                );

    useEffect(() => {
        if (recoveryCodes.length) {
            continueLink.current?.focus();
        } else if (setupKey) {
            setupInput.current?.focus();
        }
    }, [recoveryCodes, setupKey]);

    async function runRecovery(operation: () => Promise<void>) {
        setIsBusy(true);
        setHasError(false);
        try {
            await operation();
        } catch (error) {
            setHasError(
                !(error instanceof DOMException && error.name === 'AbortError'),
            );
        } finally {
            setIsBusy(false);
        }
    }

    function submitPasskey() {
        void runRecovery(async () => {
            const response = await registerPasskey(
                name,
                canRestorePasskey ? 'restore' : 'replace',
            );
            if (canRestorePasskey) {
                const result = (await response.json()) as {
                    recovery_codes: string[];
                };
                setRecoveryCodes(result.recovery_codes);
            } else {
                router.visit(edit.url());
            }
        });
    }

    function startTotp() {
        void runRecovery(async () => {
            const result = await submitRecovery<{ secret_key: string }>(
                beginRecoveredTotp.url(),
                {},
            );
            setSetupKey(result.secret_key);
        });
    }

    function restoreTotp() {
        void runRecovery(async () => {
            const result = await submitRecovery<{ recovery_codes: string[] }>(
                completeRecoveredTotp.url(),
                { code },
            );
            setCode('');
            setSetupKey('');
            setRecoveryCodes(result.recovery_codes);
        });
    }

    return (
        <AuthLayout title={title} description={description}>
            <Head title={title} />
            {recoveryCodes.length > 0 ? (
                <section className="space-y-4">
                    <ul
                        aria-label={t('stepUp.recovery.codesLabel')}
                        className="grid gap-1 rounded-lg bg-muted p-4 font-mono text-sm"
                    >
                        {recoveryCodes.map((savedCode) => (
                            <li key={savedCode}>{savedCode}</li>
                        ))}
                    </ul>
                    <Button asChild>
                        <Link href={dashboard.url()} ref={continueLink}>
                            {t('common.continue')}
                        </Link>
                    </Button>
                </section>
            ) : (
                <div className="space-y-5">
                    {canRestoreTotp &&
                        (setupKey ? (
                            <form
                                aria-label={t('stepUp.recovery.verifyTitle')}
                                className="space-y-6"
                                noValidate
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    restoreTotp();
                                }}
                            >
                                <Field>
                                    <FieldLabel htmlFor="recovery-setup-key">
                                        {t('stepUp.recovery.setupKey')}
                                    </FieldLabel>
                                    <Input
                                        id="recovery-setup-key"
                                        ref={setupInput}
                                        value={setupKey}
                                        readOnly
                                    />
                                </Field>
                                <Field
                                    data-invalid={hasError ? true : undefined}
                                >
                                    <FieldLabel htmlFor="recovery-totp-code">
                                        {t('stepUp.recovery.totpCode')} *
                                    </FieldLabel>
                                    <Input
                                        id="recovery-totp-code"
                                        inputMode="numeric"
                                        autoComplete="one-time-code"
                                        pattern="[0-9]{6}"
                                        maxLength={6}
                                        required
                                        aria-invalid={hasError}
                                        aria-describedby={
                                            hasError
                                                ? 'recovery-error'
                                                : undefined
                                        }
                                        value={code}
                                        onChange={(event) =>
                                            setCode(event.target.value)
                                        }
                                    />
                                </Field>
                                <Button
                                    type="submit"
                                    disabled={isBusy || code.trim() === ''}
                                >
                                    {t('stepUp.confirm')}
                                </Button>
                            </form>
                        ) : (
                            <Button
                                type="button"
                                disabled={isBusy}
                                onClick={startTotp}
                            >
                                {t('stepUp.recovery.useTotp')}
                            </Button>
                        ))}
                    {showsPasskey && (
                        <form
                            aria-label={passkeyActionLabel}
                            className="space-y-6"
                            noValidate
                            onSubmit={(event) => {
                                event.preventDefault();
                                submitPasskey();
                            }}
                        >
                            <Field data-invalid={hasError ? true : undefined}>
                                <FieldLabel htmlFor="replacement-passkey-name">
                                    {t('stepUp.passkeyName')} *
                                </FieldLabel>
                                <Input
                                    id="replacement-passkey-name"
                                    value={name}
                                    onChange={(event) =>
                                        setName(event.target.value)
                                    }
                                    maxLength={100}
                                    required
                                    aria-invalid={hasError}
                                    aria-describedby={
                                        hasError ? 'recovery-error' : undefined
                                    }
                                />
                            </Field>
                            <Button
                                type="submit"
                                disabled={isBusy || name.trim() === ''}
                            >
                                {passkeyActionLabel}
                            </Button>
                        </form>
                    )}
                    <FieldError id="recovery-error">
                        {hasError ? t('stepUp.invalid') : null}
                    </FieldError>
                    {canOpenSecurity ? (
                        <FormFooterActions
                            primaryLabel={t(
                                'settingsNavigation.items.security',
                            )}
                            primaryType="button"
                            onPrimaryClick={() => router.visit(edit.url())}
                            onCancel={() => router.visit(dashboard.url())}
                            isProcessing={isBusy}
                            data-test="recover-passkey-actions"
                        />
                    ) : (
                        <div className="flex justify-end">
                            <Button
                                type="button"
                                variant="outline"
                                className="w-full sm:w-auto"
                                onClick={() => router.visit(dashboard.url())}
                            >
                                {t('common.cancel')}
                            </Button>
                        </div>
                    )}
                </div>
            )}
        </AuthLayout>
    );
}
