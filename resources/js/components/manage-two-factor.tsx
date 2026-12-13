import { Form } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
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
    // After Enable succeeds, further clicks must retry setup fetch only — not
    // POST enable again when QR/secret loading failed with the dialog closed.
    const [hasPendingSetup, setHasPendingSetup] = useState<boolean>(false);
    const prevTwoFactorEnabled = useRef(twoFactorEnabled);
    const isOpeningSetupRef = useRef(false);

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

    const openSetupModalWhenReady = async (): Promise<void> => {
        if (isOpeningSetupRef.current) {
            return;
        }

        isOpeningSetupRef.current = true;
        setIsPreparingSetup(true);

        const didLoad = await fetchSetupData();

        if (!didLoad || !isOpeningSetupRef.current) {
            isOpeningSetupRef.current = false;
            setIsPreparingSetup(false);

            return;
        }

        setShowSetupModal(true);
        isOpeningSetupRef.current = false;
        setIsPreparingSetup(false);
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
                            onSuccess={() => {
                                setHasPendingSetup(true);
                                void openSetupModalWhenReady();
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
                                                  void openSetupModalWhenReady();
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
                                        void openSetupModalWhenReady();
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
