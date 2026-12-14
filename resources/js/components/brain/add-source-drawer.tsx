import { useForm, useHttp } from '@inertiajs/react';
import { Folder, GitBranch, GitFork } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import ReconnectSourceController from '@/actions/App/Http/Controllers/Brain/ReconnectSourceController';
import SourceAccessController from '@/actions/App/Http/Controllers/Brain/SourceAccessController';
import { Stepper } from '@/components/stepper';
import { Button } from '@/components/ui/button';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { Spinner } from '@/components/ui/spinner';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';
import { useReturnFocus } from '@/hooks/use-return-focus';
import {
    SourceOnboardingFields,
    type SourceKind,
    type SourceReview,
} from './source-onboarding-fields';
import { SourceAccessFields } from './source-access-fields';
import { SourceReviewScope } from './source-review-scope';
import type { SourceScopeOption } from './source-scope-picker';
import { SourceStepUpDialog, useSourceCreation } from './source-step-up-dialog';
import type { SourceCreationOptions, SourceDraft } from './source-form-drawer';

export type AccessFields = {
    provider: SourceKind;
    remote_url: string | null;
    local_path: string | null;
    secret: string | null;
    username: string | null;
    expires_at: string | null;
};
export type CheckedSource = {
    status: 'ok';
    location: string;
    name: string;
    ref: string | null;
    adapter: string;
    declaredTrust: SourceReview['trust_level'] | null;
    connection: { id: string; name: string } | null;
    receipt: string;
};
type AccessResult =
    | CheckedSource
    | { status: 'needs_connection'; host: string; owner: string }
    | { status: 'needs_expiry'; defaultExpiry: string }
    | {
          status:
              | 'not_visible'
              | 'auth_failed'
              | 'wrong_scope'
              | 'unreachable'
              | 'expired'
              | 'unavailable';
      };

export type SourceReconnect = {
    id: string;
    provider: 'github' | 'git';
    remoteUrl: string;
};

export type SourceReturnTo = 'explorer' | 'graph' | 'dashboard' | null;
const KINDS = { github: GitFork, git: GitBranch, local: Folder };
const STEPS = ['choose', 'connect', 'review'] as const;
const EMPTY_REVIEW: SourceReview = {
    scope_type: '',
    scope_id: '',
    provider: 'github',
    name: '',
    remote_url: '',
    local_path: '',
    ref: '',
    path: '',
    adapter: 'markdown',
    default_visibility: 'internal',
    is_shared: false,
    sync_interval_minutes: '15',
    git_credential_id: '',
    trust_level: 'untrusted',
    allows_personal_data: false,
    source_name_confirmation: '',
    password: '',
    access_receipt: '',
};

function useWizardFocus(step: number, open: boolean) {
    const locationField = useRef<HTMLInputElement>(null);
    const reviewFields = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (open && step === 1) {
            locationField.current?.focus();
        }
        if (open && step === 2) {
            reviewFields.current?.querySelector('input')?.focus();
        }
    }, [step, open]);

    return { locationField, reviewFields };
}

function availableSourceKinds(options: SourceCreationOptions): SourceKind[] {
    const kinds: SourceKind[] = [];
    if (options.allowedHosts.includes('github.com')) {
        kinds.push('github');
    }
    if (options.allowedHosts.some((host) => host !== 'github.com')) {
        kinds.push('git');
    }
    if (options.canRegisterLocal) {
        kinds.push('local');
    }

    return kinds;
}

/** Coordinates wizard focus with validation after the password prompt releases it. */
function useSourceDrawerFocus(
    form: { errors: Record<string, unknown>; processing: boolean },
    {
        step,
        open,
        canFocusReview,
    }: { step: number; open: boolean; canFocusReview: () => boolean },
) {
    const { t } = useTranslation();
    const drawerBodyRef = useRef<HTMLDivElement>(null);
    const { locationField, reviewFields } = useWizardFocus(step, open);
    useFocusFirstInvalid(form.errors, {
        rootRef: drawerBodyRef,
        summary: t('a11y.fixHighlightedFields'),
        isProcessing: form.processing,
        isEnabled: open && step === 2,
        waitUntil: canFocusReview,
        fallbackSelector: '#add-source-validation-summary',
    });

    return { drawerBodyRef, locationField, reviewFields };
}

