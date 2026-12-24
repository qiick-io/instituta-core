import { Form, Link, router } from '@inertiajs/react';
import { Pause } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    LessonEndingDrawer,
    LessonEndingView,
    type LessonEnding,
    type LessonEndingOptions,
} from '@/components/brain/lesson-ending';
import { LessonResumeDialog } from '@/components/brain/lesson-resume-dialog';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { show, update as decide } from '@/routes/review/proposals';
import { update } from '@/routes/review/proposals/lesson';

export type LessonReview = {
    activity_type: string;
    outcome_kind: 'mistake' | 'success';
    situation: string;
    what_happened: string;
    takeaway: string;
    scope: { product_id: string };
    expires_at: string;
    evidence: { title: string; href: string }[] | null;
    review_hash?: string;
};

export type LessonGroup = {
    signal: string | null;
    occurrence_count: number;
    similar: (Omit<LessonReview, 'evidence' | 'review_hash'> & {
        proposal_id: string;
    })[];
    published: PublishedLesson[];
};

type PublishedLesson = Pick<LessonReview, 'situation' | 'takeaway'> & {
    id: string;
};

/** The stored lesson text, always quoted. */
function LessonFields({
    lesson,
}: {
    lesson: Omit<LessonReview, 'evidence' | 'review_hash'>;
}) {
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

/** Published lessons this draft may repeat. Choosing one rejects the draft and keeps its tasks. */
function RepeatedLessons({
    proposalId,
    published,
}: {
    proposalId: string;
    published: PublishedLesson[];
}) {
    const { t } = useTranslation();
    const [error, setError] = useState<string>();

    return (
        <div className="space-y-3 pt-4">
            <h3 className="text-sm font-medium">
                {t('brain.proposals.lesson.repeats.title')}
            </h3>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.repeats.hint')}
            </p>
            <ul className="space-y-3">
                {published.map((lesson) => (
                    <li
                        key={lesson.id}
                        className="space-y-3 rounded-xl border border-sidebar-border/70 p-3 text-sm dark:border-sidebar-border"
                    >
                        <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                            {lesson.situation}
                        </blockquote>
                        <blockquote className="border-s-2 ps-3 wrap-anywhere whitespace-pre-wrap">
                            {lesson.takeaway}
                        </blockquote>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            aria-label={t(
                                'brain.proposals.lesson.repeats.countLabel',
                                { takeaway: lesson.takeaway },
                            )}
                            onClick={() =>
                                router.patch(
                                    decide.url(proposalId),
                                    {
                                        status: 'rejected',
                                        repeated_lesson_id: lesson.id,
                                    },
                                    {
                                        onError: (errors) =>
                                            setError(Object.values(errors)[0]),
                                    },
                                )
                            }
                        >
                            {t('brain.proposals.lesson.repeats.count')}
                        </Button>
                    </li>
                ))}
            </ul>
            <FieldError>{error}</FieldError>
        </div>
    );
}

/** Where the draft came from, and the drafts to review in the same session. */
function LessonGroupView({
    proposalId,
    group,
}: {
    proposalId: string;
    group: LessonGroup;
}) {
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
            {group.published.length > 0 ? (
                <RepeatedLessons
                    proposalId={proposalId}
                    published={group.published}
                />
            ) : null}
        </div>
    );
}

/** Shows the exact lesson fields as evidence for human review. */
export function LessonReviewView({ lesson }: { lesson: LessonReview }) {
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
            {lesson.evidence ? (
                <div className="space-y-1 text-sm">
                    <p className="font-medium">
                        {t('brain.proposals.lesson.taskRecords')}
                    </p>
                    <ul className="space-y-1">
                        {lesson.evidence.map((record) => (
                            <li key={record.href}>
                                <a
                                    className="underline underline-offset-4"
                                    href={record.href}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    {record.title}
                                </a>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </section>
    );
}

export type LessonRecallStatus =
    | 'available'
    | 'disabled'
    | 'ended'
    | 'expired'
    | 'legacy'
    | 'suspended'
    | 'needs_review'
    | 'evidence_unavailable';

/** The recall state in words. */
function LessonRecallMessage({
    recallStatus,
}: {
    recallStatus: Exclude<LessonRecallStatus, 'ended'>;
}) {
    const { t } = useTranslation();
    const messages: Record<typeof recallStatus, string> = {
        available: t('brain.proposals.lesson.recallAvailable'),
        disabled: t('brain.proposals.lesson.recallDisabled'),
        expired: t('brain.proposals.lesson.recallExpired'),
        legacy: t('brain.proposals.lesson.recallLegacy'),
        suspended: t('brain.proposals.lesson.recallSuspended'),
        needs_review: t('brain.proposals.lesson.recallNeedsReview'),
        evidence_unavailable: t(
            'brain.proposals.lesson.recallEvidenceUnavailable',
        ),
    };

    return (
        <p className="text-sm text-muted-foreground" role="status">
            {messages[recallStatus]}
        </p>
    );
}

function LessonSuspendForm({ proposalId }: { proposalId: string }) {
    const { t } = useTranslation();

    return (
        <Form
            action={update(proposalId)}
            transform={() => ({ is_suspended: true })}
        >
            {({ processing }) => (
                <Button
                    type="submit"
                    variant="primary-outline"
                    disabled={processing}
                >
                    <Pause aria-hidden="true" />
                    {t('brain.proposals.lesson.suspendRecall')}
                </Button>
            )}
        </Form>
    );
}

export function LessonReviewPanel({
    proposalId,
    lesson,
    isHidden,
    isEvidenceUnavailable,
    recallStatus,
    isSuspended,
    group,
    ending,
    endingOptions,
}: {
    proposalId: string;
    lesson: LessonReview | null;
    isHidden: boolean;
    isEvidenceUnavailable: boolean;
    recallStatus: LessonRecallStatus | null;
    isSuspended: boolean;
    group: LessonGroup | null;
    ending: LessonEnding | null;
    endingOptions: LessonEndingOptions | null;
}) {
    const { t } = useTranslation();
    const hasRecall = recallStatus !== null && recallStatus !== 'ended';

    return (
        <div className="mt-6 space-y-3">
            {isHidden ? (
                <p className="text-sm text-muted-foreground">
                    {t('brain.proposals.lesson.hidden')}
                </p>
            ) : null}
            {isEvidenceUnavailable &&
            recallStatus !== 'ended' &&
            recallStatus !== 'legacy' &&
            recallStatus !== 'evidence_unavailable' ? (
                <p className="text-sm text-muted-foreground" role="status">
                    {t('brain.proposals.lesson.taskRecordsUnavailable')}
                </p>
            ) : null}
            {lesson ? <LessonReviewView lesson={lesson} /> : null}
            {ending ? <LessonEndingView ending={ending} /> : null}
            {hasRecall ? (
                <LessonRecallMessage recallStatus={recallStatus} />
            ) : null}
            <div className="flex flex-wrap gap-2 empty:hidden">
                {hasRecall && !isSuspended ? (
                    <LessonSuspendForm proposalId={proposalId} />
                ) : null}
                {hasRecall && isSuspended && lesson?.review_hash ? (
                    <LessonResumeDialog
                        proposalId={proposalId}
                        reviewHash={lesson.review_hash}
                    />
                ) : null}
                {endingOptions ? (
                    <LessonEndingDrawer
                        proposalId={proposalId}
                        options={endingOptions}
                    />
                ) : null}
            </div>
            {group ? (
                <LessonGroupView proposalId={proposalId} group={group} />
            ) : null}
        </div>
    );
}
