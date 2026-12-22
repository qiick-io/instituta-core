import { Form } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { update } from '@/routes/review/proposals/lesson';

export type LessonReview = {
    activity_type: string;
    outcome_kind: 'mistake' | 'success';
    situation: string;
    what_happened: string;
    takeaway: string;
    scope: { product_id: string };
    expires_at: string;
    review_hash?: string;
};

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
                        lesson_review_hash:
                            recallStatus === 'suspended'
                                ? lesson.review_hash
                                : undefined,
                    })}
                >
                    {({ processing, errors }) => (
                        <>
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={processing}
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
