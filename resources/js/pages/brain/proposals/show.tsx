import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    LessonRemovalForm,
    type LessonEnding,
    type LessonEndingOptions,
    type LessonRemoval,
} from '@/components/brain/lesson-ending';
import {
    LessonHeaderFacts,
    LessonPublishedActions,
    LessonReviewPanel,
    type LessonHistory,
    type LessonRecallStatus,
} from '@/components/brain/lesson-review-panel';
import type {
    LessonGroup,
    LessonReview,
} from '@/components/brain/lesson-review-view';
import {
    ProposalDecisionActions,
    ProposalDecisionFields,
} from '@/components/brain/proposal-decision';
import { ProposalDiffView } from '@/components/brain/proposal-diff-view';
import type { DiffLine } from '@/components/brain/proposal-diff-view';
import {
    ProposalFacts,
    ProposalIdentity,
    ProposalMaterialisationDetails,
    ProposedBy,
    type ProposalFactsData,
} from '@/components/brain/proposal-facts';
import { ProposalRiskBadge } from '@/components/brain/proposal-summary';
import type { ProposalSummaryData } from '@/components/brain/proposal-summary';
import { ProposalSummarySection } from '@/components/brain/proposal-summary-section';
import {
    DecisionReason,
    type ProposerKeyData,
} from '@/components/brain/review-decision-entry';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import {
    index as proposalsIndex,
    retry as proposalsRetry,
    show as proposalsShow,
    update as proposalsUpdate,
} from '@/routes/review/proposals';
import AppLayout from '@/layouts/app-layout';
import { index as reviewIndex } from '@/routes/review';

type ProposalDetail = ProposalFactsData & {
    id: string;
    status: string;
    action: string;
    title: string;
    body: string | null;
    materialised_commit: string | null;
    created_at: string | null;
    merged_at: string | null;
    overlapping_open_proposals: string[];
    frontmatter_changes: Record<string, unknown> | null;
    citations: ProposalCitation[];
};

type ProposalCitation = {
    id: string;
    title: string;
    path: string;
    anchor: string;
    quote: string | null;
    trust: string;
    publication_method: string;
    has_changed: boolean;
};

type ProposalDiff = {
    current: string | null;
    proposed: string | null;
    is_too_large: boolean;
    lines: DiffLine[];
};

type Props = {
    proposal: ProposalDetail;
    diff: ProposalDiff | null;
    /** Only while the proposal is open. Agent lessons have their own review. */
    summary: ProposalSummaryData | null;
    lesson: LessonReview | null;
    isLessonEvidenceUnavailable: boolean;
    lessonRecallStatus: LessonRecallStatus | null;
    isLessonSuspended: boolean;
    lessonGroup: LessonGroup | null;
    lessonEnding: LessonEnding | null;
    lessonHistory: LessonHistory | null;
    lessonEndingOptions: LessonEndingOptions | null;
    lessonRemoval: LessonRemoval | null;
    canDecide: boolean;
    /** Why this person can reject the lesson but not approve it. */
    lessonApprovalBlock: string | null;
    proposerRefusal: {
        block: string;
        key: ProposerKeyData | null;
    } | null;
    isLessonHidden: boolean;
    retryAttempt: number | null;
};

