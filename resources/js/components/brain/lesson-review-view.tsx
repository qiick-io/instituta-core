import { Form, Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { show } from '@/routes/review/proposals';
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

export type LessonGroup = {
    signal: string | null;
    occurrence_count: number;
    similar: (LessonReview & { proposal_id: string })[];
};

/** The stored lesson text, always quoted. */
function LessonFields({ lesson }: { lesson: LessonReview }) {
    const { t } = useTranslation();

    return (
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
    );
}

/** Similar drafts to read side by side. Each one is opened and decided on its own page. */
function SimilarLessons({ similar }: { similar: LessonGroup['similar'] }) {
    const { t } = useTranslation();

    return (
        <div className="space-y-3 pt-4">
            <h3 className="text-sm font-medium">
                {t('brain.proposals.lesson.similarTitle', {
                    count: similar.length,
                })}
            </h3>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.similarHint')}
            </p>
            <ul className="space-y-3">
                {similar.map((draft) => (
                    <li
                        key={draft.proposal_id}
                        className="space-y-3 rounded-xl border border-sidebar-border/70 p-3 dark:border-sidebar-border"
                    >
                        <LessonFields lesson={draft} />
                        <Button asChild variant="outline" size="sm">
                            <Link
                                href={show(draft.proposal_id)}
                                aria-label={t(
                                    'brain.proposals.lesson.openSimilarLabel',
                                    { takeaway: draft.takeaway },
                                )}
                            >
                                {t('brain.proposals.lesson.openSimilar')}
                            </Link>
                        </Button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Where the draft came from, and the drafts to review in the same session. */
export function LessonGroupView({ group }: { group: LessonGroup }) {
    const { t } = useTranslation();

    return (
        <div className="space-y-2 pt-4">
            {group.signal ? (
                <p className="text-sm">
                    {t('brain.proposals.lesson.draftedFrom', {
                        signal: t(
                            `brain.proposals.lesson.signals.${group.signal}`,
                        ),
                    })}
                </p>
            ) : null}
            {group.occurrence_count > 0 ? (
                <p className="text-xs text-muted-foreground">
                    {t('brain.proposals.lesson.occurrences', {
                        count: group.occurrence_count,
                    })}
                </p>
            ) : null}
            {group.similar.length > 0 ? (
                <SimilarLessons similar={group.similar} />
            ) : null}
        </div>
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
            <LessonFields lesson={lesson} />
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
