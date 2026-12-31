import { Form } from '@inertiajs/react';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { Check, Copy, ScanLine } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import AlertError from '@/components/alert-error';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    InputGroup,
    InputGroupAddon,
    InputGroupButton,
    InputGroupInput,
} from '@/components/ui/input-group';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Spinner } from '@/components/ui/spinner';
import { useAppearance } from '@/hooks/use-appearance';
import { useClipboard } from '@/hooks/use-clipboard';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { confirm } from '@/routes/two-factor';

function GridScanIcon() {
    return (
        <div className="mb-3 rounded-full border border-border bg-card p-0.5 shadow-sm">
            <div className="relative overflow-hidden rounded-full border border-border bg-muted p-2.5">
                <div className="absolute inset-0 grid grid-cols-5 opacity-50">
                    {Array.from({ length: 5 }, (_, i) => (
                        <div
                            key={`col-${i + 1}`}
                            className="border-r border-border last:border-r-0"
                        />
                    ))}
                </div>
                <div className="absolute inset-0 grid grid-rows-5 opacity-50">
                    {Array.from({ length: 5 }, (_, i) => (
                        <div
                            key={`row-${i + 1}`}
                            className="border-b border-border last:border-b-0"
                        />
                    ))}
                </div>
                <ScanLine className="relative z-20 size-6 text-foreground" />
            </div>
        </div>
    );
}

function TwoFactorSetupStep({
    qrCodeSvg,
    manualSetupKey,
    buttonText,
    onNextStep,
    errors,
}: {
    qrCodeSvg: string | null;
    manualSetupKey: string | null;
    buttonText: string;
    onNextStep: () => void;
    errors: string[];
}) {
    const { t } = useTranslation();
    const { resolvedAppearance } = useAppearance();
    const [copiedText, copy] = useClipboard();
    const IconComponent = copiedText === manualSetupKey ? Check : Copy;

    return (
        <>
            {errors?.length ? (
                <AlertError errors={errors} />
            ) : (
                <>
                    <div className="mx-auto flex max-w-md overflow-hidden">
                        <div className="mx-auto aspect-square w-64 rounded-lg border border-border">
                            <div className="z-10 flex h-full w-full items-center justify-center p-5">
                                {qrCodeSvg ? (
                                    <div
                                        className="aspect-square w-full rounded-lg bg-white p-2 [&_svg]:size-full"
                                        dangerouslySetInnerHTML={{
                                            __html: qrCodeSvg,
                                        }}
                                        style={{
                                            filter:
                                                resolvedAppearance === 'dark'
                                                    ? 'invert(1) brightness(1.5)'
                                                    : undefined,
                                        }}
                                    />
                                ) : (
                                    <Spinner />
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="flex w-full space-x-5">
                        <Button className="w-full" onClick={onNextStep}>
                            {buttonText}
                        </Button>
                    </div>

                    <div className="relative flex w-full items-center justify-center">
                        <div className="absolute inset-0 top-1/2 h-px w-full bg-border" />
                        <span className="relative bg-card px-2 py-1">
                            {t('settings.security.manualSetup')}
                        </span>
                    </div>

                    {manualSetupKey ? (
                        <Field>
                            <FieldLabel htmlFor="two-factor-setup-key">
                                {t('settings.security.setupKey')}
                            </FieldLabel>
                            <InputGroup>
                                <InputGroupInput
                                    id="two-factor-setup-key"
                                    value={manualSetupKey}
                                    readOnly
                                />
                                <InputGroupAddon align="inline-end">
                                    <InputGroupButton
                                        size="icon-xs"
                                        aria-label={t('common.copy')}
                                        onClick={() => copy(manualSetupKey)}
                                    >
                                        <IconComponent aria-hidden="true" />
                                    </InputGroupButton>
                                </InputGroupAddon>
                            </InputGroup>
                        </Field>
                    ) : (
                        <Spinner />
                    )}
                </>
            )}
        </>
    );
}

function TwoFactorVerificationStep({
    onClose,
    onBack,
}: {
    onClose: () => void;
    onBack: () => void;
}) {
    const { t } = useTranslation();
    const [code, setCode] = useState<string>('');
    const pinInputContainerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        setTimeout(() => {
            pinInputContainerRef.current?.querySelector('input')?.focus();
        }, 0);
    }, []);

    return (
        <Form
            {...confirm.form()}
            onSuccess={() => onClose()}
            resetOnError
            resetOnSuccess
        >
            {({
                processing,
                errors,
            }: {
                processing: boolean;
                errors?: { confirmTwoFactorAuthentication?: { code?: string } };
            }) => (
                <>
                    <div
                        ref={pinInputContainerRef}
                        className="w-full space-y-6"
                    >
                        <Field
                            data-invalid={
                                errors?.confirmTwoFactorAuthentication?.code
                                    ? true
                                    : undefined
                            }
                        >
                            <FieldLabel htmlFor="otp">
                                {t('settings.security.verificationCode')}
                            </FieldLabel>
                            <InputOTP
                                id="otp"
                                name="code"
                                maxLength={OTP_MAX_LENGTH}
                                onChange={setCode}
                                disabled={processing}
                                pattern={REGEXP_ONLY_DIGITS}
                                autoFocus
                                required
                                aria-invalid={Boolean(
                                    errors?.confirmTwoFactorAuthentication
                                        ?.code,
                                )}
                                aria-describedby={
                                    errors?.confirmTwoFactorAuthentication?.code
                                        ? 'otp-error'
                                        : undefined
                                }
                            >
                                <InputOTPGroup>
                                    {Array.from(
                                        { length: OTP_MAX_LENGTH },
                                        (_, index) => (
                                            <InputOTPSlot
                                                key={index}
                                                index={index}
                                            />
                                        ),
                                    )}
                                </InputOTPGroup>
                            </InputOTP>
                            <FieldError id="otp-error">
                                {errors?.confirmTwoFactorAuthentication?.code}
                            </FieldError>
                        </Field>
                        <FormFooterActions
                            primaryLabel={t('common.confirm')}
                            cancelLabel={t('common.back')}
                            onCancel={onBack}
                            isProcessing={processing}
                            isPrimaryDisabled={code.length < OTP_MAX_LENGTH}
                        />
                    </div>
                </>
            )}
        </Form>
    );
}

