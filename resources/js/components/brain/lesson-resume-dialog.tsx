import { useForm } from '@inertiajs/react';
import { Play } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { LessonCheckChoice } from '@/components/brain/lesson-check-choice';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';
import { update } from '@/routes/review/proposals/lesson';

/** Approves the lesson again, with the answer about checks a reviewer must give, and resumes recall. */
export function LessonResumeDialog({
    proposalId,
    reviewHash,
}: {
    proposalId: string;
    reviewHash: string;
}) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const dialogForm = useRef<HTMLFormElement>(null);
    const form = useForm({
        is_suspended: false,
        lesson_review_hash: '',
        is_lesson_removing_check: null as boolean | null,
        note: '',
    });
    const isRemovingCheck = form.data.is_lesson_removing_check;
    const isIncomplete =
        isRemovingCheck === null || (isRemovingCheck && !form.data.note.trim());

    useFocusFirstInvalid(form.errors, {
        rootRef: dialogForm,
        summary: t('a11y.fixHighlightedFields'),
        isProcessing: form.processing,
        isEnabled: isOpen,
        waitUntil: () =>
            document.querySelector('[role="alertdialog"]') === null,
    });

    const changeOpen = (open: boolean): void => {
        if (form.processing) {
            return;
        }

        setIsOpen(open);
        form.reset();
        form.clearErrors();
    };

    const submit = (): void => {
        form.transform((data) => ({
            ...data,
            lesson_review_hash: reviewHash,
            note: data.is_lesson_removing_check ? data.note.trim() : null,
        }));
        form.submit(update(proposalId), { preserveScroll: true });
    };

    return (
        <Dialog open={isOpen} onOpenChange={changeOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="primary-outline">
                    <Play aria-hidden="true" />
                    {t('brain.proposals.lesson.resume.open')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form
                    ref={dialogForm}
                    noValidate
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (!isIncomplete) {
                            submit();
                        }
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('brain.proposals.lesson.resume.open')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('brain.proposals.lesson.resume.description')}
                        </DialogDescription>
                    </DialogHeader>
                    <FieldGroup className="gap-6">
                        <p className="text-sm text-muted-foreground">
                            {t('common.requiredHint')}
                        </p>
                        <LessonCheckChoice
                            value={isRemovingCheck}
                            onChange={(value) =>
                                form.setData('is_lesson_removing_check', value)
                            }
                            error={form.errors.is_lesson_removing_check}
                        />
                        {isRemovingCheck ? (
                            <Field
                                data-invalid={
                                    form.errors.note ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="lesson_resume_reason">
                                    {t('brain.proposals.lesson.reviewReason')} *
                                </FieldLabel>
                                <Textarea
                                    id="lesson_resume_reason"
                                    value={form.data.note}
                                    onChange={(event) =>
                                        form.setData('note', event.target.value)
                                    }
                                    required
                                    maxLength={2000}
                                    aria-invalid={Boolean(form.errors.note)}
                                    aria-describedby={
                                        form.errors.note
                                            ? 'lesson-resume-reason-error'
                                            : undefined
                                    }
                                />
                                <FieldError id="lesson-resume-reason-error">
                                    {form.errors.note}
                                </FieldError>
                            </Field>
                        ) : null}
                        <FieldError>
                            {form.errors.lesson_review_hash}
                        </FieldError>
                    </FieldGroup>
                    <DialogFooter>
                        <FormFooterActions
                            primaryLabel={t(
                                'brain.proposals.lesson.resumeRecall',
                            )}
                            isProcessing={form.processing}
                            isPrimaryDisabled={isIncomplete}
                            onCancel={() => changeOpen(false)}
                        />
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
