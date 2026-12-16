/**
 * Presentational pieces of the step-up form: feedback, credentials, footer.
 */

import { CircleAlert } from 'lucide-react';
import type { RefObject } from 'react';
import { useTranslation } from 'react-i18next';
import { PasswordInput } from '@/components/password-input';
import {
    methodLabels,
    problemLabels,
} from '@/components/step-up-dialog-support';
import type {
    StepUpMethod,
    StepUpProblem,
} from '@/components/step-up-dialog-support';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';

export function StepUpTypedNameField({
    id,
    typedName,
    name,
    onChange,
    disabled,
}: {
    id: string;
    typedName: string;
    name: string;
    onChange: (name: string) => void;
    disabled: boolean;
}) {
    const { t } = useTranslation();

    return (
        <Field>
            <FieldLabel htmlFor={id}>
                {t('confirmDestructive.typeToConfirm', { name: typedName })}
            </FieldLabel>
            <Input
                id={id}
                value={name}
                onChange={(event) => onChange(event.target.value)}
                autoComplete="off"
                disabled={disabled}
                required
            />
        </Field>
    );
}

export function StepUpFeedback({
    errorId,
    problem,
    expired,
    hasLoadedMethods,
    isLoading,
    hasRecoveryAction,
}: {
    errorId: string;
    problem?: StepUpProblem;
    expired?: boolean;
    hasLoadedMethods: boolean;
    isLoading: boolean;
    hasRecoveryAction: boolean;
}) {
    const { t } = useTranslation();
    const isEnrollmentBlocked = problem === 'blocked';

    return (
        <>
            {expired && !problem ? (
                <p role="status">{t('stepUp.expired')}</p>
            ) : null}
            {isLoading ? <p role="status">{t('stepUp.loading')}</p> : null}
            {isEnrollmentBlocked ? (
                <Alert id={errorId} variant="warning" role="status">
                    <CircleAlert aria-hidden="true" />
                    <AlertDescription>
                        <p>{t('stepUp.blocked')}</p>
                        {hasRecoveryAction ? null : (
                            <p>{t('stepUp.enrolMethod')}</p>
                        )}
                    </AlertDescription>
                </Alert>
            ) : null}
            {problem && !isEnrollmentBlocked ? (
                <FieldError id={errorId} role="alert">
                    {t(
                        !hasLoadedMethods && problem === 'invalid'
                            ? 'stepUp.loadFailed'
                            : problemLabels[problem],
                    )}
                </FieldError>
            ) : null}
        </>
    );
}

export function StepUpMethodChooser({
    methods,
    firstMethod,
    onChoose,
}: {
    methods: readonly StepUpMethod[];
    firstMethod: RefObject<HTMLButtonElement | null>;
    onChoose: (method: StepUpMethod) => void;
}) {
    const { t } = useTranslation();

    return (
        <ul className="grid gap-2">
            {methods.map((option, index) => (
                <li key={option}>
                    <Button
                        type="button"
                        variant="outline"
                        ref={index === 0 ? firstMethod : undefined}
                        onClick={() => onChoose(option)}
                    >
                        {t(methodLabels[option])}
                    </Button>
                </li>
            ))}
        </ul>
    );
}