type Props = {
    isOpen: boolean;
    onClose: () => void;
    requiresConfirmation: boolean;
    twoFactorEnabled: boolean;
    isReplacing: boolean;
    qrCodeSvg: string | null;
    manualSetupKey: string | null;
    clearSetupData: () => void;
    errors: string[];
    /** Focus the setup trigger after dismissal, including after a delayed open. */
    returnFocusTargetSelector: string;
};

export default function TwoFactorSetupModal({
    isOpen,
    onClose,
    requiresConfirmation,
    twoFactorEnabled,
    isReplacing,
    qrCodeSvg,
    manualSetupKey,
    clearSetupData,
    errors,
    returnFocusTargetSelector,
}: Props) {
    const returnFocus = useReturnFocus(returnFocusTargetSelector);
    const { t } = useTranslation();
    const [showVerificationStep, setShowVerificationStep] =
        useState<boolean>(false);

    const modalConfig = useMemo<{
        title: string;
        description: string;
        buttonText: string;
    }>(() => {
        if (twoFactorEnabled) {
            return {
                title: t('settings.security.twoFactorEnabled'),
                description: t('settings.security.twoFactorEnabledDescription'),
                buttonText: t('common.close'),
            };
        }

        if (showVerificationStep) {
            return {
                title: t('settings.security.verifyCode'),
                description: t('settings.security.verifyCodeDescription'),
                buttonText: t('common.continue'),
            };
        }

        return {
            title: t(
                isReplacing
                    ? 'settings.security.replaceAuthenticator'
                    : 'settings.security.setupTitle',
            ),
            description: t(
                isReplacing
                    ? 'settings.security.replaceAuthenticatorDescription'
                    : 'settings.security.setupDescription',
            ),
            buttonText: t('common.continue'),
        };
    }, [t, twoFactorEnabled, showVerificationStep, isReplacing]);

    const handleClose = useCallback(() => {
        setShowVerificationStep(false);
        // Always clear QR/secret (and abort in-flight setup) on dismiss so a
        // late response cannot repopulate secrets after Escape.
        clearSetupData();
        onClose();
    }, [clearSetupData, onClose]);

    const handleModalNextStep = useCallback(() => {
        if (requiresConfirmation) {
            setShowVerificationStep(true);

            return;
        }

        handleClose();
    }, [requiresConfirmation, handleClose]);

    return (
        <Dialog open={isOpen} onOpenChange={(open) => !open && handleClose()}>
            <DialogContent
                onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                className="sm:max-w-md"
            >
                <DialogHeader className="flex items-center justify-center">
                    <GridScanIcon />
                    <DialogTitle>{modalConfig.title}</DialogTitle>
                    <DialogDescription className="text-center">
                        {modalConfig.description}
                    </DialogDescription>
                </DialogHeader>

                <DialogBody className="flex flex-col items-center space-y-5">
                    {showVerificationStep ? (
                        <TwoFactorVerificationStep
                            onClose={handleClose}
                            onBack={() => setShowVerificationStep(false)}
                        />
                    ) : (
                        <TwoFactorSetupStep
                            qrCodeSvg={qrCodeSvg}
                            manualSetupKey={manualSetupKey}
                            buttonText={modalConfig.buttonText}
                            onNextStep={handleModalNextStep}
                            errors={errors}
                        />
                    )}
                </DialogBody>
            </DialogContent>
        </Dialog>
    );
}