/** The three-step source drawer. Connection credentials exist only during the access step. */
export function AddSourceDrawer({
    options,
    open,
    onClose,
    returnTo,
    draft,
    reconnect,
}: {
    options: SourceCreationOptions;
    open: boolean;
    onClose: () => void;
    returnTo: SourceReturnTo;
    reconnect?: SourceReconnect;
    draft?: SourceDraft;
}) {
    const kinds = availableSourceKinds(options);

    const [kind, setKind] = useState<SourceKind>(
        reconnect?.provider ?? draft?.provider ?? kinds[0] ?? 'github',
    );
    const [step, setStep] = useState(
        reconnect || draft || kinds.length === 1 ? 1 : 0,
    );
    const [location, setLocation] = useState(
        reconnect?.remoteUrl ?? draft?.remoteUrl ?? '',
    );
    const [secret, setSecret] = useState('');
    const [username, setUsername] = useState('');
    const [expiresAt, setExpiresAt] = useState<string | null>(null);
    const [connectionHost, setConnectionHost] = useState<string | null>(null);
    const [connectionOwner, setConnectionOwner] = useState<string | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    const [checked, setChecked] = useState<CheckedSource | null>(null);
    const [createdScopes, setCreatedScopes] = useState<SourceScopeOption[]>([]);
    const { onOpenAutoFocus, onCloseAutoFocus } = useReturnFocus();
    const access = useHttp<AccessFields, AccessResult>();
    const form = useForm<SourceReview>(EMPTY_REVIEW);
    const creation = useSourceCreation(form, returnTo, onClose, () => {
        setStep(1);
        setChecked(null);
        setFailure('check_again');
    });
    const { drawerBodyRef, locationField, reviewFields } = useSourceDrawerFocus(
        form,
        { step, open, canFocusReview: creation.canFocusReview },
    );
    const isLocal = kind === 'local';
    const isBusy = access.processing || form.processing;

    const resetCheck = (nextLocation: string) => {
        setLocation(nextLocation);
        setChecked(null);
        setConnectionHost(null);
        setConnectionOwner(null);
        setSecret('');
        setUsername('');
        setExpiresAt(null);
        setFailure(null);
        access.clearErrors();
    };

    const check = (
        probeLocation = location,
        shouldSendToken = connectionHost !== null,
    ) => {
        if (!probeLocation.trim() || isBusy) {
            return;
        }
        setFailure(null);
        access.clearErrors();
        access.transform(() => ({
            provider: kind,
            remote_url: isLocal ? null : probeLocation.trim(),
            local_path: isLocal ? probeLocation.trim() : null,
            secret: shouldSendToken ? secret || null : null,
            username: shouldSendToken ? username || null : null,
            expires_at: shouldSendToken ? expiresAt : null,
        }));

        void access
            .submit(SourceAccessController(), {
                onSuccess: (result) => {
                    if (result.status === 'ok') {
                        access.transform((payload) => payload);
                        setChecked(result);
                        setConnectionHost(null);
                        setSecret('');
                        setUsername('');
                        setExpiresAt(null);
                    } else if (result.status === 'needs_connection') {
                        setConnectionHost(result.host);
                        setConnectionOwner(result.owner);
                    } else if (result.status === 'needs_expiry') {
                        setExpiresAt(result.defaultExpiry);
                    } else {
                        setFailure(result.status);
                        locationField.current?.focus();
                    }
                },
                onHttpException: () => setFailure('unavailable'),
                onNetworkError: () => setFailure('unavailable'),
            })
            .catch(() => {
                // Inertia exposes field errors and reports transport failures through the callbacks.
            });
    };

    const review = () => {
        if (!checked) {
            return;
        }
        if (reconnect) {
            form.transform(() => ({
                access_receipt: checked.receipt,
                git_credential_id: checked.connection?.id ?? null,
            }));
            form.post(ReconnectSourceController.url(reconnect.id), {
                preserveScroll: true,
                onSuccess: onClose,
                onError: () => {
                    setChecked(null);
                    setFailure('check_again');
                },
            });

            return;
        }

        // Back from Review without a new access check: keep what the user already reviewed.
        if (form.data.access_receipt === checked.receipt) {
            setStep(2);

            return;
        }

        const { options: scopes, default_id: defaultId } = options.scopePicker;
        const scope =
            scopes.find((option) => option.id === defaultId) ?? scopes[0];
        form.setData({
            ...EMPTY_REVIEW,
            scope_type: scope.type,
            scope_id: scope.id,
            provider: kind,
            name: checked.name,
            remote_url: isLocal ? '' : checked.location,
            local_path: isLocal ? checked.location : '',
            ref: checked.ref ?? '',
            adapter: checked.adapter,
            sync_interval_minutes: isLocal ? '0' : '15',
            git_credential_id: checked.connection?.id ?? '',
            access_receipt: checked.receipt,
        });
        form.clearErrors();
        setStep(2);
    };

    return (
        <UnsavedChangesGuard
            isDirty={
                open &&
                (reconnect
                    ? secret !== '' || checked !== null
                    : location !== '' || form.isDirty)
            }
            onDiscard={() => {
                resetCheck('');
                form.reset();
            }}
        >
            {(confirmLeave) => {
                const close = () => {
                    if (!isBusy) {
                        confirmLeave(onClose);
                    }
                };

                return (
                    <Drawer
                        direction="right"
                        open={open}
                        onOpenChange={(isOpen) => !isOpen && close()}
                    >
                        <DrawerContent
                            onOpenAutoFocus={onOpenAutoFocus}
                            onCloseAutoFocus={onCloseAutoFocus}
                        >
                            <SourceWizardHeader
                                step={step}
                                shouldSkipChoice={kinds.length === 1}
                                isReconnect={Boolean(reconnect)}
                                onStepSelect={isBusy ? undefined : setStep}
                            />
                            <form
                                className="flex min-h-0 flex-1 flex-col"
                                noValidate
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    if (step === 2) {
                                        creation.submit();
                                    } else if (step === 1) {
                                        check();
                                    }
                                }}
                            >
                                <DrawerBody
                                    ref={drawerBodyRef}
                                    className="grid content-start gap-4"
                                >
                                    {step === 0 ? (
                                        <SourceKindChooser
                                            kinds={kinds}
                                            choose={(item) => {
                                                if (item !== kind) {
                                                    resetCheck('');
                                                }
                                                setKind(item);
                                                setStep(1);
                                            }}
                                        />
                                    ) : null}
                                    {step === 1 ? (
                                        <SourceAccessFields
                                            kind={kind}
                                            location={location}
                                            locationField={locationField}
                                            isBusy={isBusy}
                                            isLocationLocked={Boolean(
                                                reconnect,
                                            )}
                                            errors={access.errors}
                                            canManageGitCredentials={
                                                options.canManageGitCredentials
                                            }
                                            connectionHost={connectionHost}
                                            connectionOwner={connectionOwner}
                                            secret={secret}
                                            username={username}
                                            expiresAt={expiresAt}
                                            checked={checked}
                                            failure={failure}
                                            onLocationChange={resetCheck}
                                            onPaste={(pasted) => {
                                                resetCheck(pasted);
                                                check(pasted, false);
                                            }}
                                            onSecretChange={setSecret}
                                            onUsernameChange={setUsername}
                                            onExpiryChange={(date) =>
                                                setExpiresAt(date ?? '')
                                            }
                                        />
                                    ) : null}
                                    {step === 2 ? (
                                        <>
                                            <SourceReviewScope
                                                form={form}
                                                picker={options.scopePicker}
                                                created={createdScopes}
                                                onCreate={(option) =>
                                                    setCreatedScopes(
                                                        (current) => [
                                                            ...current,
                                                            option,
                                                        ],
                                                    )
                                                }
                                            />
                                            <SourceOnboardingFields
                                                form={form}
                                                options={{
                                                    ...options,
                                                    scopeType:
                                                        form.data.scope_type,
                                                }}
                                                declaredTrust={
                                                    checked?.declaredTrust ??
                                                    null
                                                }
                                                nameRef={reviewFields}
                                            />
                                        </>
                                    ) : null}
                                </DrawerBody>
                                <SourceWizardFooter
                                    step={step}
                                    shouldSkipChoice={kinds.length === 1}
                                    isReconnect={Boolean(reconnect)}
                                    isBusy={isBusy}
                                    hasChecked={checked !== null}
                                    isChecking={access.processing}
                                    isSaving={form.processing}
                                    hasLocation={location.trim() !== ''}
                                    canCheckRepository={
                                        !connectionHost ||
                                        options.canManageGitCredentials
                                    }
                                    goBack={() => setStep(step - 1)}
                                    continueReview={review}
                                    close={close}
                                />
                            </form>
                            <SourceStepUpDialog
                                form={form}
                                {...creation.dialog}
                            />
                        </DrawerContent>
                    </Drawer>
                );
            }}
        </UnsavedChangesGuard>
    );
}

