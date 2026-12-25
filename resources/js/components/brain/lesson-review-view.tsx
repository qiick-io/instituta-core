import { Form, Link, router } from '@inertiajs/react';
import { Pause } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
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
import { formatDateTime } from '@/lib/format';
import { show, update as decide } from '@/routes/review/proposals';
import { update } from '@/routes/review/proposals/lesson';

export type LessonReview = {
    activity_type: string;
    outcome_kind: 'mistake' | 'success';
    situation: string;
    what_happened: string;
    takeaway: string;
    scope: { product_id: string };
    product_name?: string;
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

/** What agents receive once the lesson is approved, set apart from the rest of its text. */
export function LessonTakeaway({
    id,
    takeaway,
}: {
    id?: string;
    takeaway: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="rounded-lg bg-muted px-3 py-2 text-sm">
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.recall')}
            </p>
            <blockquote
                id={id}
                className="font-medium wrap-anywhere whitespace-pre-wrap"
            >
                {takeaway}
            </blockquote>
        </div>
    );
}

/** The stored lesson text, always quoted. */
function LessonFields({
    lesson,
}: {
    lesson: Omit<LessonReview, 'evidence' | 'review_hash'>;
}) {
    const { t } = useTranslation();
    const facts: [label: string, value: ReactNode][] = [
        [
            t('brain.proposals.lesson.activity'),
            t(`brain.proposals.lesson.activities.${lesson.activity_type}`),
        ],
        [
            t('brain.proposals.lesson.outcome'),
            t(`brain.proposals.lesson.outcomes.${lesson.outcome_kind}`),
        ],
        [
            t('brain.proposals.lesson.product'),
            lesson.product_name ?? lesson.scope.product_id,
        ],
        [
            t('brain.proposals.lesson.expiry'),
            <time key="expiry" dateTime={lesson.expires_at}>
                {formatDateTime(lesson.expires_at)}
            </time>,
        ],
    ];
    const quotes: [label: string, text: string][] = [
        [t('brain.proposals.lesson.situation'), lesson.situation],
        [t('brain.proposals.lesson.whatHappened'), lesson.what_happened],
    ];

    return (
        <div className="space-y-3 text-sm">
            <dl className="grid grid-cols-2 gap-x-4 gap-y-2 lg:grid-cols-4">
                {facts.map(([label, value]) => (
                    <div key={label} className="min-w-0">
                        <dt className="text-xs text-muted-foreground">
                            {label}
                        </dt>
                        <dd className="wrap-anywhere">{value}</dd>
                    </div>
                ))}
            </dl>
            <dl className="grid gap-x-4 gap-y-3 md:grid-cols-2">
                {quotes.map(([label, text]) => (
                    <div key={label} className="min-w-0">
                        <dt className="text-xs text-muted-foreground">
                            {label}
                        </dt>
                        <dd>
                            <blockquote className="wrap-anywhere whitespace-pre-wrap">
                                {text}
                            </blockquote>
                        </dd>
                    </div>
                ))}
            </dl>
        </div>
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
                        <LessonTakeaway takeaway={draft.takeaway} />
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

/** Everything about a lesson except its takeaway, with the records that support it. */
export function LessonDetails({ lesson }: { lesson: LessonReview }) {
    const { t } = useTranslation();

    return (
        <>
            <LessonFields lesson={lesson} />
            {lesson.evidence ? (
                <div className="flex flex-wrap gap-x-3 gap-y-1 text-sm">
                    <p className="text-muted-foreground">
                        {t('brain.proposals.lesson.taskRecords')}
                    </p>
                    <ul className="flex flex-wrap gap-x-3 gap-y-1">
                        {lesson.evidence.map((record) => (
                            <li key={record.href}>
                                <a
                                    className="wrap-anywhere underline underline-offset-4"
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
        </>
    );
}

/** Shows the exact lesson fields as evidence for human review. */
export function LessonReviewView({ lesson }: { lesson: LessonReview }) {
    const { t } = useTranslation();

    return (
        <section
            className="space-y-3"
            aria-label={t('brain.proposals.lesson.review')}
        >
            <h2 className="text-sm font-medium">
                {t('brain.proposals.lesson.review')}
            </h2>
            <LessonTakeaway takeaway={lesson.takeaway} />
            <LessonDetails lesson={lesson} />
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.evidence')}
            </p>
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