/** The quotes the server checked for a draft made from a gap. */
function ProposalCitations({ citations }: { citations: ProposalCitation[] }) {
    const { t } = useTranslation();

    return (
        <section
            aria-labelledby="proposal-citations"
            className="mt-6 space-y-2"
        >
            <h2 id="proposal-citations" className="text-sm font-medium">
                {t('brain.proposals.citationsHeading')}
            </h2>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.citationsDescription')}
            </p>
            <ul className="space-y-3">
                {citations.map((citation) => (
                    <li key={citation.id} className="space-y-1 text-sm">
                        <p>
                            {citation.title}
                            <span className="ml-2 font-mono text-xs text-muted-foreground">
                                {citation.path} #{citation.anchor}
                            </span>
                            <Badge variant="outline" className="ml-2">
                                {t(
                                    `brain.proposals.summary.trust.${citation.trust}`,
                                )}
                            </Badge>
                            <Badge variant="outline" className="ml-2">
                                {t(
                                    `brain.proposals.citationPublication.${citation.publication_method}`,
                                )}
                            </Badge>
                            {citation.has_changed ? (
                                <Badge variant="outline" className="ml-2">
                                    {t('brain.proposals.citationChanged')}
                                </Badge>
                            ) : null}
                        </p>
                        {citation.quote ? (
                            <blockquote className="border-l-2 pl-3 whitespace-pre-wrap text-muted-foreground">
                                {citation.quote}
                            </blockquote>
                        ) : null}
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** Other open proposals that change the same content. */
function OverlappingProposals({ proposalIds }: { proposalIds: string[] }) {
    const { t } = useTranslation();

    if (proposalIds.length === 0) {
        return null;
    }

    return (
        <div className="mt-6 space-y-1 rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm">
            <p className="font-medium">
                {t('brain.proposals.overlappingTitle', {
                    count: proposalIds.length,
                })}
            </p>
            <ul className="flex flex-wrap gap-2">
                {proposalIds.map((overlappingId) => (
                    <li key={overlappingId}>
                        <Link
                            href={proposalsShow.url(overlappingId)}
                            className="font-mono text-xs underline-offset-4 hover:underline"
                        >
                            {overlappingId}
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Submits the attempt shown on this page so a stale click cannot start a second retry. */
function ProposalRetryForm({
    proposalId,
    attempt,
}: {
    proposalId: string;
    attempt: number;
}) {
    const { t } = useTranslation();

    return (
        <Form action={proposalsRetry(proposalId)}>
            {({ processing }) => (
                <>
                    <input type="hidden" name="attempt" value={attempt} />
                    <Button type="submit" disabled={processing}>
                        {t(
                            processing
                                ? 'brain.proposals.retrying'
                                : 'brain.proposals.retry',
                        )}
                    </Button>
                </>
            )}
        </Form>
    );
}

export default function BrainProposalShow({
    proposal,
    diff,
    summary,
    lesson,
    isLessonEvidenceUnavailable,
    lessonGroup,
    lessonEnding,
    lessonHistory,
    lessonEndingOptions,
    lessonRecallStatus,
    isLessonSuspended,
    lessonRemoval,
    canDecide,
    lessonApprovalBlock,
    proposerRefusal,
    isLessonHidden,
    retryAttempt,
}: Props) {
    const { t } = useTranslation();
    const layoutProps = {
        breadcrumbs: [
            { title: t('review.title'), href: reviewIndex.url() },
            {
                title: t('brain.nav.proposals'),
                href: proposalsIndex.url(),
            },
            {
                title: proposal.title,
                href: proposalsShow.url(proposal.id),
            },
        ],
    };
    const [decisionNote, setDecisionNote] = useState('');
    const [decisionError, setDecisionError] = useState<string>();
    const [isRemovingCheck, setIsRemovingCheck] = useState<boolean | null>(
        null,
    );
    const approvalBlock = proposerRefusal?.block ?? lessonApprovalBlock;
    const isApprovingLesson =
        Boolean(lesson?.review_hash) && proposal.action === 'create';
    const isApproveDisabled =
        approvalBlock !== null ||
        (isLessonEvidenceUnavailable && proposal.action === 'create') ||
        (isApprovingLesson &&
            (isRemovingCheck === null ||
                (isRemovingCheck && !decisionNote.trim())));

    const isLessonPage =
        lesson !== null ||
        isLessonHidden ||
        isLessonEvidenceUnavailable ||
        lessonRecallStatus !== null ||
        lessonGroup !== null;
    const decisionFailure = decisionError ? (
        <FieldError>{decisionError}</FieldError>
    ) : null;
    const decisionFields = (
        <div className="space-y-3">
            {approvalBlock !== null ? (
                <p className="text-sm text-muted-foreground">
                    <DecisionReason
                        reason={approvalBlock}
                        proposerKey={proposerRefusal?.key}
                    />
                </p>
            ) : null}
            {decisionFailure}
            <ProposalDecisionFields
                isApprovingLesson={isApprovingLesson}
                isRemovingCheck={isRemovingCheck}
                setIsRemovingCheck={setIsRemovingCheck}
                decisionNote={decisionNote}
                setDecisionNote={setDecisionNote}
            />
        </div>
    );

    const decide = (status: 'accepted' | 'rejected') => {
        setDecisionError(undefined);
        router.patch(
            proposalsUpdate.url(proposal.id),
            {
                status,
                note: decisionNote.trim() === '' ? null : decisionNote,
                lesson_review_hash:
                    status === 'accepted' ? lesson?.review_hash : undefined,
                is_lesson_removing_check:
                    status === 'accepted' && isApprovingLesson
                        ? (isRemovingCheck ?? undefined)
                        : undefined,
            },
            {
                onError: (errors) =>
                    setDecisionError(
                        errors.status ??
                            errors.lesson_review_hash ??
                            errors.note,
                    ),
            },
        );
    };

    return (
        <AppLayout
            {...layoutProps}
            headerActions={
                canDecide ? (
                    <ProposalDecisionActions
                        isApprovingLesson={isApprovingLesson}
                        isApproveDisabled={isApproveDisabled}
                        isDiscardOnly={
                            isLessonHidden && proposal.action === 'create'
                        }
                        decide={decide}
                    />
                ) : retryAttempt !== null ? (
                    <ProposalRetryForm
                        proposalId={proposal.id}
                        attempt={retryAttempt}
                    />
                ) : lessonRemoval || lessonRecallStatus ? (
                    <LessonPublishedActions
                        proposalId={proposal.id}
                        reviewHash={lesson?.review_hash}
                        recallStatus={lessonRecallStatus}
                        isSuspended={isLessonSuspended}
                        endingOptions={lessonEndingOptions}
                        removal={
                            lessonRemoval ? (
                                <LessonRemovalForm
                                    lessonRemoval={lessonRemoval}
                                    proposal={proposal}
                                    onError={setDecisionError}
                                />
                            ) : null
                        }
                    />
                ) : undefined
            }
        >
            <Head title={proposal.title} />
            <PageLayout
                description={
                    isLessonPage
                        ? undefined
                        : t('brain.proposals.showDescription')
                }
                subheader={
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="secondary">
                            {t(`brain.proposals.status.${proposal.status}`, {
                                defaultValue: proposal.status,
                            })}
                        </Badge>
                        {/* Every lesson is created, so only its removal is worth a badge. */}
                        {!isLessonPage || proposal.action !== 'create' ? (
                            <Badge variant="outline">
                                {t(
                                    `brain.proposals.action.${proposal.action}`,
                                    { defaultValue: proposal.action },
                                )}
                            </Badge>
                        ) : null}
                        {summary ? (
                            <ProposalRiskBadge risk={summary.risk} />
                        ) : null}
                        {isLessonPage ? (
                            <LessonHeaderFacts
                                lesson={lesson}
                                recallStatus={lessonRecallStatus}
                            />
                        ) : null}
                    </div>
                }
                scrollContent
            >
                {summary ? (
                    <ProposalSummarySection
                        proposalId={proposal.id}
                        summary={summary}
                    />
                ) : null}
                {!isLessonPage ? <ProposalFacts proposal={proposal} /> : null}

                <OverlappingProposals
                    proposalIds={proposal.overlapping_open_proposals}
                />

                {proposal.frontmatter_changes &&
                Object.keys(proposal.frontmatter_changes).length > 0 ? (
                    <div className="mt-6 space-y-2">
                        <h2 className="text-sm font-medium">
                            {t('brain.proposals.frontmatterHeading')}
                        </h2>
                        <dl className="grid gap-1 rounded-xl border border-sidebar-border/70 p-3 font-mono text-xs dark:border-sidebar-border">
                            {Object.entries(proposal.frontmatter_changes).map(
                                ([key, value]) => (
                                    <div key={key} className="flex gap-2">
                                        <dt className="text-muted-foreground">
                                            {key}
                                        </dt>
                                        <dd>
                                            {value === null
                                                ? t(
                                                      'brain.proposals.frontmatterRemoved',
                                                  )
                                                : JSON.stringify(value)}
                                        </dd>
                                    </div>
                                ),
                            )}
                        </dl>
                    </div>
                ) : null}

                {proposal.citations.length > 0 ? (
                    <ProposalCitations citations={proposal.citations} />
                ) : null}

                {isLessonPage ? (
                    <LessonReviewPanel
                        proposal={proposal}
                        proposedBy={
                            <ProposedBy proposer={proposal.proposed_by} />
                        }
                        lesson={lesson}
                        isHidden={isLessonHidden}
                        isEvidenceUnavailable={isLessonEvidenceUnavailable}
                        recallStatus={lessonRecallStatus}
                        group={lessonGroup}
                        ending={lessonEnding}
                        history={lessonHistory}
                        decision={canDecide ? decisionFields : null}
                        technicalDetails={
                            <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                <ProposalIdentity proposal={proposal} />
                                <ProposalMaterialisationDetails
                                    proposal={proposal}
                                />
                            </dl>
                        }
                    />
                ) : (
                    <div className="mt-6 space-y-2">
                        <h2 className="text-sm font-medium">
                            {t('brain.proposals.diffHeading')}
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            {t('brain.proposals.diffDescription')}
                        </p>
                        {diff ? (
                            <ProposalDiffView
                                lines={diff.lines}
                                isTooLarge={diff.is_too_large}
                            />
                        ) : proposal.body ? (
                            <pre className="overflow-x-auto rounded-xl border border-sidebar-border/70 bg-muted/30 p-4 font-mono text-xs dark:border-sidebar-border">
                                {proposal.body}
                            </pre>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {t('brain.proposals.bodyEmpty')}
                            </p>
                        )}
                    </div>
                )}

                {isLessonPage && canDecide ? null : (
                    <div className="mt-6 max-w-2xl empty:hidden">
                        {canDecide ? decisionFields : decisionFailure}
                    </div>
                )}
            </PageLayout>
        </AppLayout>
    );
}