/**
 * Describes the current step in the drawer header. Finished steps go back
 * like the Back button, keeping what was entered; the choice step is left out
 * when there is only one kind of source.
 */
function SourceWizardHeader({
    step,
    shouldSkipChoice,
    isReconnect,
    onStepSelect,
}: {
    step: number;
    shouldSkipChoice: boolean;
    isReconnect: boolean;
    onStepSelect?: (step: number) => void;
}) {
    const { t } = useTranslation();
    const firstShownStep = shouldSkipChoice ? 1 : 0;

    return (
        <DrawerHeader>
            <DrawerTitle>
                {t(
                    isReconnect
                        ? 'brain.sources.firstSync.reconnect'
                        : 'brain.sources.addSource',
                )}
            </DrawerTitle>
            <DrawerDescription>
                {t(`brain.sources.wizard.steps.${STEPS[step]}.description`)}
            </DrawerDescription>
            {isReconnect ? null : (
                <Stepper
                    className="pt-2"
                    aria-label={t('brain.sources.wizard.stepsLabel')}
                    steps={STEPS.slice(firstShownStep).map((item) => ({
                        id: item,
                        title: t(`brain.sources.wizard.steps.${item}.title`),
                    }))}
                    currentStepIndex={step - firstShownStep}
                    onStepSelect={
                        onStepSelect
                            ? (stepIndex) =>
                                  onStepSelect(stepIndex + firstShownStep)
                            : undefined
                    }
                />
            )}
        </DrawerHeader>
    );
}

