import type { InertiaFormProps } from '@inertiajs/react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import OnboardSourceController from '@/actions/App/Http/Controllers/Brain/OnboardSourceController';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import PasswordInput from '@/components/password-input';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import type { SourceReturnTo } from './add-source-drawer';
import type { SourceReview } from './source-onboarding-fields';

/**
 * Submits the review step. A trust raise or personal-data opt-in first opens the
 * step-up dialog; password errors keep it open, other errors close it.
 */
export function useSourceCreation(
    form: InertiaFormProps<SourceReview>,
    returnTo: SourceReturnTo,
    onCreated: () => void,
    onAccessRejected: () => void,
) {
    const [isConfirming, setIsConfirming] = useState(false);
    const needsStepUp =
        form.data.trust_level !== 'untrusted' || form.data.allows_personal_data;

    const create = () => {
        form.transform((payload) => ({
            ...payload,
            return_to: returnTo,
            password: needsStepUp ? payload.password : '',
            // The dialog only confirms after the typed name matches.
            source_name_confirmation:
                payload.trust_level === 'authoritative' ? payload.name : '',
        }));
        form.post(OnboardSourceController.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setIsConfirming(false);
                onCreated();
            },
            onError: (errors) => {
                form.setData('password', '');
                if (!errors.password && !errors.source_name_confirmation) {
                    setIsConfirming(false);
                }
                if (
                    errors.access_receipt ||
                    errors.git_credential_id ||
                    errors.remote_url ||
                    errors.local_path
                ) {
                    onAccessRejected();
                }
            },
        });
    };

    return {
        submit: () => (needsStepUp ? setIsConfirming(true) : create()),
        dialog: {
            open: isConfirming,
            onConfirm: create,
            onCancel: () => {
                setIsConfirming(false);
                form.setData('password', '');
                form.clearErrors('password', 'source_name_confirmation');
            },
        },
    };
}

/**
 * Asks for the current password, and the typed source name for "Rules to follow",
 * only at confirmation time, so the review step never shows step-up fields inline.
 */
export function SourceStepUpDialog({
    form,
    open,
    onCancel,
    onConfirm,
}: {
    form: InertiaFormProps<SourceReview>;
    open: boolean;
    onCancel: () => void;
    onConfirm: () => void;
}) {
    const { t } = useTranslation();
    const passwordId = useId();
    const isAuthoritative = form.data.trust_level === 'authoritative';
    const error =
        form.errors.password ??
        form.errors.source_name_confirmation ??
        undefined;

    return (
        <ConfirmDestructiveDialog
            open={open}
            onOpenChange={(isOpen) => {
                if (!isOpen && !form.processing) {
                    onCancel();
                }
            }}
            title={t('brain.sources.wizard.stepUp.title', {
                name: form.data.name,
            })}
            description={
                <div className="space-y-3">
                    {form.data.trust_level !== 'untrusted' ? (
                        <p>
                            {t('brain.sources.wizard.stepUp.trust', {
                                level: t(
                                    `brain.sources.trust.levels.${form.data.trust_level}`,
                                ),
                            })}{' '}
                            {t(
                                `brain.sources.trust.meanings.${form.data.trust_level}`,
                            )}
                        </p>
                    ) : null}
                    {form.data.allows_personal_data ? (
                        <p>{t('brain.sources.wizard.stepUp.personalData')}</p>
                    ) : null}
                    <Field data-invalid={error ? true : undefined}>
                        <FieldLabel htmlFor={passwordId}>
                            {t('brain.sources.wizard.password')}
                        </FieldLabel>
                        <PasswordInput
                            id={passwordId}
                            name="password"
                            autoComplete="current-password"
                            disabled={form.processing}
                            aria-required="true"
                            aria-invalid={error ? true : undefined}
                            aria-describedby={
                                error ? `${passwordId}-error` : undefined
                            }
                            value={form.data.password}
                            onChange={(event) => {
                                form.setData('password', event.target.value);
                                form.clearErrors(
                                    'password',
                                    'source_name_confirmation',
                                );
                            }}
                        />
                        <FieldError id={`${passwordId}-error`}>
                            {error}
                        </FieldError>
                    </Field>
                </div>
            }
            typedConfirmation={isAuthoritative ? form.data.name : undefined}
            confirmLabel={t('brain.sources.wizard.stepUp.confirm')}
            confirming={form.processing}
            onConfirm={() => {
                if (form.data.password === '') {
                    form.setError(
                        'password',
                        t('brain.sources.trust.passwordRequired'),
                    );

                    return;
                }

                onConfirm();
            }}
        />
    );
}
