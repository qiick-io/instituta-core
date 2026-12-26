import { Form, useForm } from '@inertiajs/react';
import { CircleCheck } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ExternalLink } from '@/components/external-link';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Button } from '@/components/ui/button';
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
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { formatDateTime } from '@/lib/format';
import { store } from '@/routes/review/proposals';
import { end } from '@/routes/review/proposals/lesson';

export type LessonEnding = {
    ending: 'promoted_to_rule' | 'fixed_at_source';
    ended_at: string;
    note: string | null;
    is_sole_reviewer: boolean;
    /** Readers who cannot read the rule still receive the lesson. */
    is_closed_by_sync: boolean;
    reference: { title: string; href: string } | null;
};

export type LessonEndingOptions = {
    cases: { id: string; title: string; href: string }[];
    /** The newest task in which an agent reported that the lesson helped. */
    better_result: { id: string; title: string; href: string } | null;
    min_cases: number;
    needs_two_operators: boolean;
};

type Decision = LessonEnding['ending'] | 'contradicts_rule';

type EndingForm = {
    decision: Decision | '';
    reference: string;
    case_ids: string[];
    improvement_ref: string;
    is_verified: boolean;
    note: string;
};

const DECISIONS: Decision[] = [
    'fixed_at_source',
    'promoted_to_rule',
    'contradicts_rule',
];

/** The review list links here with the ending the person chose there. */
function endingFromUrl(): Decision | '' {
    const ending =
        typeof window === 'undefined'
            ? null
            : new URLSearchParams(window.location.search).get('ending');

    return DECISIONS.find((decision) => decision === ending) ?? '';
}

/** How a closed lesson ended, with a link to what replaced it. */
export function LessonEndingView({ ending }: { ending: LessonEnding }) {
    const { t } = useTranslation();

    return (
        <section
            className="space-y-2 text-sm"
            aria-label={t('brain.proposals.lesson.ending.title')}
        >
            <p role="status">
                {t(`brain.proposals.lesson.ending.ended.${ending.ending}`)}{' '}
                <time dateTime={ending.ended_at}>
                    {formatDateTime(ending.ended_at)}
                </time>
            </p>
            {ending.reference ? (
                <p>
                    <ExternalLink
                        className="text-foreground underline"
                        href={ending.reference.href}
                    >
                        {ending.reference.title}
                    </ExternalLink>
                </p>
            ) : null}
            {ending.note ? (
                <p className="wrap-anywhere whitespace-pre-wrap">
                    {ending.note}
                </p>
            ) : null}
            {ending.is_closed_by_sync ? (
                <p className="text-xs text-muted-foreground">
                    {t('brain.proposals.lesson.ending.closedBySync')}
                </p>
            ) : null}
            {ending.is_sole_reviewer ? (
                <p className="text-xs text-muted-foreground">
                    {t('brain.proposals.lesson.ending.soleReviewer')}
                </p>
            ) : null}
        </section>
    );
}