export function StepUpCredentialFields({
    method,
    passwordId,
    codeId,
    nameId,
    errorId,
    password,
    code,
    name,
    typedName,
    hasPassword,
    hasCode,
    hasFieldError,
    isBusy,
    onPasswordChange,
    onCodeChange,
    onNameChange,
}: {
    method: StepUpMethod;
    passwordId: string;
    codeId: string;
    nameId: string;
    errorId: string;
    password: string;
    code: string;
    name: string;
    typedName?: string;
    hasPassword: boolean;
    hasCode: boolean;
    hasFieldError: boolean;
    isBusy: boolean;
    onPasswordChange: (value: string) => void;
    onCodeChange: (value: string) => void;
    onNameChange: (value: string) => void;
}) {
    const { t } = useTranslation();

    return (
        <>
            {hasPassword ? (
                <Field data-invalid={hasFieldError}>
                    <FieldLabel htmlFor={passwordId}>
                        {t('stepUp.password')}
                    </FieldLabel>
                    <PasswordInput
                        id={passwordId}
                        value={password}
                        autoComplete="current-password"
                        onChange={(event) =>
                            onPasswordChange(event.target.value)
                        }
                        aria-invalid={hasFieldError}
                        aria-describedby={hasFieldError ? errorId : undefined}
                        disabled={isBusy}
                        required
                    />
                </Field>
            ) : null}
            {hasCode ? (
                <Field data-invalid={hasFieldError}>
                    <FieldLabel htmlFor={codeId}>
                        {t(
                            method === 'recovery_code'
                                ? 'stepUp.recoveryCode'
                                : 'stepUp.code',
                        )}
                    </FieldLabel>
                    <Input
                        id={codeId}
                        value={code}
                        inputMode={
                            method === 'recovery_code' ? 'text' : 'numeric'
                        }
                        autoComplete={
                            method === 'recovery_code' ? 'off' : 'one-time-code'
                        }
                        onChange={(event) => onCodeChange(event.target.value)}
                        aria-invalid={hasFieldError}
                        aria-describedby={hasFieldError ? errorId : undefined}
                        disabled={isBusy}
                        required
                    />
                </Field>
            ) : null}
            {typedName === undefined ? null : (
                <StepUpTypedNameField
                    id={nameId}
                    typedName={typedName}
                    name={name}
                    onChange={onNameChange}
                    disabled={isBusy}
                />
            )}
        </>
    );
}

export function StepUpFormActions({
    cancelButton,
    submitButton,
    recoveryButton,
    method,
    methodsCount,
    isBlocked,
    isChoosingMethod,
    isBusy,
    canRetryMethods,
    canOpenRecovery,
    recoveryHref,
    recoveryLabel,
    isSubmitDisabled,
    onCancel,
    onRetryMethods,
    onChooseAnotherMethod,
}: {
    cancelButton: RefObject<HTMLButtonElement | null>;
    submitButton: RefObject<HTMLButtonElement | null>;
    recoveryButton: RefObject<HTMLAnchorElement | null>;
    method?: StepUpMethod;
    methodsCount: number;
    isBlocked: boolean;
    isChoosingMethod: boolean;
    isBusy: boolean;
    canRetryMethods: boolean;
    canOpenRecovery: boolean;
    recoveryHref?: string;
    recoveryLabel?: string;
    isSubmitDisabled: boolean;
    onCancel: () => void;
    onRetryMethods: () => void;
    onChooseAnotherMethod: () => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-wrap justify-end gap-2">
            <Button
                ref={cancelButton}
                data-step-up-cancel
                type="button"
                variant="outline"
                onClick={onCancel}
            >
                {t('common.cancel')}
            </Button>
            {canRetryMethods ? (
                <Button type="button" onClick={onRetryMethods}>
                    {t('pageLoad.retry')}
                </Button>
            ) : null}
            {methodsCount > 1 && !isBlocked && !isChoosingMethod ? (
                <Button
                    type="button"
                    variant="ghost"
                    onClick={onChooseAnotherMethod}
                    disabled={isBusy}
                >
                    {t('stepUp.anotherMethod')}
                </Button>
            ) : null}
            {method && !isBlocked && !isChoosingMethod ? (
                <Button
                    ref={submitButton}
                    type="submit"
                    disabled={isSubmitDisabled}
                >
                    {t(
                        method === 'passkey' || method === 'identity_provider'
                            ? methodLabels[method]
                            : 'stepUp.confirm',
                    )}
                </Button>
            ) : null}
            {canOpenRecovery ? (
                <Button asChild>
                    <a ref={recoveryButton} href={recoveryHref}>
                        {recoveryLabel ?? t('stepUp.setUpMethod')}
                    </a>
                </Button>
            ) : null}
        </div>
    );
}
