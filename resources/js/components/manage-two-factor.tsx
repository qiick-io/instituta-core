import { Form, usePage } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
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
        hasSetupData,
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
    const prevTwoFactorEnabled = useRef(twoFactorEnabled);
    const isOpeningSetupRef = useRef(false);
    const enableFormRef = useRef<ComponentRef<typeof Form>>(null);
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
        clearSetupData();
    };

    // Escape cancels an in-flight prepare (dialog not open yet) so a late
    // setup response cannot open the modal after the user backed out.
    useEffect(() => {
        if (!isPreparingSetup) {
            return;
        }

        const handleEscapeWhilePreparing = (event: KeyboardEvent): void => {
            if (event.key !== 'Escape') {
                return;
            }

            event.preventDefault();
            isOpeningSetupRef.current = false;
            setIsPreparingSetup(false);
            setShowSetupModal(false);
            clearSetupData();
        };

        window.addEventListener('keydown', handleEscapeWhilePreparing);

        return () => {
            window.removeEventListener('keydown', handleEscapeWhilePreparing);
        };
    }, [isPreparingSetup, clearSetupData]);

    const openSetupModalWhenReady = async (
        canRestart: boolean,
    ): Promise<void> => {
        if (isOpeningSetupRef.current) {
            return;
        }

        isOpeningSetupRef.current = true;
        setIsPreparingSetup(true);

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
        }
    };

    const canRetrySetupWithoutEnable = hasPendingSetup || hasSetupData;
    const showSetupLoadError =
        !showSetupModal && !twoFactorEnabled && errors.length > 0;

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

                    <div className="relative inline">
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

                    <div className="flex flex-col items-start gap-3">
                        <Form
                            {...enable.form()}
                            ref={enableFormRef}
                            onSuccess={(page) => {
                                const canRestart =
                                    !hasRequestedSetupRestartRef.current;
                                hasRequestedSetupRestartRef.current = false;

                                if (page.component !== component) {
                                    return;
                                }

                                setHasPendingSetup(true);
                                void openSetupModalWhenReady(canRestart);
                            }}
                        >
                            {({ processing }) => (
                                // Keep one focused control mounted across Enable /
                                // Continue so return-focus survives a delayed open.
                                <Button
                                    id={TWO_FACTOR_SETUP_TRIGGER_ID}
                                    type={
                                        canRetrySetupWithoutEnable
                                            ? 'button'
                                            : 'submit'
                                    }
                                    disabled={processing || isPreparingSetup}
                                    onClick={
                                        canRetrySetupWithoutEnable
                                            ? () => {
                                                  void openSetupModalWhenReady(
                                                      true,
                                                  );
                                              }
                                            : undefined
                                    }
                                >
                                    {hasSetupData && <ShieldCheck />}
                                    {hasSetupData
                                        ? t('settings.security.continueSetup')
                                        : t('settings.security.enable2fa')}
                                </Button>
                            )}
                        </Form>

                        {showSetupLoadError ? (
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
                                    disabled={isPreparingSetup}
                                    onClick={() => {
                                        void openSetupModalWhenReady(true);
                                    }}
                                >
                                    {t('settings.security.retrySetup')}
                                </Button>
                            </div>
                        ) : null}
                    </div>
                </div>
            )}

            <TwoFactorSetupModal
                isOpen={showSetupModal}
                onClose={closeSetupModal}
                requiresConfirmation={requiresConfirmation}
                twoFactorEnabled={twoFactorEnabled}
                qrCodeSvg={qrCodeSvg}
                manualSetupKey={manualSetupKey}
                clearSetupData={clearSetupData}
                errors={errors}
                returnFocusTargetSelector={`#${TWO_FACTOR_SETUP_TRIGGER_ID}`}
            />
        </div>
    );
}
