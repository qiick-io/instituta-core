import { Form } from '@inertiajs/react';
import { Pause, ShieldAlert } from 'lucide-react';
import { Fragment } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { CollapsibleSection } from '@/components/collapsible-section';
import {
    LessonEndingDrawer,
    LessonEndingView,
    type LessonEnding,
    type LessonEndingOptions,
} from '@/components/brain/lesson-ending';
import {
    RepeatedLessons,
    SimilarLessons,
} from '@/components/brain/lesson-group';
import { LessonResumeDialog } from '@/components/brain/lesson-resume-dialog';
import {
    LessonAccount,
    LessonFactGrid,
    LessonRecords,
    LessonCases,
    LessonTakeaway,
    useLessonFacts,
    type LessonFact,
    type LessonGroup,
    type LessonReview,
} from '@/components/brain/lesson-review-view';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useIsMobile } from '@/hooks/use-mobile';
import { formatDateTime, formatNumber, formatRelativeTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { update } from '@/routes/review/proposals/lesson';

export type LessonRecallStatus =
    | 'available'
    | 'disabled'
    | 'ended'
    | 'expired'
    | 'legacy'
    | 'suspended'
    | 'needs_review'
    | 'evidence_unavailable';

/** Counts of one published lesson. They name no person and no task. */
export type LessonHistory = {
    approved_at: string | null;
    deliveries: number;
    helped: number;
    repeats: number;
    new_mistakes: number;
};

const RECALL_BADGES: Record<
    LessonRecallStatus,
    ComponentProps<typeof Badge>['variant']
> = {
    available: 'success',
    disabled: 'muted',
    ended: 'muted',
    expired: 'warning',
    legacy: 'warning',
    suspended: 'warning',
    needs_review: 'warning',
    evidence_unavailable: 'warning',
};

/** Whether agents receive the lesson now, which product it is for and how long it lasts. */
export function LessonHeaderFacts({
    lesson,
    recallStatus,
}: {
    lesson: LessonReview | null;
    recallStatus: LessonRecallStatus | null;
}) {
    const { t } = useTranslation();

    return (
        <>
            {recallStatus ? (
                <Badge variant={RECALL_BADGES[recallStatus]}>
                    {t(`brain.proposals.lesson.recallState.${recallStatus}`)}
                </Badge>
            ) : null}
            {lesson ? (
                <p className="flex flex-wrap gap-x-3 text-sm text-muted-foreground">
                    {lesson.product_name ? (
                        <span className="wrap-anywhere">
                            {lesson.product_name}
                        </span>
                    ) : null}
                    <time dateTime={lesson.expires_at}>
                        {t(
                            new Date(lesson.expires_at) > new Date()
                                ? 'brain.proposals.lesson.expiresWhen'
                                : 'brain.proposals.lesson.expiredWhen',
                            { when: formatRelativeTime(lesson.expires_at) },
                        )}
                    </time>
                </p>
            ) : null}
        </>
    );
}

/** What a reviewer can do with a published lesson, in the page header like every decision. The bar scrolls on phones, so recall comes first there. */
export function LessonPublishedActions({
    proposalId,
    reviewHash,
    recallStatus,
    isSuspended,
    endingOptions,
    removal,
}: {
    proposalId: string;
    reviewHash: string | undefined;
    recallStatus: LessonRecallStatus | null;
    isSuspended: boolean;
    endingOptions: LessonEndingOptions | null;
    /** The form that proposes the removal, if this person may. */
    removal: ReactNode;
}) {
    const { t } = useTranslation();
    const isMobile = useIsMobile();
    const hasRecall = recallStatus !== null && recallStatus !== 'ended';

    const recall = (
        <Fragment key="recall">
            {hasRecall && !isSuspended ? (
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
            ) : null}
            {hasRecall && isSuspended && reviewHash ? (
                <LessonResumeDialog
                    proposalId={proposalId}
                    reviewHash={reviewHash}
                />
            ) : null}
        </Fragment>
    );
    const others = (
        <Fragment key="others">
            {removal}
            {endingOptions ? (
                <LessonEndingDrawer
                    proposalId={proposalId}
                    options={endingOptions}
                />
            ) : null}
        </Fragment>
    );

    // Moved in the document, not with CSS, so the keyboard follows what is on screen.
    return isMobile ? [recall, others] : [others, recall];
}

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
        <p className="text-sm" role="status">
            {messages[recallStatus]}
        </p>
    );
}

