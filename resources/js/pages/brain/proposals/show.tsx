import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    LessonGroupView,
    LessonReviewView,
    type LessonGroup,
    type LessonReview,
} from '@/components/brain/lesson-review-view';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import {
    index as proposalsIndex,
    retry as proposalsRetry,
    show as proposalsShow,
    store as proposalsStore,
    update as proposalsUpdate,
} from '@/routes/review/proposals';
import AppLayout from '@/layouts/app-layout';
import { index as reviewIndex } from '@/routes/review';
import { Check, X } from 'lucide-react';

type ProposalDetail = {
    id: string;
    status: string;
    action: string;
    stable_key: string;
    title: string;
    path: string;
    area: string | null;
    body: string | null;
    materialisation_status: string | null;
    remote_branch: string | null;
    remote_pr_url: string | null;
    materialised_commit: string | null;
    materialisation_error: string | null;
    created_at: string | null;
    section_anchor: string | null;
    decision_note: string | null;
    base_content_hash: string | null;
    base_commit: string | null;
    merged_at: string | null;
    proposed_by: {
        name: string | null;
        type: string | null;
        key_name: string | null;
    };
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
    has_changed: boolean;
};

type DiffLine = {
    type: 'same' | 'added' | 'removed';
    text: string;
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
    lesson: LessonReview | null;
    lessonGroup: LessonGroup | null;
    lessonRecallStatus: 'available' | 'suspended' | null;
    lessonRemoval: LessonRemoval | null;
    canDecide: boolean;
    isLessonHidden: boolean;
    retryAttempt: number | null;
};

type LessonRemoval = {
    source_id: string;
    base_content_hash: string;
    base_revision_id: string;
};

/** Opens a native removal proposal bound to the approved revision. */
function LessonRemovalForm({
    lessonRemoval,
    proposal,
    onError,
}: {
    lessonRemoval: LessonRemoval;
    proposal: Pick<ProposalDetail, 'stable_key' | 'path' | 'title'>;
    onError: (message: string | undefined) => void;
}) {
    const { t } = useTranslation();

    return (
        <Form
            action={proposalsStore()}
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

const DIFF_LINE_PREFIX: Record<DiffLine['type'], string> = {
    same: ' ',
    added: '+',
    removed: '-',
};

/**
 * Current (indexed) content against the proposed one. Every changed line carries a + / -
 * sign, so colour never carries the change alone.
 */
function ProposalDiffView({ diff }: { diff: ProposalDiff }) {
    const { t } = useTranslation();

    if (diff.is_too_large) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('brain.proposals.diffTooLarge')}
            </p>
        );
    }

    if (diff.lines.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('brain.proposals.bodyEmpty')}
            </p>
        );
    }

    return (
        <div
            role="region"
            aria-label={t('brain.proposals.diffHeading')}
            tabIndex={0}
            className="max-h-[32rem] overflow-auto rounded-xl border border-sidebar-border/70 font-mono text-xs dark:border-sidebar-border"
        >
            {diff.lines.map((line, index) => (
                <div
                    key={index}
                    className={cn(
                        'flex gap-3 px-3 py-0.5 whitespace-pre-wrap',
                        line.type === 'added' && 'bg-success/10',
                        line.type === 'removed' && 'bg-destructive/10',
                    )}
                >
                    <span
                        aria-hidden="true"
                        className="w-3 shrink-0 text-muted-foreground select-none"
                    >
                        {DIFF_LINE_PREFIX[line.type]}
                    </span>
                    <span className="sr-only">
                        {line.type === 'same'
                            ? ''
                            : t(`brain.proposals.diffLine.${line.type}`)}
                    </span>
                    <span className="min-w-0 break-words">
                        {line.text === '' ? '\u00a0' : line.text}
                    </span>
                </div>
            ))}
        </div>
    );
}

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

