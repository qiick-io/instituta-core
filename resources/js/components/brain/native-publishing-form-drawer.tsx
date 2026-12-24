import { useForm } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import NativePublishingAreasController from '@/actions/App/Http/Controllers/Brain/NativePublishingAreasController';
import NativePublishingRuleController from '@/actions/App/Http/Controllers/Brain/NativePublishingRuleController';
import { PaginatedMultiSelect } from '@/components/admin/paginated-multi-select';
import type { NativePublishingSettingsData } from '@/components/brain/native-publishing-settings';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';
import { useReturnFocus } from '@/hooks/use-return-focus';

const MODES = ['inherit', 'direct', 'publishers', 'always_review'];

function formValues(settings: NativePublishingSettingsData) {
    return {
        mode: settings.mode,
        four_eyes: settings.fourEyes,
        source_override: settings.sourceOverride,
        areas: settings.areas.map((area) => area.id),
    };
}

/** Drawer form for the publishing rule of one scope and what always requires review there. */
export function NativePublishingFormDrawer({
    settings,
    open,
    onClose,
}: {
    settings: NativePublishingSettingsData;
    open: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm(formValues(settings));
    const returnFocus = useReturnFocus();
    const drawerBody = useRef<HTMLDivElement>(null);
    const areasError =
        form.errors.areas ??
        Object.entries(form.errors).find(([field]) =>
            field.startsWith('areas.'),
        )?.[1];

    useFocusFirstInvalid(form.errors, {
        rootRef: drawerBody,
        summary: t('a11y.fixHighlightedFields'),
        isProcessing: form.processing,
        isEnabled: open,
        waitUntil: () =>
            document.querySelector('[role="alertdialog"]') === null,
    });

    useEffect(() => {
        if (!open) {
            return;
        }

        // Fresh objects for data and defaults, so neither shares a reference.
        form.setData(formValues(settings));
        form.setDefaults(formValues(settings));
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- Seed on open only: a background reload must not replace the draft
    }, [open]);

    const submit = (): void => {
        form.transform((data) => ({
            ...data,
            scope_id: settings.scopeId,
            mode: data.mode === 'inherit' ? null : data.mode,
        }));
        form.patch(NativePublishingRuleController.url(), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <UnsavedChangesGuard
            isDirty={open && form.isDirty}
            onDiscard={() => form.reset()}
        >
            {(confirmLeave) => {
                const cancel = (): void => {
                    if (!form.processing) {
                        confirmLeave(onClose);
                    }
                };

                return (
                    <Drawer
                        direction="right"
                        open={open}
                        onOpenChange={(isOpen) => !isOpen && cancel()}
                    >
                        <DrawerContent
                            className="overflow-clip"
                            onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                            onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                        >
                            <DrawerHeader>
                                <DrawerTitle>
                                    {t('brain.proposals.publishing.edit')}
                                </DrawerTitle>
                                <DrawerDescription>
                                    {t(
                                        'brain.proposals.publishing.description',
                                    )}
                                </DrawerDescription>
                            </DrawerHeader>
                            <form
                                className="flex min-h-0 flex-1 flex-col overflow-clip"
                                noValidate
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    submit();
                                }}
                            >
                                <DrawerBody ref={drawerBody}>
                                    <FieldGroup className="gap-6">
                                        {settings.canSetRule ? (
                                            <RuleFields form={form} />
                                        ) : null}
                                        {settings.canSetOverrides ? (
                                            <>
                                                <CheckboxField
                                                    id="publishing_source_override"
                                                    label={t(
                                                        'brain.proposals.publishing.sourceOverride',
                                                    )}
                                                    help={t(
                                                        'brain.proposals.publishing.sourceOverrideHelp',
                                                    )}
                                                    isChecked={
                                                        form.data
                                                            .source_override
                                                    }
                                                    onChange={(isChecked) =>
                                                        form.setData(
                                                            'source_override',
                                                            isChecked,
                                                        )
                                                    }
                                                    error={
                                                        form.errors
                                                            .source_override
                                                    }
                                                />
                                                <Field
                                                    data-invalid={
                                                        areasError
                                                            ? true
                                                            : undefined
                                                    }
                                                >
                                                    <FieldLabel>
                                                        {t(
                                                            'brain.proposals.publishing.areas',
                                                        )}
                                                    </FieldLabel>
                                                    <PaginatedMultiSelect
                                                        fetchUrl={NativePublishingAreasController.url()}
                                                        value={form.data.areas}
                                                        onChange={(areas) =>
                                                            form.setData(
                                                                'areas',
                                                                areas.map(
                                                                    String,
                                                                ),
                                                            )
                                                        }
                                                        initialOptions={
                                                            settings.areas
                                                        }
                                                        placeholder={t(
                                                            'brain.proposals.publishing.areasPlaceholder',
                                                        )}
                                                        aria-label={t(
                                                            'brain.proposals.publishing.areas',
                                                        )}
                                                    />
                                                    <FieldDescription>
                                                        {t(
                                                            'brain.proposals.publishing.areasHelp',
                                                        )}
                                                    </FieldDescription>
                                                    <FieldError>
                                                        {areasError}
                                                    </FieldError>
                                                </Field>
                                            </>
                                        ) : null}
                                    </FieldGroup>
                                </DrawerBody>
                                <DrawerFooter>
                                    <FormFooterActions
                                        primaryLabel={t(
                                            'brain.proposals.publishing.save',
                                        )}
                                        isProcessing={form.processing}
                                        onCancel={cancel}
                                    />
                                </DrawerFooter>
                            </form>
                        </DrawerContent>
                    </Drawer>
                );
            }}
        </UnsavedChangesGuard>
    );
}

