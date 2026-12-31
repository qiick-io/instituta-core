import { Form, usePage } from '@inertiajs/react';
import type { ComponentRef } from 'react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import AlertError from '@/components/alert-error';
import Heading from '@/components/heading';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Button } from '@/components/ui/button';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import { disable, enable } from '@/routes/two-factor';

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
};

const TWO_FACTOR_SETUP_TRIGGER_ID = 'two-factor-setup-trigger';

/**
 * Two-factor authentication block on the security settings page.
 */
export default function ManageTwoFactor(props: Props) {
    const { t } = useTranslation();
    const { component } = usePage();
    const requiresConfirmation = props.requiresConfirmation ?? false;
    const twoFactorEnabled = props.twoFactorEnabled ?? false;

    const {
        qrCodeSvg,
        manualSetupKey,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        recoveryCodesList,
        fetchRecoveryCodes,
        errors,
    } = useTwoFactorAuth();
    const [showSetupModal, setShowSetupModal] = useState<boolean>(false);
    const [isPreparingSetup, setIsPreparingSetup] = useState<boolean>(false);
    // Keep retries on the existing enrollment until Fortify reports it is gone.
    const [hasPendingSetup, setHasPendingSetup] = useState<boolean>(false);
    const [isReplacing, setIsReplacing] = useState(false);
    const [didSetupLoadFail, setDidSetupLoadFail] = useState(false);
    const prevTwoFactorEnabled = useRef(twoFactorEnabled);
    const isOpeningSetupRef = useRef(false);
    const enableFormRef = useRef<ComponentRef<typeof Form>>(null);
    const setupTriggerRef = useRef<HTMLButtonElement>(null);
    const hasRequestedSetupRestartRef = useRef(false);

    useEffect(() => {
        if (prevTwoFactorEnabled.current && !twoFactorEnabled) {
            clearTwoFactorAuthData();
            setHasPendingSetup(false);
        }

        if (twoFactorEnabled) {
            setHasPendingSetup(false);
        }

        prevTwoFactorEnabled.current = twoFactorEnabled;
    }, [twoFactorEnabled, clearTwoFactorAuthData]);

    const closeSetupModal = (): void => {
        isOpeningSetupRef.current = false;
        setIsPreparingSetup(false);
        setShowSetupModal(false);
        setDidSetupLoadFail(false);
        clearSetupData();
    };

    const openSetupModalWhenReady = async (
        canRestart: boolean,
    ): Promise<void> => {
        if (isOpeningSetupRef.current) {
            return;
        }

        isOpeningSetupRef.current = true;
        setIsPreparingSetup(true);
        setDidSetupLoadFail(false);

        const result = await fetchSetupData();

        if (result === 'cancelled' || !isOpeningSetupRef.current) {
            return;
        }

        isOpeningSetupRef.current = false;
        setIsPreparingSetup(false);

        if (result === 'loaded') {
            setShowSetupModal(true);
        } else if (
            result === 'restart' &&
            canRestart &&
            enableFormRef.current
        ) {
            // Fortify's existing Enable action recreates missing enrollment
            // or redirects to password confirmation with an intended return.
            hasRequestedSetupRestartRef.current = true;
            enableFormRef.current.submit();
        } else {
            setDidSetupLoadFail(true);
        }
    };

    const showSetupLoadError =
        !showSetupModal && !twoFactorEnabled && errors.length > 0;

    const handleSetupStarted = (page: { component: string }): void => {
        const canRestart = !hasRequestedSetupRestartRef.current;
        hasRequestedSetupRestartRef.current = false;

        if (page.component !== component) {
            return;
        }

        setIsReplacing(twoFactorEnabled);
        setHasPendingSetup(true);
        void openSetupModalWhenReady(canRestart);
    };

    if (!(props.canManageTwoFactor ?? false)) {
        return null;
    }

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.security.twoFactorTitle')}
                description={t('settings.security.twoFactorDescription')}
            />
            {twoFactorEnabled ? (
                <div className="flex flex-col items-start justify-start space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t('settings.security.enabledHint')}
                    </p>

                    <div className="flex flex-wrap gap-2">
                        <Form
                            {...enable.form()}
                            ref={enableFormRef}
                            onSuccess={handleSetupStarted}
                        >
                            {({ processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="force"
                                        value="1"
                                    />
                                    <Button
                                        id={TWO_FACTOR_SETUP_TRIGGER_ID}
                                        variant="outline"
                                        type="submit"
                                        disabled={
                                            processing || isPreparingSetup
                                        }
                                    >
                                        {t(
                                            'settings.security.replaceAuthenticator',
                                        )}
                                    </Button>
                                </>
                            )}
                        </Form>
                        <Form {...disable.form()}>
                            {({ processing }) => (
                                <Button
                                    variant="destructive"
                                    type="submit"
                                    disabled={processing}
                                >
                                    {t('settings.security.disable2fa')}
                                </Button>
                            )}
                        </Form>
                    </div>

                    {didSetupLoadFail && errors.length > 0 && (
                        <AlertError
                            errors={errors}
                            title={t('settings.security.setupLoadFailed')}
                        />
                    )}

                    <TwoFactorRecoveryCodes
                        recoveryCodesList={recoveryCodesList}
                        fetchRecoveryCodes={fetchRecoveryCodes}
                        errors={errors}
                    />
                </div>
            ) : (
                <div className="flex flex-col items-start justify-start space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t('settings.security.disabledHint')}
                    </p>

                    <Form
                        {...enable.form()}
                        className="flex flex-col items-start gap-3"
                        ref={enableFormRef}
                        onSuccess={handleSetupStarted}
                    >
                        {({ processing }) => {
                            const isSetupBusy = processing || isPreparingSetup;

                            return (
                                <>
                                    <div className="flex gap-2">
                                        <Button
                                            id={TWO_FACTOR_SETUP_TRIGGER_ID}
                                            ref={setupTriggerRef}
                                            type={
                                                hasPendingSetup
                                                    ? 'button'
                                                    : 'submit'
                                            }
                                            aria-busy={isSetupBusy}
                                            disabled={isSetupBusy}
                                            onClick={
                                                hasPendingSetup
                                                    ? () => {
                                                          void openSetupModalWhenReady(
                                                              true,
                                                          );
                                                      }
                                                    : undefined
                                            }
                                        >
                                            {t('settings.security.enable2fa')}
                                        </Button>
                                        {isPreparingSetup && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() => {
                                                    closeSetupModal();
                                                    requestAnimationFrame(() =>
                                                        setupTriggerRef.current?.focus(),
                                                    );
                                                }}
                                            >
                                                {t('common.cancel')}
                                            </Button>
                                        )}
                                    </div>
                                    {showSetupLoadError && (
                                        <div className="flex w-full max-w-md flex-col items-start gap-2">
                                            <AlertError
                                                errors={errors}
                                                title={t(
                                                    'settings.security.setupLoadFailed',
                                                )}
                                            />
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                disabled={isSetupBusy}
                                                onClick={() => {
                                                    void openSetupModalWhenReady(
                                                        true,
                                                    );
                                                }}
                                            >
                                                {t(
                                                    'settings.security.retrySetup',
                                                )}
                                            </Button>
                                        </div>
                                    )}
                                </>
                            );
                        }}
                    </Form>
                </div>
            )}

            <TwoFactorSetupModal
                isOpen={showSetupModal}
                onClose={closeSetupModal}
                requiresConfirmation={requiresConfirmation || isReplacing}
                twoFactorEnabled={twoFactorEnabled && !isReplacing}
                isReplacing={isReplacing}
                qrCodeSvg={qrCodeSvg}
                manualSetupKey={manualSetupKey}
                clearSetupData={clearSetupData}
                errors={errors}
                returnFocusTargetSelector={`#${TWO_FACTOR_SETUP_TRIGGER_ID}`}
            />
        </div>
    );
}
