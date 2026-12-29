import { Link } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import type { TFunction } from 'i18next';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { dataTableSelectColumn } from '@/components/admin/data-table';
import { TruncatedText } from '@/components/admin/truncated-text';
import type { GapRow } from '@/components/brain/gap-review-actions';
import { LessonQueueRank } from '@/components/brain/lesson-queue-filters';
import type { QueueRank } from '@/components/brain/lesson-queue-filters';
import { ProposalRiskBadge } from '@/components/brain/proposal-summary';
import type { ProposalRisk } from '@/components/brain/proposal-summary';
import { Badge } from '@/components/ui/badge';
import type { ReviewKind } from '@/hooks/use-review-views';
import { formatRelativeTime } from '@/lib/format';
import { show as reading } from '@/routes/explorer';
import proposalRoutes from '@/routes/review/proposals';

export type ProposalRow = {
    id: string;
    status: string;
    action: string;
    stable_key: string;
    title: string;
    path: string;
    /** Only for lessons. */
    product_name: string | null;
    /** A lesson without readable text cannot be decided in a list. */
    is_text_hidden: boolean;
    area: string | null;
    materialisation_status: string | null;
    created_at: string | null;
    queue_rank?: QueueRank | null;
    is_bulk_eligible?: boolean;
};

export type ReviewRow = ProposalRow | GapRow;

function GapSummary({ gap }: { gap: GapRow }) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-col gap-0.5">
            <TruncatedText text={gap.summary} />
            {gap.question && (
                <TruncatedText
                    className="text-xs text-muted-foreground"
                    text={gap.question}
                />
            )}
            {gap.is_linked && (
                <span className="text-xs text-muted-foreground">
                    {t('brain.gaps.waitingForMerge')}
                </span>
            )}
            {gap.reporter && (
                <TruncatedText
                    className="text-xs text-muted-foreground"
                    text={gap.reporter}
                />
            )}
        </div>
    );
}

function GapReferences({ gap }: { gap: GapRow }) {
    return gap.related.length ? (
        <ul className="flex flex-col gap-0.5">
            {gap.related.map((related) => (
                <li key={`${related.item}#${related.anchor ?? ''}`}>
                    <Link
                        href={reading.url(related.stable_key)}
                        className="underline-offset-4 hover:underline"
                    >
                        <TruncatedText
                            text={
                                related.anchor
                                    ? `${related.path}#${related.anchor}`
                                    : related.path
                            }
                        />
                    </Link>
                </li>
            ))}
        </ul>
    ) : (
        '—'
    );
}

