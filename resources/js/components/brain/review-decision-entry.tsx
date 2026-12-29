import type { ColumnDef } from '@tanstack/react-table';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import {
    dataTableExpandColumn,
    dataTableSelectColumn,
} from '@/components/admin/data-table';
import { AdminChangeDetails } from '@/components/brain/admin-change-details';
import type {
    AdminChangeData,
    PurgePreviewData,
} from '@/components/brain/admin-change-details';
import { LessonCheckChoice } from '@/components/brain/lesson-check-choice';
import {
    LessonDetails,
    type LessonReview,
} from '@/components/brain/lesson-review-view';
import { ProposalDiffView } from '@/components/brain/proposal-diff-view';
import type { DiffLine } from '@/components/brain/proposal-diff-view';
import {
    ProposalRiskBadge,
    ProposalSummary,
} from '@/components/brain/proposal-summary';
import type { ProposalSummaryData } from '@/components/brain/proposal-summary';
import { ExternalLink } from '@/components/external-link';
import {
    Accordion,
    AccordionContent,
    AccordionItem,
    AccordionTrigger,
} from '@/components/ui/accordion';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field, FieldLabel } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import type { FilterDefinition } from '@/lib/filter-bar';
import { formatDateTime } from '@/lib/format';

/** A short change is shown at once. A high-risk one always is. */
const MAX_OPEN_DIFF_LINES = 40;
export const REVIEW_DECISIONS = [
    'approve',
    'reject',
    'dismiss',
    'archive',
    'answer_only',
    'linked_pr',
] as const;
const RISKS = ['low', 'medium', 'high'] as const;

/** The name of a key and when it stopped working. */
export type ProposerKeyData = { name: string; since: string | null };