function RuleFields({
    form,
}: {
    form: ReturnType<typeof useForm<ReturnType<typeof formValues>>>;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Field data-invalid={form.errors.mode ? true : undefined}>
                <FieldLabel htmlFor="publishing_mode">
                    {t('brain.proposals.publishing.rule')}
                </FieldLabel>
                <Select
                    value={form.data.mode}
                    onValueChange={(mode) => form.setData('mode', mode)}
                >
                    <SelectTrigger
                        id="publishing_mode"
                        aria-invalid={Boolean(form.errors.mode)}
                        aria-describedby={
                            form.errors.mode
                                ? 'publishing-mode-error publishing-mode-hint'
                                : 'publishing-mode-hint'
                        }
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {MODES.map((mode) => (
                            <SelectItem key={mode} value={mode}>
                                {t(`brain.proposals.publishing.mode.${mode}`)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <FieldDescription id="publishing-mode-hint">
                    {t(`brain.proposals.publishing.modeHelp.${form.data.mode}`)}
                </FieldDescription>
                <FieldError id="publishing-mode-error">
                    {form.errors.mode}
                </FieldError>
            </Field>
            {form.data.mode === 'always_review' ? (
                <CheckboxField
                    id="publishing_four_eyes"
                    label={t('brain.proposals.publishing.fourEyes')}
                    help={t('brain.proposals.publishing.fourEyesHelp')}
                    isChecked={form.data.four_eyes}
                    onChange={(isChecked) =>
                        form.setData('four_eyes', isChecked)
                    }
                    error={form.errors.four_eyes}
                />
            ) : null}
        </>
    );
}

function CheckboxField({
    id,
    label,
    help,
    isChecked,
    onChange,
    error,
}: {
    id: string;
    label: string;
    help: string;
    isChecked: boolean;
    onChange: (isChecked: boolean) => void;
    error?: string;
}) {
    return (
        <Field orientation="horizontal" data-invalid={error ? true : undefined}>
            <Checkbox
                id={id}
                checked={isChecked}
                onCheckedChange={(checked) => onChange(checked === true)}
                aria-invalid={Boolean(error)}
                aria-describedby={
                    error ? `${id}-error ${id}-hint` : `${id}-hint`
                }
            />
            <FieldContent>
                <FieldLabel htmlFor={id}>{label}</FieldLabel>
                <FieldDescription id={`${id}-hint`}>{help}</FieldDescription>
                <FieldError id={`${id}-error`}>{error}</FieldError>
            </FieldContent>
        </Field>
    );
}