/** Shows the materialisation outcome alongside the repository details it produced. */
function ProposalMaterialisationDetails({
    proposal,
}: {
    proposal: ProposalDetail;
}) {
    const { t } = useTranslation();

    return (
        <>
            {proposal.materialisation_status ? (
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldMaterialisation')}
                    </dt>
                    <dd>
                        <span role="status">
                            {t(
                                `brain.proposals.materialisation.${proposal.materialisation_status}`,
                                {
                                    defaultValue:
                                        proposal.materialisation_status,
                                },
                            )}
                        </span>
                    </dd>
                </div>
            ) : null}
            {proposal.remote_branch ? (
                <div>
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldBranch')}
                    </dt>
                    <dd className="font-mono text-xs">
                        {proposal.remote_branch}
                    </dd>
                </div>
            ) : null}
            {proposal.remote_pr_url ? (
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldPullRequest')}
                    </dt>
                    <dd>
                        <a
                            href={proposal.remote_pr_url}
                            className="underline-offset-4 hover:underline"
                            rel="noreferrer"
                            target="_blank"
                        >
                            {proposal.remote_pr_url}
                        </a>
                    </dd>
                </div>
            ) : null}
            {proposal.materialisation_error ? (
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">
                        {t('brain.proposals.fieldMaterialisationError')}
                    </dt>
                    <dd className="text-destructive">
                        {proposal.materialisation_error}
                    </dd>
                </div>
            ) : null}
        </>
    );
}