/** The cases a reviewer checked and the one better result that together justify a rule. */
function PromotionFields({
    form,
    options,
}: {
    form: ReturnType<typeof useForm<EndingForm>>;
    options: LessonEndingOptions;
}) {
    const { t } = useTranslation();
    const { data, setData, errors } = form;

    return (
        <>
            <FieldSet data-invalid={errors.case_ids ? true : undefined}>
                <FieldLegend variant="label">
                    {t('brain.proposals.lesson.ending.cases', {
                        count: options.min_cases,
                    })}
                </FieldLegend>
                <FieldDescription>
                    {options.cases.length < options.min_cases
                        ? t('brain.proposals.lesson.ending.tooFewCases', {
                              count: options.cases.length,
                              needed: options.min_cases,
                          })
                        : t(
                              options.needs_two_operators
                                  ? 'brain.proposals.lesson.ending.twoOperators'
                                  : 'brain.proposals.lesson.ending.soleOwner',
                          )}
                </FieldDescription>
                {options.cases.map((record) => (
                    <Field key={record.id} orientation="horizontal">
                        <Checkbox
                            id={`lesson_case_${record.id}`}
                            checked={data.case_ids.includes(record.id)}
                            onCheckedChange={(checked) =>
                                setData(
                                    'case_ids',
                                    checked === true
                                        ? [...data.case_ids, record.id]
                                        : data.case_ids.filter(
                                              (id) => id !== record.id,
                                          ),
                                )
                            }
                        />
                        <FieldLabel
                            htmlFor={`lesson_case_${record.id}`}
                            className="font-normal"
                        >
                            {record.title}
                        </FieldLabel>
                        <a
                            className="text-sm underline underline-offset-4"
                            href={record.href}
                            target="_blank"
                            rel="noreferrer"
                            aria-label={t(
                                'brain.proposals.lesson.ending.openCaseLabel',
                                { title: record.title },
                            )}
                        >
                            {t('brain.proposals.lesson.ending.openCase')}
                        </a>
                    </Field>
                ))}
                <FieldError id="lesson-cases-error">
                    {errors.case_ids}
                </FieldError>
            </FieldSet>
            <Field data-invalid={errors.improvement_ref ? true : undefined}>
                <FieldLabel htmlFor="lesson_improvement">
                    {t('brain.proposals.lesson.ending.improvement')} *
                </FieldLabel>
                <Input
                    id="lesson_improvement"
                    value={data.improvement_ref}
                    maxLength={1000}
                    required
                    aria-invalid={Boolean(errors.improvement_ref)}
                    aria-describedby={
                        errors.improvement_ref
                            ? 'lesson-improvement-error lesson-improvement-hint'
                            : 'lesson-improvement-hint'
                    }
                    onChange={(event) =>
                        setData('improvement_ref', event.target.value)
                    }
                />
                <FieldDescription id="lesson-improvement-hint">
                    {t('brain.proposals.lesson.ending.improvementHelp')}
                    {options.better_result &&
                    data.improvement_ref === options.better_result.id ? (
                        <>
                            {' '}
                            {t('brain.proposals.lesson.ending.reported')}{' '}
                            <a
                                href={options.better_result.href}
                                target="_blank"
                                rel="noreferrer"
                            >
                                {options.better_result.title}
                            </a>
                        </>
                    ) : null}
                </FieldDescription>
                <FieldError id="lesson-improvement-error">
                    {errors.improvement_ref}
                </FieldError>
            </Field>
            <Field
                orientation="horizontal"
                data-invalid={errors.is_verified ? true : undefined}
            >
                <Checkbox
                    id="lesson_verified"
                    checked={data.is_verified}
                    aria-required="true"
                    aria-invalid={Boolean(errors.is_verified)}
                    aria-describedby={
                        errors.is_verified ? 'lesson-verified-error' : undefined
                    }
                    onCheckedChange={(checked) =>
                        setData('is_verified', checked === true)
                    }
                />
                <FieldContent>
                    <FieldLabel
                        htmlFor="lesson_verified"
                        className="font-normal"
                    >
                        {t('brain.proposals.lesson.ending.verified')} *
                    </FieldLabel>
                    <FieldError id="lesson-verified-error">
                        {errors.is_verified}
                    </FieldError>
                </FieldContent>
            </Field>
        </>
    );
}

