import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { AdminChangeDetails } from '@/components/brain/admin-change-details';
import type {
    AdminChangeData,
    PurgePreviewData,
} from '@/components/brain/admin-change-details';
import { LessonCheckChoice } from '@/components/brain/lesson-check-choice';
import {
    LessonReviewView,
    type LessonReview,
} from '@/components/brain/lesson-review-view';
import { ProposalDiffView } from '@/components/brain/proposal-diff-view';
import type { DiffLine } from '@/components/brain/proposal-diff-view';
import {
    ProposalRiskBadge,
    ProposalSummary,
} from '@/components/brain/proposal-summary';
import type { ProposalSummaryData } from '@/components/brain/proposal-summary';
import {
    Accordion,
    AccordionContent,
    AccordionItem,
    AccordionTrigger,
} from '@/components/ui/accordion';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, FieldLabel } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { formatDateTime } from '@/lib/format';

/** A short change is shown at once. A high-risk one always is. */
const MAX_OPEN_DIFF_LINES = 40;

/** The name of a key and when it stopped working. */
export type ProposerKeyData = { name: string; since: string | null };

export type ReviewDecisionEntryData = {
    id: string;
    kind:
        | 'proposal'
        | 'lesson'
        | 'gap'
        | 'invite_user'
        | 'change_user_roles'
        | 'change_role_permissions'
        | 'shorten_retention';
    decision: 'approve' | 'reject' | 'dismiss';
    note: string | null;
    result: 'applied' | 'failed' | 'unticked' | null;
    reason: string | null;
    block: string | null;
    /** The key that stopped the entry, when that is the reason. */
    proposer_key: ProposerKeyData | null;
    summary: ProposalSummaryData | null;
    files: { path: string; is_comparable: boolean; lines: DiffLine[] }[];
    gap: { kind: string; summary: string; question: string | null } | null;
    lesson: LessonReview | null;
    label: string | null;
    change: AdminChangeData | null;
    purge: PurgePreviewData | null;
};

/** Why a proposal cannot be approved, with the key behind it when that key is the reason. */
export function DecisionReason({
    reason,
    proposerKey,
}: {
    reason: string;
    proposerKey?: ProposerKeyData | null;
}) {
    const { t } = useTranslation();

    return (
        <>
            {t(
                `review.decisions.reason.${reason}`,
                t('review.decisions.reason.other'),
            )}
            {proposerKey
                ? ` ${
                      proposerKey.since === null
                          ? t('review.decisions.proposerKey', {
                                key: proposerKey.name,
                            })
                          : t('review.decisions.proposerKeySince', {
                                key: proposerKey.name,
                                time: formatDateTime(proposerKey.since),
                            })
                  }`
                : null}
        </>
    );
}

/** What the person answers about a lesson before approving it. */
export type LessonAnswer = { isRemovingCheck: boolean | null; note: string };

/** A lesson to approve needs its answer, and an explanation when it removes a check. */
export function isLessonAnswered(
    entry: ReviewDecisionEntryData,
    answer?: LessonAnswer,
): boolean {
    return (
        entry.kind !== 'lesson' ||
        entry.decision !== 'approve' ||
        answer?.isRemovingCheck === false ||
        (answer?.isRemovingCheck === true && answer.note.trim() !== '')
    );
}

