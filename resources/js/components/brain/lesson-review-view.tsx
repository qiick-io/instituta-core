import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { update } from '@/routes/review/proposals/lesson';

export type LessonReview = {
    activity_type: string;
    outcome_kind: 'mistake' | 'success';
    situation: string;
    what_happened: string;
    takeaway: string;
    scope: { product_id: string };
    expires_at: string;
    evidence: { item_id: string; revision_id: string; anchor?: string }[];
    review_hash?: string;
};

export function LessonCheckChoice({
    value,
    onChange,
}: {
    value: boolean | null;
    onChange: (value: boolean | null) => void;
}) {
    const { t } = useTranslation();

    return (
        <Field>
            <FieldLabel htmlFor="lesson_check">
                {t('brain.proposals.lesson.removesCheck')}
            </FieldLabel>
            <select
                id="lesson_check"
                className="rounded-md border bg-background p-2 text-sm"
                value={value === null ? '' : String(value)}
                onChange={(event) => {
                    const selected = event.target.value;
                    onChange(selected === '' ? null : selected === 'true');
                }}
            >
                <option value="">
                    {t('brain.proposals.lesson.chooseCheck')}
                </option>
                <option value="false">
                    {t('brain.proposals.lesson.keepsChecks')}
                </option>
                <option value="true">
                    {t('brain.proposals.lesson.removesChecks')}
                </option>
            </select>
        </Field>
    );
}

/** Shows the exact lesson fields as evidence for human review. */
export function LessonReviewView({
    lesson,
    proposalId,
    recallStatus,
}: {
    lesson: LessonReview;
    proposalId: string;
    recallStatus: 'available' | 'suspended' | null;
}) {
    const { t } = useTranslation();
    const [isRemovingCheck, setIsRemovingCheck] = useState<boolean | null>(
        null,
    );
    const [reason, setReason] = useState('');
    const isResuming = recallStatus === 'suspended';

    return (
        <section
            className="space-y-2"
            aria-label={t('brain.proposals.lesson.review')}
        >
            <h2 className="text-sm font-medium">
                {t('brain.proposals.lesson.review')}
            </h2>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.evidence')}
            </p>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.processHint')}
            </p>
            <dl className="space-y-3 text-sm">
                <div>
                    <dt>{t('brain.proposals.lesson.activity')}</dt>
                    <dd>
                        {t(
                            `brain.proposals.lesson.activities.${lesson.activity_type}`,
                        )}
                    </dd>
                </div>
                <div>
                    <dt>{t('brain.proposals.lesson.outcome')}</dt>
                    <dd>
                        {t(
                            `brain.proposals.lesson.outcomes.${lesson.outcome_kind}`,
                        )}
                    </dd>
                </div>
                <div>
                    <dt>{t('brain.proposals.lesson.product')}</dt>
                    <dd>{lesson.scope.product_id}</dd>
                </div>
                <div>
                    <dt>{t('brain.proposals.lesson.expiry')}</dt>
                    <dd>
                        <time dateTime={lesson.expires_at}>
                            {lesson.expires_at}
                        </time>
                    </dd>
                </div>
                <div>
                    <dt>{t('brain.proposals.lesson.situation')}</dt>
                    <dd>
                        <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                            {lesson.situation}
                        </blockquote>
                    </dd>
                </div>
                <div>
                    <dt>{t('brain.proposals.lesson.whatHappened')}</dt>
                    <dd>
                        <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                            {lesson.what_happened}
                        </blockquote>
                    </dd>
                </div>
                <div>
                    <dt>{t('brain.proposals.lesson.recall')}</dt>
                    <dd>
                        <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                            {lesson.takeaway}
                        </blockquote>
                    </dd>
                </div>
            </dl>
            <details className="text-sm">
                <summary className="cursor-pointer">
                    {t('brain.proposals.lesson.taskRecords')}
                </summary>
                <ul className="space-y-2 py-2">
                    {lesson.evidence.map((reference) => (
                        <li
                            key={reference.item_id}
                            className="font-mono text-xs break-all"
                        >
                            {reference.item_id} · {reference.revision_id}
                            {reference.anchor ? ` · ${reference.anchor}` : ''}
                        </li>
                    ))}
                </ul>
            </details>
            {recallStatus === 'suspended' ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('brain.proposals.lesson.recallSuspended')}
                </p>
            ) : null}
            {recallStatus !== null ? (
                <Form
                    action={update(proposalId)}
                    transform={() => ({
                        is_suspended: recallStatus === 'available',
                        lesson_review_hash: isResuming
                            ? lesson.review_hash
                            : undefined,
                        is_lesson_removing_check: isResuming
                            ? isRemovingCheck
                            : undefined,
                        note: isResuming && reason.trim() ? reason : undefined,
                    })}
                >
                    {({ processing, errors }) => (
                        <>
                            {isResuming ? (
                                <div className="mb-3 max-w-md space-y-3">
                                    <LessonCheckChoice
                                        value={isRemovingCheck}
                                        onChange={setIsRemovingCheck}
                                    />
                                    {isRemovingCheck ? (
                                        <Field>
                                            <FieldLabel htmlFor="lesson_resume_reason">
                                                {t(
                                                    'brain.proposals.lesson.reviewReason',
                                                )}
                                            </FieldLabel>
                                            <Textarea
                                                id="lesson_resume_reason"
                                                value={reason}
                                                onChange={(event) =>
                                                    setReason(
                                                        event.target.value,
                                                    )
                                                }
                                                maxLength={2000}
                                            />
                                        </Field>
                                    ) : null}
                                </div>
                            ) : null}
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={
                                    processing ||
                                    (isResuming &&
                                        (!lesson.review_hash ||
                                            isRemovingCheck === null ||
                                            (isRemovingCheck &&
                                                !reason.trim())))
                                }
                            >
                                {recallStatus === 'suspended'
                                    ? t('brain.proposals.lesson.resumeRecall')
                                    : t('brain.proposals.lesson.suspendRecall')}
                            </Button>
                            <FieldError
                                errors={
                                    errors.lesson_review_hash
                                        ? [
                                              {
                                                  message:
                                                      errors.lesson_review_hash,
                                              },
                                          ]
                                        : []
                                }
                            />
                        </>
                    )}
                </Form>
            ) : null}
        </section>
    );
}