/** Lets a reviewer close the lesson or report that it contradicts a rule. */
export function LessonEndingDrawer({
    proposalId,
    options,
}: {
    proposalId: string;
    options: LessonEndingOptions;
}) {
    const { t } = useTranslation();
    const [requested] = useState(endingFromUrl);
    const [isOpen, setIsOpen] = useState(requested !== '');
    const returnFocus = useReturnFocus();
    const drawerBody = useRef<HTMLDivElement>(null);
    const form = useForm<EndingForm>({
        decision: requested,
        reference: '',
        case_ids: [],
        improvement_ref: options.better_result?.id ?? '',
        is_verified: false,
        note: '',
    });
    const { data, processing } = form;
    const isPromotion = data.decision === 'promoted_to_rule';
    const isFix = data.decision === 'fixed_at_source';
    const isIncomplete =
        data.decision === '' ||
        (isFix ? !data.note.trim() : !data.reference.trim()) ||
        (isPromotion &&
            (data.case_ids.length < options.min_cases ||
                !data.improvement_ref.trim() ||
                !data.is_verified));

    useFocusFirstInvalid(form.errors, {
        rootRef: drawerBody,
        summary: t('a11y.fixHighlightedFields'),
        isProcessing: processing,
        isEnabled: isOpen,
        waitUntil: () =>
            document.querySelector('[role="alertdialog"]') === null,
    });

    const close = (): void => {
        setIsOpen(false);
        form.reset();
        form.clearErrors();
    };

    const submit = (): void => {
        form.transform((fields) => ({
            decision: fields.decision,
            reference: fields.reference.trim() || null,
            note: fields.note.trim() || null,
            ...(isPromotion
                ? {
                      case_ids: fields.case_ids,
                      improvement_ref: fields.improvement_ref.trim(),
                      is_verified: fields.is_verified,
                  }
                : {}),
        }));
        form.submit(end(proposalId), {
            preserveScroll: true,
            onSuccess: close,
        });
    };

    return (
        <UnsavedChangesGuard
            isDirty={isOpen && form.isDirty}
            onDiscard={() => form.reset()}
        >
            {(confirmLeave) => {
                const cancel = (): void => {
                    if (!processing) {
                        confirmLeave(close);
                    }
                };

                return (
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setIsOpen(true)}
                        >
                            <CircleCheck aria-hidden="true" />
                            {t('brain.proposals.lesson.ending.title')}
                        </Button>
                        <Drawer
                            direction="right"
                            open={isOpen}
                            onOpenChange={(open) => !open && cancel()}
                        >
                            <DrawerContent
                                className="overflow-clip"
                                onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                                onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                            >
                                <DrawerHeader>
                                    <DrawerTitle>
                                        {t(
                                            'brain.proposals.lesson.ending.title',
                                        )}
                                    </DrawerTitle>
                                    <DrawerDescription>
                                        {t(
                                            'brain.proposals.lesson.ending.description',
                                        )}
                                    </DrawerDescription>
                                </DrawerHeader>
                                <form
                                    className="flex min-h-0 flex-1 flex-col overflow-clip"
                                    noValidate
                                    onSubmit={(event) => {
                                        event.preventDefault();

                                        if (!isIncomplete) {
                                            submit();
                                        }
                                    }}
                                >
                                    <DrawerBody ref={drawerBody}>
                                        <EndingFields
                                            form={form}
                                            options={options}
                                        />
                                    </DrawerBody>
                                    <DrawerFooter>
                                        <FormFooterActions
                                            primaryLabel={
                                                data.decision ===
                                                'contradicts_rule'
                                                    ? t(
                                                          'brain.proposals.lesson.ending.report',
                                                      )
                                                    : t(
                                                          'brain.proposals.lesson.ending.close',
                                                      )
                                            }
                                            isProcessing={processing}
                                            isPrimaryDisabled={isIncomplete}
                                            onCancel={cancel}
                                        />
                                    </DrawerFooter>
                                </form>
                            </DrawerContent>
                        </Drawer>
                    </>
                );
            }}
        </UnsavedChangesGuard>
    );
}