/** One prepared decision with the server's description of it, its diff and, later, its result. */
export function ReviewDecisionEntry({
    entry,
    isTicked,
    onTickedChange,
    answer = { isRemovingCheck: null, note: '' },
    onAnswerChange,
}: {
    entry: ReviewDecisionEntryData;
    isTicked: boolean;
    /** Absent when nothing can be confirmed. */
    onTickedChange?: (isTicked: boolean) => void;
    answer?: LessonAnswer;
    onAnswerChange: (answer: LessonAnswer) => void;
}) {
    const { t } = useTranslation();
    const checkboxId = useId();
    const title =
        entry.label ??
        entry.gap?.summary ??
        t(`review.decisions.kind.${entry.kind}`);
    const isReview = ['proposal', 'lesson', 'gap'].includes(entry.kind);
    const needsAnswer =
        onTickedChange !== undefined &&
        isTicked &&
        entry.kind === 'lesson' &&
        entry.decision === 'approve';
    const reason = entry.block ?? entry.reason;

    return (
        <li className="space-y-3 rounded-xl border border-sidebar-border/70 p-4 dark:border-sidebar-border">
            <div className="flex flex-wrap items-center gap-2">
                {onTickedChange ? (
                    <Checkbox
                        id={checkboxId}
                        checked={isTicked}
                        onCheckedChange={(value) =>
                            onTickedChange(value === true)
                        }
                    />
                ) : null}
                <label
                    htmlFor={onTickedChange ? checkboxId : undefined}
                    className="min-w-0 text-sm font-medium break-words"
                >
                    {isReview ? (
                        <span className="sr-only">
                            {t(`review.decisions.decision.${entry.decision}`)}
                            :{' '}
                        </span>
                    ) : null}
                    {title}
                </label>
                {isReview ? (
                    <Badge
                        aria-hidden="true"
                        variant={
                            entry.decision === 'approve'
                                ? 'default'
                                : 'secondary'
                        }
                    >
                        {t(`review.decisions.decision.${entry.decision}`)}
                    </Badge>
                ) : null}
                {entry.summary ? (
                    <ProposalRiskBadge risk={entry.summary.risk} />
                ) : null}
                {entry.result ? (
                    <Badge
                        variant={
                            entry.result === 'failed'
                                ? 'destructive'
                                : 'outline'
                        }
                    >
                        {t(`review.decisions.result.${entry.result}`)}
                    </Badge>
                ) : null}
            </div>

            {reason ? (
                <p className="text-sm text-destructive">
                    {isReview ? (
                        <DecisionReason
                            reason={reason}
                            proposerKey={entry.proposer_key}
                        />
                    ) : (
                        t(
                            `review.decisions.admin.reason.${reason}`,
                            t('review.decisions.reason.other'),
                        )
                    )}
                </p>
            ) : null}
            {entry.change ? (
                <AdminChangeDetails
                    kind={entry.kind}
                    change={entry.change}
                    purge={entry.purge}
                />
            ) : null}
            {entry.summary ? <ProposalSummary summary={entry.summary} /> : null}
            {entry.lesson ? (
                <>
                    <p className="text-sm text-muted-foreground">
                        {t('review.decisions.lessonHint')}
                    </p>
                    <LessonReviewView lesson={entry.lesson} />
                </>
            ) : null}
            {needsAnswer ? (
                <div className="max-w-md space-y-3">
                    <LessonCheckChoice
                        id={`${checkboxId}-check`}
                        value={answer.isRemovingCheck}
                        onChange={(isRemovingCheck) =>
                            onAnswerChange({ ...answer, isRemovingCheck })
                        }
                    />
                    {answer.isRemovingCheck ? (
                        <Field>
                            <FieldLabel htmlFor={`${checkboxId}-note`}>
                                {t('review.decisions.lessonNote')} *
                            </FieldLabel>
                            <Textarea
                                id={`${checkboxId}-note`}
                                value={answer.note}
                                onChange={(event) =>
                                    onAnswerChange({
                                        ...answer,
                                        note: event.target.value,
                                    })
                                }
                                maxLength={2000}
                                required
                            />
                        </Field>
                    ) : null}
                </div>
            ) : null}
            {entry.gap?.question ? (
                <p className="text-sm whitespace-pre-wrap text-muted-foreground">
                    {entry.gap.question}
                </p>
            ) : null}
            {entry.note ? (
                <div className="text-sm">
                    <p className="text-muted-foreground">
                        {t('review.decisions.agentNote')}
                    </p>
                    <p className="whitespace-pre-wrap">{entry.note}</p>
                </div>
            ) : null}

            {entry.files.length > 0 ? (
                <Accordion
                    type="multiple"
                    defaultValue={entry.files
                        .filter(
                            (file) =>
                                entry.summary?.risk === 'high' ||
                                file.lines.length <= MAX_OPEN_DIFF_LINES,
                        )
                        .map((file) => file.path)}
                >
                    {entry.files.map((file) => (
                        <AccordionItem key={file.path} value={file.path}>
                            <AccordionTrigger className="wrap-anywhere">
                                {t('review.decisions.changesIn', {
                                    path: file.path,
                                })}
                            </AccordionTrigger>
                            <AccordionContent>
                                <ProposalDiffView
                                    lines={file.lines}
                                    isTooLarge={!file.is_comparable}
                                    label={t('review.decisions.changesIn', {
                                        path: file.path,
                                    })}
                                />
                            </AccordionContent>
                        </AccordionItem>
                    ))}
                </Accordion>
            ) : null}
        </li>
    );
}