export default function BrainProposalShow({
    proposal,
    diff,
    lesson,
    lessonGroup,
    lessonRecallStatus,
    lessonRemoval,
    canDecide,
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

    const decide = (status: 'accepted' | 'rejected') => {
        setDecisionError(undefined);
        router.patch(
            proposalsUpdate.url(proposal.id),
            {
                status,
                note: decisionNote.trim() === '' ? null : decisionNote,
                lesson_review_hash:
                    status === 'accepted' ? lesson?.review_hash : undefined,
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
                        {isLessonHidden &&
                        proposal.action === 'create' ? null : (
                            <Button
                                type="button"
                                onClick={() => decide('accepted')}
                            >
                                <Check />
                                {t(
                                    lesson?.review_hash
                                        ? 'brain.proposals.lesson.approve'
                                        : 'brain.proposals.accept',
                                )}
                            </Button>
                        )}
                    </>
                ) : retryAttempt !== null ? (
                    <ProposalRetryForm
                        proposalId={proposal.id}
                        attempt={retryAttempt}
                    />
                ) : lessonRemoval ? (
                    <LessonRemovalForm
                        lessonRemoval={lessonRemoval}
                        proposal={proposal}
                        onError={setDecisionError}
                    />
                ) : undefined
            }
        >
            <Head title={proposal.title} />
            <PageLayout
                description={t('brain.proposals.showDescription')}
                subheader={
                    <div className="flex flex-wrap gap-2">
                        <Badge variant="secondary">
                            {t(`brain.proposals.status.${proposal.status}`, {
                                defaultValue: proposal.status,
                            })}
                        </Badge>
                        <Badge variant="outline">
                            {t(`brain.proposals.action.${proposal.action}`, {
                                defaultValue: proposal.action,
                            })}
                        </Badge>
                    </div>
                }
                scrollContent
            >
                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt className="text-muted-foreground">
                            {t('brain.proposals.fieldStableKey')}
                        </dt>
                        <dd className="font-mono text-xs">
                            {proposal.stable_key}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            {t('brain.proposals.fieldPath')}
                        </dt>
                        <dd className="font-mono text-xs">
                            {proposal.path}
                            {proposal.section_anchor
                                ? ` #${proposal.section_anchor}`
                                : ''}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            {t('brain.proposals.fieldProposedBy')}
                        </dt>
                        <dd>
                            {proposal.proposed_by.name ?? '—'}
                            {proposal.proposed_by.type ? (
                                <Badge variant="outline" className="ml-2">
                                    {t(
                                        `brain.proposals.principalType.${proposal.proposed_by.type}`,
                                        {
                                            defaultValue:
                                                proposal.proposed_by.type,
                                        },
                                    )}
                                </Badge>
                            ) : null}
                            {proposal.proposed_by.key_name ? (
                                <span className="ml-2 text-xs text-muted-foreground">
                                    {t('brain.proposals.viaKey', {
                                        key: proposal.proposed_by.key_name,
                                    })}
                                </span>
                            ) : null}
                        </dd>
                    </div>
                    {proposal.base_commit || proposal.base_content_hash ? (
                        <div>
                            <dt className="text-muted-foreground">
                                {t('brain.proposals.fieldBase')}
                            </dt>
                            <dd className="font-mono text-xs">
                                {(
                                    proposal.base_commit ??
                                    proposal.base_content_hash ??
                                    ''
                                ).slice(0, 12)}
                            </dd>
                        </div>
                    ) : null}
                    {proposal.decision_note ? (
                        <div className="sm:col-span-2">
                            <dt className="text-muted-foreground">
                                {t('brain.proposals.fieldDecisionNote')}
                            </dt>
                            <dd className="whitespace-pre-wrap">
                                {proposal.decision_note}
                            </dd>
                        </div>
                    ) : null}
                    {proposal.area ? (
                        <div>
                            <dt className="text-muted-foreground">
                                {t('brain.proposals.fieldArea')}
                            </dt>
                            <dd>{proposal.area}</dd>
                        </div>
                    ) : null}
                    <ProposalMaterialisationDetails proposal={proposal} />
                </dl>

                {proposal.overlapping_open_proposals.length > 0 ? (
                    <div className="mt-6 space-y-1 rounded-xl border border-warning/40 bg-warning/10 p-3 text-sm">
                        <p className="font-medium">
                            {t('brain.proposals.overlappingTitle', {
                                count: proposal.overlapping_open_proposals
                                    .length,
                            })}
                        </p>
                        <ul className="flex flex-wrap gap-2">
                            {proposal.overlapping_open_proposals.map(
                                (overlappingId) => (
                                    <li key={overlappingId}>
                                        <Link
                                            href={proposalsShow.url(
                                                overlappingId,
                                            )}
                                            className="font-mono text-xs underline-offset-4 hover:underline"
                                        >
                                            {overlappingId}
                                        </Link>
                                    </li>
                                ),
                            )}
                        </ul>
                    </div>
                ) : null}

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

                {isLessonHidden ? (
                    <p className="mt-6 text-sm text-muted-foreground">
                        {t('brain.proposals.lesson.hidden')}
                    </p>
                ) : lesson ? (
                    <div className="mt-6">
                        <LessonReviewView
                            lesson={lesson}
                            proposalId={proposal.id}
                            recallStatus={lessonRecallStatus}
                        />
                    </div>
                ) : (
                    <div className="mt-6 space-y-2">
                        <h2 className="text-sm font-medium">
                            {t('brain.proposals.diffHeading')}
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            {t('brain.proposals.diffDescription')}
                        </p>
                        {diff ? (
                            <ProposalDiffView diff={diff} />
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

                {lessonGroup ? <LessonGroupView group={lessonGroup} /> : null}

                {decisionError && <FieldError>{decisionError}</FieldError>}
                {canDecide ? (
                    <Field className="mt-6 max-w-2xl">
                        <FieldLabel htmlFor="decision_note">
                            {t('brain.proposals.fieldDecisionNote')}
                        </FieldLabel>
                        <Textarea
                            id="decision_note"
                            value={decisionNote}
                            onChange={(event) =>
                                setDecisionNote(event.target.value)
                            }
                            rows={3}
                            maxLength={2000}
                            placeholder={t(
                                'brain.proposals.decisionNotePlaceholder',
                            )}
                        />
                    </Field>
                ) : null}
            </PageLayout>
        </AppLayout>
    );
}
