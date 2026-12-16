import { ArrowRightLeft } from 'lucide-react';
import { useForm } from '@inertiajs/react';
import { useEffect, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import MoveSourceController from '@/actions/App/Http/Controllers/Brain/MoveSourceController';
import { CollapsibleSection } from '@/components/collapsible-section';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    SourceScopePicker,
    sourceScopeLabel,
    type SourceScopeOptions,
} from './source-scope-picker';

/** Reauthenticate only after choosing the destination and reviewing the access change. */
export function SourceMoveSection({
    source,
    fromScopeId,
    picker,
    disabled,
    canKeepSharing,
    unsavedFieldLabels = [],
    isSaveBlockedByPendingMove = false,
    onPendingDestinationChange,
    onMoved,
}: {
    source: { id: string; name: string };
    fromScopeId: string;
    picker: SourceScopeOptions;
    disabled: boolean;
    canKeepSharing: boolean;
    /** Translated labels of source-form fields that still need saving. */
    unsavedFieldLabels?: string[];
    /** True when Save was pressed while a destination was selected but not reviewed. */
    isSaveBlockedByPendingMove?: boolean;
    /** Notifies the drawer when a move destination is selected but not yet applied. */
    onPendingDestinationChange?: (isPending: boolean) => void;
    onMoved: () => void;
}) {
    const { t } = useTranslation();
    const passwordId = useId();
    const [isConfirming, setIsConfirming] = useState(false);
    const form = useForm({
        from_scope_id: fromScopeId,
        scope_id: '',
        scope_type: '',
        confirmed: true,
        keep_sharing: false,
        password: '',
    });
    const options = picker.options.filter(
        (scope) => scope.type !== 'organisation',
    );
    const from = picker.options.find((scope) => scope.id === fromScopeId);
    const to = options.find(
        (scope) => scope.id === form.data.scope_id && scope.id !== fromScopeId,
    );
    const isPendingDestination = Boolean(to);

    useEffect(() => {
        onPendingDestinationChange?.(isPendingDestination);

        return () => onPendingDestinationChange?.(false);
    }, [isPendingDestination, onPendingDestinationChange]);

    if (!from || !options.some((scope) => scope.id !== fromScopeId)) {
        return null;
    }

    const saveFirstHint =
        unsavedFieldLabels.length > 0
            ? t('brain.sources.scope.saveFirstFields', {
                  fields: unsavedFieldLabels.join(', '),
              })
            : t('brain.sources.scope.saveFirst');

    const confirmMove = () => {
        if (!form.data.password) {
            form.setError(
                'password',
                t('brain.sources.trust.passwordRequired'),
            );

            return;
        }

        form.patch(MoveSourceController.url(source.id), {
            preserveScroll: true,
            onSuccess: () => {
                form.setData('password', '');
                setIsConfirming(false);
                onMoved();
            },
            onError: (errors) => {
                if (!errors.password) {
                    setIsConfirming(false);
                }
            },
            onFinish: () => form.setData('password', ''),
        });
    };

    return (
        <CollapsibleSection
            className="mt-4"
            data-test="source-move-section"
            label={t('brain.sources.scope.moveTitle')}
            hint={disabled ? saveFirstHint : undefined}
        >
            <p className="text-sm text-muted-foreground">
                {t('brain.sources.scope.current', {
                    scope: sourceScopeLabel(picker.organisation, from),
                })}
            </p>
            <SourceScopePicker
                organisation={picker.organisation}
                options={options}
                value={form.data.scope_id}
                onChange={(option) => {
                    form.setData((data) => ({
                        ...data,
                        scope_id: option.id,
                        scope_type: option.type,
                        keep_sharing: false,
                    }));
                    form.clearErrors();
                }}
                error={
                    form.errors.scope_id ??
                    form.errors.scope_type ??
                    form.errors.from_scope_id ??
                    form.errors.keep_sharing
                }
                disabled={disabled || form.processing}
            />
            <Button
                type="button"
                className="justify-self-start"
                variant="primary-outline"
                data-test="source-review-move"
                disabled={disabled || !to || form.processing}
                onClick={() => setIsConfirming(true)}
            >
                <ArrowRightLeft aria-hidden="true" />
                {t('brain.sources.scope.reviewMove')}
            </Button>
            {isSaveBlockedByPendingMove ? (
                <p
                    role="alert"
                    className="text-sm text-destructive"
                    data-test="pending-move-save-blocked"
                >
                    {t('brain.sources.scope.reviewMoveBeforeSave')}
                </p>
            ) : null}
            {to ? (
                <ConfirmDestructiveDialog
                    open={isConfirming}
                    onOpenChange={(open) => {
                        if (!open && !form.processing) {
                            setIsConfirming(false);
                            form.setData('password', '');
                            form.setData('keep_sharing', false);
                            form.clearErrors('password');
                        }
                    }}
                    title={t('brain.sources.scope.confirmTitle', {
                        name: source.name,
                    })}
                    description={
                        <div className="space-y-3">
                            <p>
                                {t('brain.sources.scope.confirmDescription', {
                                    from: sourceScopeLabel(
                                        picker.organisation,
                                        from,
                                    ),
                                    to: sourceScopeLabel(
                                        picker.organisation,
                                        to,
                                    ),
                                })}
                            </p>
                            {canKeepSharing && to.type === 'company' ? (
                                <Field orientation="horizontal">
                                    <Checkbox
                                        id={`${passwordId}-keep-sharing`}
                                        checked={form.data.keep_sharing}
                                        disabled={form.processing}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'keep_sharing',
                                                checked === true,
                                            )
                                        }
                                    />
                                    <FieldLabel
                                        htmlFor={`${passwordId}-keep-sharing`}
                                    >
                                        {t('brain.sources.scope.keepSharing')}
                                    </FieldLabel>
                                </Field>
                            ) : null}
                            <Field
                                data-invalid={
                                    Boolean(form.errors.password) || undefined
                                }
                            >
                                <FieldLabel htmlFor={passwordId}>
                                    {t('brain.sources.wizard.password')}
                                </FieldLabel>
                                <PasswordInput
                                    id={passwordId}
                                    autoComplete="current-password"
                                    disabled={form.processing}
                                    aria-required="true"
                                    aria-invalid={Boolean(form.errors.password)}
                                    aria-describedby={
                                        form.errors.password
                                            ? `${passwordId}-error`
                                            : undefined
                                    }
                                    value={form.data.password}
                                    onChange={(event) => {
                                        form.setData(
                                            'password',
                                            event.target.value,
                                        );
                                        form.clearErrors('password');
                                    }}
                                />
                                <FieldError id={`${passwordId}-error`}>
                                    {form.errors.password}
                                </FieldError>
                            </Field>
                        </div>
                    }
                    confirmLabel={t('brain.sources.scope.confirmMove')}
                    confirming={form.processing}
                    onConfirm={confirmMove}
                />
            ) : null}
        </CollapsibleSection>
    );
}
