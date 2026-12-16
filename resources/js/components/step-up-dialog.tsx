import type { FormEvent, ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { CircleAlert } from 'lucide-react';
import { PasswordInput } from '@/components/password-input';
import { Alert, AlertDescription } from '@/components/ui/alert';
import {
    AlertDialog,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useReturnFocus } from '@/hooks/use-return-focus';

export type StepUpMethod =
    | 'passkey'
    | 'totp'
    | 'password'
    | 'password_and_totp'
    | 'identity_provider'
    | 'recovery_code';

export type StepUpConfirmation = {
    method: StepUpMethod;
    expires_at: number;
    proof?: string;
};

type AuthenticationResponseJSON = {
    id: string;
    rawId: string;
    type: 'public-key';
    response: {
        authenticatorData: string;
        clientDataJSON: string;
        signature: string;
        userHandle?: string;
    };
};

type StepUpProblem =
    | 'blocked'
    | 'expired'
    | 'invalid'
    | 'session-ended'
    | 'throttled';

type StepUpAttempt = {
    attempt: string;
    public_key?: PublicKeyCredentialRequestOptionsJSON;
    redirect?: string;
};

type StepUpTransport = {
    methods: (
        canUsePasskey: boolean,
        signal: AbortSignal,
    ) => Promise<readonly StepUpMethod[]>;
    begin: (
        method: StepUpMethod,
        typedName: string | undefined,
        signal: AbortSignal,
    ) => Promise<StepUpAttempt>;
    verify: (
        attempt: string,
        credentials: {
            password?: string;
            code?: string;
            typed_name?: string;
            assertion?: AuthenticationResponseJSON;
        },
        signal: AbortSignal,
    ) => Promise<StepUpConfirmation>;
    /** Navigate to the provider URL returned for this linked identity. */
    followProvider: (url: string) => void;
    /** Map the product's response statuses to localized dialog states. */
    problem: (error: unknown) => StepUpProblem;
};

type StepUpFormProps = {
    transport: StepUpTransport;
    typedName?: string;
    expired?: boolean;
    /** Account security (or recovery) URL when no eligible method is available. */
    recoveryHref?: string;
    /** Primary footer label for recoveryHref; defaults to stepUp.setUpMethod. */
    recoveryLabel?: string;
    onCancel: () => void;
    onConfirmed: (confirmation: StepUpConfirmation) => void;
};

type StepUpDialogProps = StepUpFormProps & {
    open: boolean;
    description: ReactNode;
    returnFocusTargetSelector?: string;
};

const methodLabels = {
    passkey: 'stepUp.passkey',
    totp: 'stepUp.totp',
    password: 'stepUp.password',
    password_and_totp: 'stepUp.passwordAndTotp',
    identity_provider: 'stepUp.identityProvider',
    recovery_code: 'stepUp.recoveryCode',
} as const;

const problemLabels = {
    blocked: 'stepUp.blocked',
    expired: 'stepUp.expired',
    invalid: 'stepUp.invalid',
    'session-ended': 'stepUp.sessionEnded',
    throttled: 'stepUp.throttled',
} as const;

function canUsePasskey(): boolean {
    return (
        typeof PublicKeyCredential !== 'undefined' &&
        typeof navigator.credentials?.get === 'function'
    );
}

function decodeBase64Url(value: string): ArrayBuffer {
    return Uint8Array.from(
        atob(value.replaceAll('-', '+').replaceAll('_', '/')),
        (character) => character.charCodeAt(0),
    ).buffer;
}

function encodeBase64Url(value: ArrayBuffer): string {
    const bytes = Array.from(new Uint8Array(value), (byte) =>
        String.fromCharCode(byte),
    );

    return btoa(bytes.join(''))
        .replaceAll('+', '-')
        .replaceAll('/', '_')
        .replace(/=+$/, '');
}

function requestOptions(
    options: PublicKeyCredentialRequestOptionsJSON,
): PublicKeyCredentialRequestOptions {
    if (typeof PublicKeyCredential.parseRequestOptionsFromJSON === 'function') {
        return PublicKeyCredential.parseRequestOptionsFromJSON(options);
    }

    return {
        challenge: decodeBase64Url(options.challenge),
        rpId: options.rpId,
        timeout: options.timeout,
        userVerification: 'required',
        allowCredentials: options.allowCredentials?.map((credential) => ({
            type: 'public-key',
            id: decodeBase64Url(credential.id),
            transports: credential.transports as
                | AuthenticatorTransport[]
                | undefined,
        })),
    };
}

async function getAssertion(
    options: PublicKeyCredentialRequestOptionsJSON,
    signal: AbortSignal,
): Promise<AuthenticationResponseJSON> {
    const credential = await navigator.credentials.get({
        publicKey: requestOptions(options),
        signal,
    });

    if (!(credential instanceof PublicKeyCredential)) {
        throw new DOMException(
            'Passkey selection was cancelled',
            'NotAllowedError',
        );
    }

    if (typeof credential.toJSON === 'function') {
        return credential.toJSON() as AuthenticationResponseJSON;
    }

    const response = credential.response;

    if (!(response instanceof AuthenticatorAssertionResponse)) {
        throw new DOMException(
            'Expected a passkey assertion',
            'NotAllowedError',
        );
    }

    return {
        id: credential.id,
        rawId: encodeBase64Url(credential.rawId),
        type: 'public-key',
        response: {
            authenticatorData: encodeBase64Url(response.authenticatorData),
            clientDataJSON: encodeBase64Url(response.clientDataJSON),
            signature: encodeBase64Url(response.signature),
            userHandle:
                response.userHandle === null
                    ? undefined
                    : encodeBase64Url(response.userHandle),
        },
    };
}

/** Render inside the existing surface when a drawer or dialog owns the draft. */
export function StepUpForm({
    transport,
    typedName,
    expired = false,
    recoveryHref,
    recoveryLabel,
    onCancel,
    onConfirmed,
}: StepUpFormProps) {
    const { t } = useTranslation();
    const fieldId = useId();
    const passwordId = `${fieldId}-password`;
    const codeId = `${fieldId}-code`;
    const nameId = `${fieldId}-name`;
    const errorId = `${fieldId}-error`;
    const [methods, setMethods] = useState<readonly StepUpMethod[]>([]);
    const [method, setMethod] = useState<StepUpMethod>();
    const [password, setPassword] = useState('');
    const [code, setCode] = useState('');
    const [name, setName] = useState('');
    const [problem, setProblem] = useState<StepUpProblem>();
    const [isChoosingMethod, setIsChoosingMethod] = useState(false);
    const [isBusy, setIsBusy] = useState(true);
    const [hasLoadedMethods, setHasLoadedMethods] = useState(false);
    const [methodLoad, setMethodLoad] = useState(0);
    const active = useRef<AbortController | null>(null);
    const submitButton = useRef<HTMLButtonElement>(null);
    const firstMethod = useRef<HTMLButtonElement>(null);
    const cancelButton = useRef<HTMLButtonElement>(null);
    const recoveryButton = useRef<HTMLAnchorElement>(null);
    const hasPassword = method === 'password' || method === 'password_and_totp';
    const hasCode =
        method === 'totp' ||
        method === 'password_and_totp' ||
        method === 'recovery_code';
    const isEnrollmentBlocked = problem === 'blocked';
    const isBlocked = isEnrollmentBlocked || problem === 'session-ended';
    const hasFieldError = problem === 'invalid';
    const canRetryMethods = !hasLoadedMethods && !!problem && !isBlocked;
    const canOpenRecovery = isEnrollmentBlocked && !!recoveryHref;

    useEffect(() => {
        const controller = new AbortController();
        active.current = controller;

        void transport.methods(canUsePasskey(), controller.signal).then(
            (allowed) => {
                if (controller.signal.aborted) {
                    return;
                }

                setMethods(allowed);
                setMethod(allowed[0]);
                setHasLoadedMethods(true);
                setProblem(allowed.length ? undefined : 'blocked');
                setIsBusy(false);
                active.current = null;
            },
            (error: unknown) => {
                if (!controller.signal.aborted) {
                    setProblem(transport.problem(error));
                    setIsBusy(false);
                    active.current = null;
                }
            },
        );

        return () => active.current?.abort();
    }, [transport, methodLoad]);

    useEffect(() => {
        if (isChoosingMethod) {
            firstMethod.current?.focus();
        }
    }, [isChoosingMethod]);

    function cancel() {
        active.current?.abort();
        onCancel();
    }

    function retryMethods() {
        cancelButton.current?.focus();
        setProblem(undefined);
        setIsBusy(true);
        setMethodLoad((previous) => previous + 1);
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        event.stopPropagation();

        if (
            active.current ||
            !method ||
            isBlocked ||
            (typedName !== undefined && name !== typedName)
        ) {
            return;
        }

        const controller = new AbortController();
        active.current = controller;
        setProblem(undefined);
        setIsBusy(true);

        try {
            const attempt = await transport.begin(
                method,
                typedName === undefined ? undefined : name,
                controller.signal,
            );

            if (controller.signal.aborted) {
                return;
            }

            if (method === 'identity_provider' && attempt.redirect) {
                transport.followProvider(attempt.redirect);

                return;
            }

            const credentials = {
                password: hasPassword ? password : undefined,
                code: hasCode ? code : undefined,
                typed_name: typedName === undefined ? undefined : name,
                assertion:
                    method === 'passkey' && attempt.public_key
                        ? await getAssertion(
                              attempt.public_key,
                              controller.signal,
                          )
                        : undefined,
            };

            if (controller.signal.aborted) {
                return;
            }

            const confirmation = await transport.verify(
                attempt.attempt,
                credentials,
                controller.signal,
            );

            if (!controller.signal.aborted) {
                onConfirmed(confirmation);
            }
        } catch (error) {
            if (!controller.signal.aborted) {
                setProblem(transport.problem(error));
                setPassword('');
                setCode('');
            }
        } finally {
            if (!controller.signal.aborted) {
                active.current = null;
                setIsBusy(false);
            }
        }
    }

    return (
        <form
            className="grid gap-4"
            onSubmit={(event) => void submit(event)}
            aria-busy={isBusy}
        >
            <StepUpFeedback
                errorId={errorId}
                problem={problem}
                expired={expired}
                hasLoadedMethods={hasLoadedMethods}
                isLoading={isBusy && !hasLoadedMethods}
                hasRecoveryAction={canOpenRecovery}
            />

            {method && !isBlocked ? (
                <>
                    {isChoosingMethod ? (
                        <ul className="grid gap-2">
                            {methods.map((option, index) => (
                                <li key={option}>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        ref={
                                            index === 0
                                                ? firstMethod
                                                : undefined
                                        }
                                        onClick={() => {
                                            setMethod(option);
                                            setIsChoosingMethod(false);
                                            setPassword('');
                                            setCode('');
                                            requestAnimationFrame(() =>
                                                submitButton.current?.focus(),
                                            );
                                        }}
                                    >
                                        {t(methodLabels[option])}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    ) : (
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
                                            setPassword(event.target.value)
                                        }
                                        aria-invalid={hasFieldError}
                                        aria-describedby={
                                            hasFieldError ? errorId : undefined
                                        }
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
                                            method === 'recovery_code'
                                                ? 'text'
                                                : 'numeric'
                                        }
                                        autoComplete={
                                            method === 'recovery_code'
                                                ? 'off'
                                                : 'one-time-code'
                                        }
                                        onChange={(event) =>
                                            setCode(event.target.value)
                                        }
                                        aria-invalid={hasFieldError}
                                        aria-describedby={
                                            hasFieldError ? errorId : undefined
                                        }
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
                                    onChange={setName}
                                    disabled={isBusy}
                                />
                            )}
                        </>
                    )}
                </>
            ) : null}
            <div className="flex flex-wrap justify-end gap-2">
                <Button
                    ref={cancelButton}
                    type="button"
                    variant="outline"
                    onClick={cancel}
                >
                    {t('common.cancel')}
                </Button>
                {canRetryMethods ? (
                    <Button type="button" onClick={retryMethods}>
                        {t('pageLoad.retry')}
                    </Button>
                ) : null}
                {methods.length > 1 && !isBlocked && !isChoosingMethod ? (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => setIsChoosingMethod(true)}
                        disabled={isBusy}
                    >
                        {t('stepUp.anotherMethod')}
                    </Button>
                ) : null}
                {method && !isBlocked && !isChoosingMethod ? (
                    <Button
                        ref={submitButton}
                        type="submit"
                        disabled={
                            isBusy ||
                            (typedName !== undefined && name !== typedName)
                        }
                    >
                        {t(
                            method === 'passkey' ||
                                method === 'identity_provider'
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
        </form>
    );
}

function StepUpTypedNameField({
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

function StepUpFeedback({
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

/** Standalone surface for a page or row action. Nest the form itself in an existing overlay. */
export function StepUpDialog({
    open,
    description,
    returnFocusTargetSelector,
    onCancel,
    ...props
}: StepUpDialogProps) {
    const { t } = useTranslation();
    const focus = useReturnFocus(returnFocusTargetSelector);

    return (
        <AlertDialog
            open={open}
            onOpenChange={(isOpen) => {
                if (!isOpen) {
                    onCancel();
                }
            }}
        >
            <AlertDialogContent
                onOpenAutoFocus={focus.onOpenAutoFocus}
                onCloseAutoFocus={focus.onCloseAutoFocus}
            >
                <AlertDialogHeader>
                    <AlertDialogTitle>{t('stepUp.title')}</AlertDialogTitle>
                    <AlertDialogDescription
                        asChild={typeof description !== 'string'}
                    >
                        {typeof description === 'string' ? (
                            description
                        ) : (
                            <div>{description}</div>
                        )}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                {open ? <StepUpForm {...props} onCancel={onCancel} /> : null}
            </AlertDialogContent>
        </AlertDialog>
    );
}
