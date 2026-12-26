import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { AdminChangeDetails } from '@/components/brain/admin-change-details';
import type {
    AdminChangeData,
    PurgePreviewData,
} from '@/components/brain/admin-change-details';
import { LessonCheckChoice } from '@/components/brain/lesson-check-choice';
import {
    LessonDetails,
    LessonTakeaway,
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
import { cn } from '@/lib/utils';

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
    is_marked_removing_check: boolean;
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

/** What the person answers about a lesson they approve. Null until they choose. */
export type LessonAnswer = { isRemovingCheck: boolean | null; note: string };

/** The explanation field of one lesson, so the page can lead the person to it. */
export function lessonNoteId(id: string): string {
    return `${id}-note`;
}

/** Only an approved lesson reaches agents, so only that one needs an answer. */
export function isApprovedLesson(entry: ReviewDecisionEntryData): boolean {
    return entry.kind === 'lesson' && entry.decision === 'approve';
}

/** Only the person can say whether a check is removed and why that is right, so neither has a default. */
export function isLessonAnswered({
    isRemovingCheck,
    note,
}: LessonAnswer): boolean {
    return (
        isRemovingCheck === false ||
        (isRemovingCheck === true && note.trim() !== '')
    );
}

/** Whether a lesson removes a check, and why if so: for one lesson, or for all that have no answer of their own. */
export function LessonAnswerFields({
    id,
    label,
    answer,
    onChange,
}: {
    id: string;
    label?: string;
    answer: LessonAnswer;
    onChange: (answer: LessonAnswer) => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="max-w-md space-y-3">
            <LessonCheckChoice
                id={`${id}-check`}
                label={label}
                value={answer.isRemovingCheck}
                onChange={(isRemovingCheck) =>
                    onChange({ ...answer, isRemovingCheck })
                }
            />
            {answer.isRemovingCheck ? (
                <Field>
                    <FieldLabel htmlFor={lessonNoteId(id)}>
                        {t('review.decisions.lessonNote')} *
                    </FieldLabel>
                    <Textarea
                        id={lessonNoteId(id)}
                        value={answer.note}
                        onChange={(event) =>
                            onChange({ ...answer, note: event.target.value })
                        }
                        maxLength={2000}
                        required
                    />
                </Field>
            ) : null}
        </div>
    );
}

/**
 * One prepared decision as a card. Closed, it says what the decision does in the server's words,
 * and for a lesson quotes what agents would receive. The rest opens under it.
 */
export function ReviewDecisionEntry({
    entry,
    isTicked,
    onTickedChange,
    answer,
    onAnswerChange,
}: {
    entry: ReviewDecisionEntryData;
    isTicked: boolean;
    /** Absent when nothing can be confirmed. */
    onTickedChange?: (isTicked: boolean) => void;
    answer: LessonAnswer;
    onAnswerChange: (answer: LessonAnswer) => void;
}) {
    const { t } = useTranslation();
    const checkboxId = useId();
    const title =
        entry.summary?.sentence ??
        entry.label ??
        entry.gap?.summary ??
        (entry.lesson?.product_name
            ? t('review.decisions.lessonFor', {
                  product: entry.lesson.product_name,
              })
            : null) ??
        t(`review.decisions.kind.${entry.kind}`);
    const isReview = ['proposal', 'lesson', 'gap'].includes(entry.kind);
    const needsAnswer =
        onTickedChange !== undefined && isTicked && isApprovedLesson(entry);
    const reason = entry.block ?? entry.reason;
    const hasDetails = Boolean(
        entry.summary ||
        entry.lesson ||
        entry.gap?.question ||
        entry.change ||
        entry.note,
    );

    return (
        <AccordionItem
            value={entry.id}
            className="rounded-xl border border-sidebar-border/70 px-4 last:border-b dark:border-sidebar-border"
            asChild
        >
            <li>
                <div
                    className={cn(
                        'flex items-start gap-3',
                        entry.kind === 'gap' ? 'py-1.5' : 'py-3',
                    )}
                >
                    {onTickedChange ? (
                        <Checkbox
                            id={checkboxId}
                            className="mt-1"
                            aria-labelledby={
                                entry.lesson
                                    ? `${checkboxId}-title ${checkboxId}-takeaway`
                                    : undefined
                            }
                            checked={isTicked}
                            onCheckedChange={(value) =>
                                onTickedChange(value === true)
                            }
                        />
                    ) : null}
                    <div className="min-w-0 flex-1 space-y-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <label
                                id={`${checkboxId}-title`}
                                htmlFor={
                                    onTickedChange ? checkboxId : undefined
                                }
                                className="min-w-0 text-sm font-medium wrap-anywhere"
                            >
                                {isReview ? (
                                    <span className="sr-only">
                                        {t(
                                            `review.decisions.decision.${entry.decision}`,
                                        )}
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
                                    {t(
                                        `review.decisions.decision.${entry.decision}`,
                                    )}
                                </Badge>
                            ) : null}
                            {entry.summary ? (
                                <ProposalRiskBadge risk={entry.summary.risk} />
                            ) : null}
                            {isApprovedLesson(entry) &&
                            entry.is_marked_removing_check ? (
                                <Badge variant="destructive">
                                    {t('review.decisions.markedRemovingCheck')}
                                </Badge>
                            ) : null}
                            {needsAnswer &&
                            !entry.is_marked_removing_check &&
                            answer.isRemovingCheck ? (
                                <Badge variant="outline">
                                    {t('brain.proposals.lesson.removesChecks')}
                                </Badge>
                            ) : null}
                            {entry.result ? (
                                <Badge
                                    variant={
                                        entry.result === 'failed'
                                            ? 'destructive'
                                            : 'outline'
                                    }
                                >
                                    {t(
                                        `review.decisions.result.${entry.result}`,
                                    )}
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
                        {entry.lesson ? (
                            <LessonTakeaway
                                id={`${checkboxId}-takeaway`}
                                takeaway={entry.lesson.takeaway}
                            />
                        ) : null}
                    </div>
                    {hasDetails ? (
                        <AccordionTrigger className="flex-none py-0.5">
                            <span>
                                {t('review.decisions.details')}
                                <span className="sr-only">
                                    : {entry.lesson?.takeaway ?? title}
                                </span>
                            </span>
                        </AccordionTrigger>
                    ) : null}
                </div>
                {hasDetails ? (
                    <AccordionContent
                        className={cn(
                            'space-y-3',
                            // In line with the title, next to the checkbox.
                            onTickedChange && 'ps-7',
                        )}
                    >
                        <EntryDetails entry={entry} />
                        {needsAnswer ? (
                            <LessonAnswerFields
                                id={entry.id}
                                answer={answer}
                                onChange={onAnswerChange}
                            />
                        ) : null}
                    </AccordionContent>
                ) : null}
            </li>
        </AccordionItem>
    );
}

/** The full text of an entry, the agent's note and every changed line. */
function EntryDetails({ entry }: { entry: ReviewDecisionEntryData }) {
    const { t } = useTranslation();

    return (
        <>
            {entry.change ? (
                <AdminChangeDetails
                    kind={entry.kind}
                    change={entry.change}
                    purge={entry.purge}
                />
            ) : null}
            {entry.summary ? (
                <ProposalSummary summary={entry.summary} hasSentence={false} />
            ) : null}
            {entry.lesson ? <LessonDetails lesson={entry.lesson} /> : null}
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
        </>
    );
}