export type ReviewDecisionEntryData = {
    id: string;
    position: number;
    product_name: string | null;
    kind:
        | 'proposal'
        | 'lesson'
        | 'gap'
        | 'invite_user'
        | 'change_user_roles'
        | 'change_role_permissions'
        | 'shorten_retention';
    decision: (typeof REVIEW_DECISIONS)[number];
    note: string | null;
    is_marked_removing_check: boolean;
    result: 'applied' | 'failed' | 'unticked' | null;
    reason: string | null;
    block: string | null;
    /** The key that stopped the entry, when that is the reason. */
    proposer_key: ProposerKeyData | null;
    summary: ProposalSummaryData | null;
    files: { path: string; is_comparable: boolean; lines: DiffLine[] }[];
    gap: {
        kind: string;
        summary: string;
        question: string | null;
        recipient?: {
            scope_label: string;
            visibility: 'public' | 'internal' | 'restricted';
        } | null;
        details?: {
            reason?: 'obsolete' | 'duplicate' | 'noise';
            duplicate_of?: string;
            answer?: string;
            pr_url?: string;
        } | null;
    } | null;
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

/** The full text of an entry, the agent's note and every changed line. */
export function EntryDetails({ entry }: { entry: ReviewDecisionEntryData }) {
    const { t } = useTranslation();
    const gapDetails = entry.gap?.details;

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
            {gapDetails?.reason ? (
                <p className="text-sm">
                    {t(`review.decisions.gapReason.${gapDetails.reason}`, {
                        id: gapDetails.duplicate_of,
                    })}
                </p>
            ) : null}
            {gapDetails?.answer ? (
                <div className="space-y-1 text-sm">
                    <p className="text-muted-foreground">
                        {t('review.decisions.reporterReply')}
                    </p>
                    <p className="text-muted-foreground">
                        {t('review.decisions.reporterAudienceHint')}
                    </p>
                    <p className="wrap-anywhere">{gapDetails.answer}</p>
                </div>
            ) : null}
            {gapDetails?.pr_url ? (
                <div className="space-y-1 text-sm">
                    <p className="text-muted-foreground">
                        {t('review.decisions.sourcePullRequest')}
                    </p>
                    <ExternalLink
                        href={gapDetails.pr_url}
                        className="wrap-anywhere"
                    >
                        {gapDetails.pr_url}
                    </ExternalLink>
                </div>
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

/** The takeaway is the headline on the lesson review page and identifies the same lesson in the table. */
export function entryTitle(
    entry: ReviewDecisionEntryData,
    t: TFunction,
): string {
    return (
        entry.lesson?.takeaway ??
        entry.summary?.sentence ??
        entry.label ??
        entry.gap?.summary ??
        entry.change?.email ??
        entry.change?.name ??
        entry.change?.role ??
        t(`review.decisions.kind.${entry.kind}`)
    );
}

export function hasEntryDetails(entry: ReviewDecisionEntryData): boolean {
    return Boolean(
        entry.summary ||
        entry.lesson ||
        entry.gap?.question ||
        entry.gap?.details ||
        entry.change ||
        entry.note,
    );
}

/** Builds the fleet table columns for the authorized data returned with this set. */
export function reviewColumns(
    t: TFunction,
    canConfirm: boolean,
    isAdmin: boolean,
    needsExplanation: (entry: ReviewDecisionEntryData) => boolean,
    explain: (id: string) => void,
): ColumnDef<ReviewDecisionEntryData, unknown>[] {
    return [
        ...(canConfirm
            ? [
                  dataTableSelectColumn<ReviewDecisionEntryData>({
                      selectAllLabel: t('a11y.selectAll'),
                      getRowLabel: (entry) => entryTitle(entry, t),
                  }),
              ]
            : []),
        dataTableExpandColumn({
            expandLabel: t('review.decisions.details'),
            collapseLabel: t('review.decisions.hideDetails'),
        }),
        {
            id: 'name',
            header: t('review.decisions.entry'),
            meta: { cellClassName: 'min-w-60 whitespace-normal' },
            cell: ({ row: { original: entry } }) => {
                const reason = entry.block ?? entry.reason;
                return (
                    <div className="space-y-1 py-2">
                        {entry.kind === 'lesson' ? (
                            <p className="text-xs text-muted-foreground">
                                {t('review.decisions.entryReference', {
                                    number: entry.position,
                                })}
                            </p>
                        ) : null}
                        <p className="wrap-anywhere">{entryTitle(entry, t)}</p>
                        {entry.gap?.details?.answer ? (
                            <p className="text-xs text-muted-foreground">
                                {entry.gap.recipient
                                    ? t('review.decisions.reporterAudience', {
                                          scope: entry.gap.recipient
                                              .scope_label,
                                          visibility: t(
                                              `brain.sources.visibilities.${entry.gap.recipient.visibility}`,
                                          ),
                                      })
                                    : t(
                                          'review.decisions.reporterAudienceUnavailable',
                                      )}
                            </p>
                        ) : null}
                        {entry.is_marked_removing_check ? (
                            <Badge variant="destructive">
                                {t('review.decisions.markedRemovingCheck')}
                            </Badge>
                        ) : null}
                        {needsExplanation(entry) ? (
                            <div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => explain(entry.id)}
                                >
                                    {t('review.decisions.explainCheck')}
                                </Button>
                                <p className="text-xs text-muted-foreground">
                                    {t('review.decisions.explainCheckHint')}
                                </p>
                            </div>
                        ) : null}
                        {reason ? (
                            <p className="text-sm text-destructive">
                                {isAdmin ? (
                                    t(
                                        `review.decisions.admin.reason.${reason}`,
                                        t('review.decisions.reason.other'),
                                    )
                                ) : (
                                    <DecisionReason
                                        reason={reason}
                                        proposerKey={entry.proposer_key}
                                    />
                                )}
                            </p>
                        ) : null}
                    </div>
                );
            },
        },
        ...(!isAdmin
            ? ([
                  {
                      id: 'decision',
                      header: t('review.decisions.decisionColumn'),
                      cell: ({ row: { original: entry } }) => (
                          <Badge
                              variant={
                                  entry.decision === 'approve'
                                      ? 'default'
                                      : 'secondary'
                              }
                          >
                              {t(`review.decisions.decision.${entry.decision}`)}
                          </Badge>
                      ),
                  },
                  {
                      id: 'product',
                      header: t('review.decisions.productColumn'),
                      cell: ({ row: { original: entry } }) =>
                          entry.product_name,
                  },
                  {
                      id: 'risk',
                      header: t('review.decisions.riskColumn'),
                      cell: ({ row: { original: entry } }) =>
                          entry.summary ? (
                              <ProposalRiskBadge risk={entry.summary.risk} />
                          ) : null,
                  },
              ] satisfies ColumnDef<ReviewDecisionEntryData, unknown>[])
            : []),
        {
            id: 'result',
            header: t('review.decisions.resultColumn'),
            cell: ({ row: { original: entry } }) =>
                entry.result ? (
                    <Badge
                        variant={
                            entry.result === 'failed'
                                ? 'destructive'
                                : 'outline'
                        }
                    >
                        {t(`review.decisions.result.${entry.result}`)}
                    </Badge>
                ) : null,
        },
    ];
}

export function reviewFilters(
    t: TFunction,
    entries: ReviewDecisionEntryData[],
    canConfirm: boolean,
): FilterDefinition[] {
    const products = [
        ...new Set(
            entries.flatMap(({ product_name }) =>
                product_name ? [product_name] : [],
            ),
        ),
    ].sort();
    return [
        {
            key: 'decision',
            type: 'select',
            label: t('review.decisions.decisionColumn'),
            options: REVIEW_DECISIONS.filter((decision) =>
                entries.some((entry) => entry.decision === decision),
            ).map((decision) => ({
                value: decision,
                label: t(`review.decisions.decision.${decision}`),
            })),
        },
        {
            key: 'product',
            type: 'select',
            label: t('review.decisions.productColumn'),
            options: products.map((product) => ({
                value: product,
                label: product,
            })),
        },
        {
            key: 'risk',
            type: 'select',
            label: t('review.decisions.riskColumn'),
            options: RISKS.map((risk) => ({
                value: risk,
                label: t(`brain.proposals.risk.${risk}`),
            })),
        },
        ...(canConfirm
            ? [
                  {
                      key: 'needsOwnAnswer',
                      type: 'boolean' as const,
                      label: t('review.decisions.needsOwnAnswer'),
                  },
              ]
            : []),
    ];
}