function EndingFields({
    form,
    options,
}: {
    form: ReturnType<typeof useForm<EndingForm>>;
    options: LessonEndingOptions;
}) {
    const { t } = useTranslation();
    const { data, setData, errors } = form;
    const isPromotion = data.decision === 'promoted_to_rule';
    const isFix = data.decision === 'fixed_at_source';

    return (
        <FieldGroup className="gap-6">
            <p className="text-sm text-muted-foreground">
                {t('common.requiredHint')}
            </p>
            <Field data-invalid={errors.decision ? true : undefined}>
                <FieldLabel htmlFor="lesson_ending">
                    {t('brain.proposals.lesson.ending.how')} *
                </FieldLabel>
                <Select
                    value={data.decision}
                    onValueChange={(value) =>
                        setData('decision', value as Decision)
                    }
                    required
                >
                    <SelectTrigger
                        id="lesson_ending"
                        aria-invalid={Boolean(errors.decision)}
                        aria-describedby={
                            errors.decision
                                ? 'lesson-ending-error lesson-ending-hint'
                                : 'lesson-ending-hint'
                        }
                    >
                        <SelectValue
                            placeholder={t(
                                'brain.proposals.lesson.ending.choose',
                            )}
                        />
                    </SelectTrigger>
                    <SelectContent>
                        {DECISIONS.map((decision) => (
                            <SelectItem key={decision} value={decision}>
                                {t(
                                    `brain.proposals.lesson.ending.decisions.${decision}`,
                                )}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <FieldDescription id="lesson-ending-hint">
                    {data.decision
                        ? t(
                              `brain.proposals.lesson.ending.help.${data.decision}`,
                          )
                        : null}
                </FieldDescription>
                <FieldError id="lesson-ending-error">
                    {errors.decision}
                </FieldError>
            </Field>
            {data.decision ? (
                <Field data-invalid={errors.reference ? true : undefined}>
                    <FieldLabel htmlFor="lesson_reference">
                        {isFix
                            ? t('brain.proposals.lesson.ending.correctedEntry')
                            : `${t('brain.proposals.lesson.ending.rule')} *`}
                    </FieldLabel>
                    <Input
                        id="lesson_reference"
                        value={data.reference}
                        maxLength={1000}
                        required={!isFix}
                        aria-invalid={Boolean(errors.reference)}
                        aria-describedby={
                            errors.reference
                                ? 'lesson-reference-error'
                                : undefined
                        }
                        onChange={(event) =>
                            setData('reference', event.target.value)
                        }
                    />
                    <FieldError id="lesson-reference-error">
                        {errors.reference}
                    </FieldError>
                </Field>
            ) : null}
            {isPromotion ? (
                <PromotionFields form={form} options={options} />
            ) : null}
            {isPromotion || isFix ? (
                <Field data-invalid={errors.note ? true : undefined}>
                    <FieldLabel htmlFor="lesson_ending_note">
                        {isFix
                            ? `${t('brain.proposals.lesson.ending.fixNote')} *`
                            : t('brain.proposals.lesson.ending.note')}
                    </FieldLabel>
                    <Textarea
                        id="lesson_ending_note"
                        value={data.note}
                        maxLength={2000}
                        required={isFix}
                        aria-invalid={Boolean(errors.note)}
                        aria-describedby={
                            errors.note ? 'lesson-ending-note-error' : undefined
                        }
                        onChange={(event) =>
                            setData('note', event.target.value)
                        }
                    />
                    <FieldError id="lesson-ending-note-error">
                        {errors.note}
                    </FieldError>
                </Field>
            ) : null}
        </FieldGroup>
    );
}

export type LessonRemoval = {
    source_id: string;
    base_content_hash: string;
    base_revision_id: string;
};

/** Opens a native removal proposal bound to the approved revision. */
export function LessonRemovalForm({
    lessonRemoval,
    proposal,
    onError,
}: {
    lessonRemoval: LessonRemoval;
    proposal: { stable_key: string; path: string; title: string };
    onError: (message: string | undefined) => void;
}) {
    const { t } = useTranslation();

    return (
        <Form
            action={store()}
            transform={() => ({
                ...lessonRemoval,
                action: 'delete',
                stable_key: proposal.stable_key,
                path: proposal.path,
                title: proposal.title,
            })}
            onError={(errors) => onError(Object.values(errors)[0])}
        >
            {({ processing }) => (
                <Button type="submit" variant="outline" disabled={processing}>
                    {t('brain.proposals.lesson.proposeRemoval')}
                </Button>
            )}
        </Form>
    );
}