/** Keeps the active step's primary and back actions visible while its contents scroll. */
function SourceWizardFooter({
    step,
    shouldSkipChoice,
    isReconnect,
    isBusy,
    hasChecked,
    isChecking,
    isSaving,
    hasLocation,
    canCheckRepository,
    goBack,
    continueReview,
    close,
}: {
    step: number;
    shouldSkipChoice: boolean;
    isReconnect: boolean;
    isBusy: boolean;
    hasChecked: boolean;
    isChecking: boolean;
    isSaving: boolean;
    hasLocation: boolean;
    canCheckRepository: boolean;
    goBack: () => void;
    continueReview: () => void;
    close: () => void;
}) {
    const { t } = useTranslation();

    return (
        <DrawerFooter>
            {step === 2 ? (
                <p className="mb-1 text-sm text-muted-foreground">
                    {t('brain.sources.wizard.submitHelp')}
                </p>
            ) : null}
            <div className="flex justify-end gap-2">
                {!isReconnect && step > (shouldSkipChoice ? 1 : 0) ? (
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isBusy}
                        onClick={goBack}
                    >
                        {t('brain.sources.wizard.back')}
                    </Button>
                ) : (
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isBusy}
                        onClick={close}
                    >
                        {t('common.cancel')}
                    </Button>
                )}
                {step === 1 && hasChecked ? (
                    <Button
                        type="button"
                        disabled={isBusy}
                        onClick={continueReview}
                    >
                        {t(
                            isReconnect
                                ? 'brain.sources.firstSync.reconnect'
                                : 'brain.sources.wizard.continue',
                        )}
                    </Button>
                ) : null}
                {step === 1 && !hasChecked && canCheckRepository ? (
                    <Button type="submit" disabled={isBusy || !hasLocation}>
                        {isChecking ? <Spinner aria-hidden="true" /> : null}
                        {t(
                            isChecking
                                ? 'brain.sources.wizard.checking'
                                : 'brain.sources.wizard.check',
                        )}
                    </Button>
                ) : null}
                {step === 2 ? (
                    <Button type="submit" disabled={isBusy}>
                        {isSaving ? <Spinner aria-hidden="true" /> : null}
                        {t('brain.sources.addSource')}
                    </Button>
                ) : null}
            </div>
        </DrawerFooter>
    );
}

/** Offers only the source kinds configured for this instance and actor. */
function SourceKindChooser({
    kinds,
    choose,
}: {
    kinds: SourceKind[];
    choose: (kind: SourceKind) => void;
}) {
    const { t } = useTranslation();

    return kinds.map((kind) => {
        const Icon = KINDS[kind];

        return (
            <Button
                key={kind}
                type="button"
                variant="outline"
                className="h-auto min-h-12 justify-start p-3"
                onClick={() => choose(kind)}
            >
                <Icon aria-hidden="true" />
                <span className="grid gap-1 text-start">
                    <span>{t(`brain.sources.wizard.kinds.${kind}.title`)}</span>
                    <span className="text-xs whitespace-normal text-muted-foreground">
                        {t(`brain.sources.wizard.kinds.${kind}.description`)}
                    </span>
                </span>
            </Button>
        );
    });
}
