import { Check, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { LessonCheckChoice } from '@/components/brain/lesson-check-choice';
import { Button } from '@/components/ui/button';
import { Field, FieldLabel } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';

export function ProposalDecisionActions({
    isApprovingLesson,
    isApproveDisabled,
    isDiscardOnly,
    decide,
}: {
    isApprovingLesson: boolean;
    isApproveDisabled: boolean;
    isDiscardOnly: boolean;
    decide: (status: 'accepted' | 'rejected') => void;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Button
                type="button"
                variant="outline"
                className="text-destructive hover:text-destructive"
                onClick={() => decide('rejected')}
            >
                <X />
                {t('brain.proposals.reject')}
            </Button>
            {!isDiscardOnly ? (
                <Button
                    type="button"
                    disabled={isApproveDisabled}
                    onClick={() => decide('accepted')}
                >
                    <Check />
                    {t(
                        isApprovingLesson
                            ? 'brain.proposals.lesson.approve'
                            : 'brain.proposals.accept',
                    )}
                </Button>
            ) : null}
        </>
    );
}

export function ProposalDecisionFields({
    isApprovingLesson,
    isRemovingCheck,
    setIsRemovingCheck,
    decisionNote,
    setDecisionNote,
}: {
    isApprovingLesson: boolean;
    isRemovingCheck: boolean | null;
    setIsRemovingCheck: (value: boolean | null) => void;
    decisionNote: string;
    setDecisionNote: (value: string) => void;
}) {
    const { t } = useTranslation();
    const isReasonRequired = isApprovingLesson && isRemovingCheck === true;

    return (
        <div className="space-y-3">
            {isApprovingLesson ? (
                <LessonCheckChoice
                    value={isRemovingCheck}
                    onChange={setIsRemovingCheck}
                />
            ) : null}
            <Field>
                <FieldLabel htmlFor="decision_note">
                    {isReasonRequired
                        ? `${t('brain.proposals.lesson.reviewReason')} *`
                        : t('brain.proposals.fieldDecisionNote')}
                </FieldLabel>
                <Textarea
                    id="decision_note"
                    value={decisionNote}
                    onChange={(event) => setDecisionNote(event.target.value)}
                    rows={3}
                    maxLength={2000}
                    aria-required={isReasonRequired}
                    placeholder={
                        isReasonRequired
                            ? undefined
                            : t('brain.proposals.decisionNotePlaceholder')
                    }
                />
            </Field>
        </div>
    );
}