/** What happened to the lesson since it was proposed. */
function LessonHistorySection({
    createdAt,
    decisionNote,
    recallStatus,
    history,
    ending,
    children,
}: {
    createdAt: string | null;
    decisionNote: string | null;
    recallStatus: LessonRecallStatus | null;
    history: LessonHistory | null;
    ending: LessonEnding | null;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const dates: [label: string, value: string | null | undefined][] = [
        [t('brain.proposals.lesson.history.proposed'), createdAt],
        [t('brain.proposals.lesson.history.approved'), history?.approved_at],
    ];
    const facts: LessonFact[] = dates.flatMap(([label, value]) =>
        value
            ? [
                  [
                      label,
                      <time key={label} dateTime={value}>
                          {formatDateTime(value)}
                      </time>,
                  ] satisfies LessonFact,
              ]
            : [],
    );

    if (history) {
        facts.push(
            [
                t('brain.proposals.lesson.history.deliveries'),
                formatNumber(history.deliveries),
            ],
            [
                t('brain.proposals.lesson.history.helped'),
                formatNumber(history.helped),
            ],
            [
                t('brain.proposals.lesson.history.repeats'),
                formatNumber(history.repeats),
            ],
            [
                t('brain.proposals.lesson.history.newMistakes'),
                formatNumber(history.new_mistakes),
            ],
        );
    }

    return (
        <section
            aria-labelledby="lesson-history"
            className="space-y-3 border-t pt-4"
        >
            <h2 id="lesson-history" className="text-sm font-medium">
                {t('brain.proposals.lesson.history.title')}
            </h2>
            {ending ? <LessonEndingView ending={ending} /> : null}
            {recallStatus && recallStatus !== 'ended' ? (
                <LessonRecallMessage recallStatus={recallStatus} />
            ) : null}
            <LessonFactGrid facts={facts} />
            {decisionNote ? (
                <div className="text-sm">
                    <p className="text-xs text-muted-foreground">
                        {t('brain.proposals.fieldDecisionNote')}
                    </p>
                    <p className="wrap-anywhere whitespace-pre-wrap">
                        {decisionNote}
                    </p>
                </div>
            ) : null}
            <CollapsibleSection
                // The page scroll area would cut the focus ring at its edge.
                className="border-b-0 px-1"
                label={t('brain.proposals.lesson.history.technical')}
            >
                {children}
            </CollapsibleSection>
        </section>
    );
}

/** The review screen of one lesson: what agents receive first, then what supports it, then its history. */
export function LessonReviewPanel({
    proposal,
    proposedBy,
    lesson,
    isHidden,
    isEvidenceUnavailable,
    recallStatus,
    group,
    ending,
    history,
    decision,
    technicalDetails,
}: {
    proposal: {
        id: string;
        created_at: string | null;
        decision_note: string | null;
    };
    proposedBy: ReactNode;
    lesson: LessonReview | null;
    isHidden: boolean;
    isEvidenceUnavailable: boolean;
    recallStatus: LessonRecallStatus | null;
    group: LessonGroup | null;
    ending: LessonEnding | null;
    history: LessonHistory | null;
    /** What the reviewer answers. Absent when there is nothing to decide. */
    decision: ReactNode;
    technicalDetails: ReactNode;
}) {
    const { t } = useTranslation();
    const facts = useLessonFacts(lesson);

    if (group?.signal) {
        facts.push([
            t('brain.proposals.lesson.signal'),
            <span key="signal" className="block first-letter:uppercase">
                {t(`brain.proposals.lesson.signals.${group.signal}`)}
            </span>,
        ]);
    }

    facts.push([t('brain.proposals.fieldProposedBy'), proposedBy]);

    return (
        <div
            className={cn(
                'grid grid-cols-1 gap-6',
                // The last row takes the height a long decision card needs.
                decision &&
                    'xl:grid-cols-[minmax(0,1fr)_20rem] xl:grid-rows-[auto_1fr]',
            )}
        >
            <section
                className="min-w-0 space-y-4"
                aria-label={t('brain.proposals.lesson.review')}
            >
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
                {lesson ? (
                    <>
                        <div className="space-y-2">
                            <LessonTakeaway
                                takeaway={lesson.takeaway}
                                isProminent
                            />
                            <p className="flex gap-1.5 text-xs text-muted-foreground">
                                <ShieldAlert
                                    aria-hidden="true"
                                    className="size-4 shrink-0"
                                />
                                {t('brain.proposals.lesson.evidence')}
                            </p>
                        </div>
                        <LessonAccount lesson={lesson} />
                    </>
                ) : null}
                <LessonFactGrid facts={facts} />
            </section>
            {decision ? (
                <section
                    aria-labelledby="lesson-decision"
                    className="space-y-3 rounded-xl border bg-card p-4 text-card-foreground xl:sticky xl:top-0 xl:col-start-2 xl:row-span-2 xl:row-start-1 xl:self-start"
                >
                    <h2 id="lesson-decision" className="text-sm font-medium">
                        {t('brain.proposals.lesson.decision')}
                    </h2>
                    {decision}
                </section>
            ) : null}
            <div className="min-w-0 space-y-6">
                {lesson?.evidence ? (
                    <section
                        aria-labelledby="lesson-records"
                        className="space-y-2"
                    >
                        <h2 id="lesson-records" className="text-sm font-medium">
                            {t('brain.proposals.lesson.taskRecords')}
                        </h2>
                        <LessonRecords evidence={lesson.evidence} />
                        <LessonCases cases={lesson.cases} />
                        {group && group.occurrence_count > 0 ? (
                            <p className="text-xs text-muted-foreground">
                                {t('brain.proposals.lesson.occurrences', {
                                    count: group.occurrence_count,
                                })}
                            </p>
                        ) : null}
                    </section>
                ) : null}
                {group && group.similar.length > 0 ? (
                    <SimilarLessons similar={group.similar} />
                ) : null}
                {group && group.published.length > 0 ? (
                    <RepeatedLessons
                        proposalId={proposal.id}
                        published={group.published}
                    />
                ) : null}
                <LessonHistorySection
                    createdAt={proposal.created_at}
                    decisionNote={proposal.decision_note}
                    recallStatus={recallStatus}
                    history={history}
                    ending={ending}
                >
                    {technicalDetails}
                </LessonHistorySection>
            </div>
        </div>
    );
}