export function reviewColumns({
    canSelect,
    gapActions,
    reviewKind,
    risks,
    similarLessonCounts,
    t,
}: {
    canSelect: boolean;
    gapActions: (gap: GapRow) => ReactNode;
    reviewKind: ReviewKind;
    risks: Record<string, ProposalRisk>;
    similarLessonCounts: Record<string, number>;
    t: TFunction;
}): ColumnDef<ReviewRow>[] {
    const isLessons = reviewKind === 'lesson';

    return [
        ...(canSelect
            ? [
                  dataTableSelectColumn<ReviewRow>({
                      selectAllLabel: t('a11y.selectAll'),
                      getRowLabel: (row) =>
                          t('a11y.selectRow', {
                              name: 'summary' in row ? row.summary : row.title,
                          }),
                  }),
              ]
            : []),
        {
            id: 'title',
            header: t(
                reviewKind === 'gap'
                    ? 'brain.gaps.colSummary'
                    : 'brain.proposals.colTitle',
            ),
            meta: { cellClassName: 'max-w-[16rem] font-medium' },
            cell: ({ row }) => {
                if ('summary' in row.original) {
                    return <GapSummary gap={row.original} />;
                }

                const similarCount = similarLessonCounts[row.original.id] ?? 0;

                return (
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="min-w-0">
                            <Link
                                href={proposalRoutes.show.url(row.original.id)}
                                data-row-primary-action
                                className="underline-offset-4 hover:underline"
                            >
                                <TruncatedText text={row.original.title} />
                            </Link>
                            {!isLessons && row.original.product_name ? (
                                <p className="truncate text-xs font-normal text-muted-foreground">
                                    {row.original.product_name}
                                </p>
                            ) : null}
                        </div>
                        {row.original.is_text_hidden &&
                        row.original.status === 'open' ? (
                            <Badge variant="outline">
                                {t('brain.proposals.lesson.hiddenBadge')}
                            </Badge>
                        ) : null}
                        {row.original.queue_rank && (
                            <LessonQueueRank rank={row.original.queue_rank} />
                        )}
                        {similarCount > 0 ? (
                            <Badge variant="outline">
                                {t('brain.proposals.lesson.similarBadge', {
                                    count: similarCount,
                                })}
                            </Badge>
                        ) : null}
                    </div>
                );
            },
        },
        ...(isLessons
            ? [
                  {
                      id: 'product',
                      header: t('brain.proposals.lesson.product'),
                      meta: { cellClassName: 'max-w-[14rem]' },
                      cell: ({ row }) =>
                          !('summary' in row.original) &&
                          row.original.product_name ? (
                              <TruncatedText text={row.original.product_name} />
                          ) : (
                              '—'
                          ),
                  } satisfies ColumnDef<ReviewRow>,
              ]
            : [
                  {
                      id: 'action',
                      header: t(
                          reviewKind === 'gap'
                              ? 'brain.gaps.colKind'
                              : 'brain.proposals.colAction',
                      ),
                      cell: ({ row }) => (
                          <Badge variant="outline">
                              {'summary' in row.original
                                  ? t(`brain.gaps.kind.${row.original.kind}`)
                                  : t(
                                        `brain.proposals.action.${row.original.action}`,
                                        {
                                            defaultValue: row.original.action,
                                        },
                                    )}
                          </Badge>
                      ),
                  } satisfies ColumnDef<ReviewRow>,
              ]),
        {
            id: 'status',
            header: t('brain.proposals.colStatus'),
            cell: ({ row }) => (
                <Badge variant="secondary">
                    {'summary' in row.original
                        ? t(`brain.gaps.status.${row.original.status}`)
                        : t(`brain.proposals.status.${row.original.status}`, {
                              defaultValue: row.original.status,
                          })}
                </Badge>
            ),
        },
        ...(reviewKind === 'gap' || isLessons
            ? []
            : [
                  {
                      id: 'risk',
                      header: t('brain.proposals.risk.label'),
                      cell: ({ row }) =>
                          risks[row.original.id] ? (
                              <ProposalRiskBadge
                                  risk={risks[row.original.id]}
                              />
                          ) : (
                              '—'
                          ),
                  } satisfies ColumnDef<ReviewRow>,
              ]),
        ...(isLessons
            ? []
            : [
                  {
                      id: 'path',
                      header: t(
                          reviewKind === 'gap'
                              ? 'brain.gaps.colRelated'
                              : 'brain.proposals.colPath',
                      ),
                      meta: {
                          cellClassName: 'max-w-[14rem] font-mono text-xs',
                      },
                      cell: ({ row }) =>
                          'summary' in row.original ? (
                              <GapReferences gap={row.original} />
                          ) : (
                              <TruncatedText text={row.original.path} />
                          ),
                  } satisfies ColumnDef<ReviewRow>,
              ]),
        {
            id: 'created',
            header: t('brain.proposals.colCreated'),
            meta: { cellClassName: 'text-sm text-muted-foreground' },
            cell: ({ row }) =>
                row.original.created_at ? (
                    <time dateTime={row.original.created_at}>
                        {formatRelativeTime(row.original.created_at)}
                    </time>
                ) : (
                    '—'
                ),
        },
        ...(reviewKind === 'all' || reviewKind === 'gap'
            ? [
                  {
                      id: 'actions',
                      header: t('brain.gaps.colActions'),
                      meta: {
                          headerClassName: 'w-[1%] text-right',
                          cellClassName: 'text-right',
                      },
                      cell: ({ row }) =>
                          'summary' in row.original
                              ? gapActions(row.original)
                              : null,
                  } satisfies ColumnDef<ReviewRow>,
              ]
            : []),
    ];
}
