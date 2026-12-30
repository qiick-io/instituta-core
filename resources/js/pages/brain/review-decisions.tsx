import type { ExpandedState, RowSelectionState } from '@tanstack/react-table';
import { Head, router, usePoll } from '@inertiajs/react';
import { useEffect, useId, useState } from 'react';
import { flushSync } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import {
    EntryDetails,
    entryTitle,
    hasEntryDetails,
    reviewColumns,
    reviewFilters,
    REVIEW_DECISIONS,
    isApprovedLesson,
    isLessonAnswered,
    LessonAnswerFields,
    lessonNoteId,
} from '@/components/brain/review-decision-entry';
import type {
    LessonAnswer,
    ReviewDecisionEntryData,
} from '@/components/brain/review-decision-entry';
import {
    DecisionSetFacts,
    RevokePreparer,
} from '@/components/brain/decision-set-facts';
import type { DecisionSetHead } from '@/components/brain/decision-set-facts';
import { LeftOutEntries } from '@/components/brain/left-out-entries';
import type { LeftOutEntry } from '@/components/brain/left-out-entries';
import { PageLayout } from '@/components/layout/page-layout';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import AppLayout from '@/layouts/app-layout';
import type { FilterValues } from '@/lib/filter-bar';
import { index as reviewIndex } from '@/routes/review';
import { confirm, show } from '@/routes/review/decisions';

type Props = {
    decisionSet: DecisionSetHead & {
        purpose: 'review' | 'admin';
        problem: 'access_lost' | 'key_inactive' | 'changed' | 'blocked' | null;
        processed_count: number;
        entries_count: number;
        entries: ReviewDecisionEntryData[];
    };
    leftOut: LeftOutEntry[];
};

const MAX_FOLDED_ENTRIES = 5;
const REVIEW_POLL_INTERVAL_MS = 3000;

/** Retains the confirmed choices while the reviewer filters the table or expands an entry. */
function useReviewSelection(decisionSet: Props['decisionSet']) {
    const { entries } = decisionSet;
    const isAdmin = decisionSet.purpose === 'admin';
    const { t, i18n } = useTranslation();
    const sharedAnswerId = `${useId()}-lessons`;
    const [search, setSearch] = useState('');
    const [filters, setFilters] = useState<FilterValues>({});
    const [selection, setSelection] = useState<RowSelectionState>(() =>
        Object.fromEntries(entries.map(({ id }) => [id, true])),
    );
    const [sharedAnswer, setSharedAnswer] = useState<LessonAnswer>({
        isRemovingCheck: null,
        note: '',
    });
    const [ownAnswers, setOwnAnswers] = useState<Record<string, LessonAnswer>>(
        () =>
            Object.fromEntries(
                entries
                    .filter(
                        (entry) =>
                            isApprovedLesson(entry) &&
                            entry.is_marked_removing_check,
                    )
                    .map(({ id }) => [id, { isRemovingCheck: true, note: '' }]),
            ),
    );
    const [expanded, setExpanded] = useState<ExpandedState>(() =>
        Object.fromEntries(
            entries
                .filter(
                    (entry) =>
                        isAdmin ||
                        entries.length === 1 ||
                        entry.summary?.risk === 'high' ||
                        (!decisionSet.is_prepared_in_browser &&
                            entries.length > MAX_FOLDED_ENTRIES &&
                            entry.decision === 'approve' &&
                            entry.summary?.risk === 'medium') ||
                        (isApprovedLesson(entry) &&
                            entry.is_marked_removing_check),
                )
                .map(({ id }) => [id, true]),
        ),
    );
    const answerFor = (id: string): LessonAnswer =>
        ownAnswers[id] ?? sharedAnswer;
    const ticked = entries.filter(({ id }) => selection[id]);
    const approvedLessons = ticked.filter(isApprovedLesson);
    const unanswered = approvedLessons.filter(
        ({ id }) => !isLessonAnswered(answerFor(id)),
    );
    const hasMissingSharedNote =
        sharedAnswer.isRemovingCheck === true &&
        !isLessonAnswered(sharedAnswer) &&
        approvedLessons.some(({ id }) => !(id in ownAnswers));
    const clearFilters = (): void => {
        setSearch('');
        setFilters({});
    };
    const needsOwnAnswer = (entry: ReviewDecisionEntryData): boolean =>
        isApprovedLesson(entry) &&
        entry.id in ownAnswers &&
        !isLessonAnswered(ownAnswers[entry.id]);
    const searchText = search.trim().toLocaleLowerCase(i18n.language);
    const shown = entries.filter(
        (entry) =>
            (!filters.decision || entry.decision === filters.decision) &&
            (!filters.product || entry.product_name === filters.product) &&
            (!filters.risk || entry.summary?.risk === filters.risk) &&
            (!filters.needsOwnAnswer || needsOwnAnswer(entry)) &&
            (!searchText ||
                [entryTitle(entry, t), entry.product_name, entry.label].some(
                    (value) =>
                        value
                            ?.toLocaleLowerCase(i18n.language)
                            .includes(searchText),
                )),
    );

    const explainEntry = (id: string): void => {
        flushSync(() => {
            setExpanded((current) =>
                current === true ? current : { ...current, [id]: true },
            );
        });
        document.getElementById(lessonNoteId(id))?.focus();
    };

    return {
        sharedAnswerId,
        search,
        setSearch,
        filters,
        setFilters,
        selection,
        setSelection,
        sharedAnswer,
        setSharedAnswer,
        ownAnswers,
        setOwnAnswers,
        expanded,
        setExpanded,
        answerFor,
        ticked,
        approvedLessons,
        unanswered,
        hasMissingSharedNote,
        clearFilters,
        needsOwnAnswer,
        shown,
        explainEntry,
    };
}

/** Submits the verified selection through Inertia's shared identity-confirmation client. */
function useReviewConfirmation(
    setId: string,
    ticked: ReviewDecisionEntryData[],
    approvedLessons: ReviewDecisionEntryData[],
    answerFor: (id: string) => LessonAnswer,
) {
    const { t } = useTranslation();
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [error, setError] = useState<string>();
    const submit = (): void => {
        setError(undefined);
        router.post(
            confirm.url(setId),
            {
                entry_ids: ticked.map(({ id }) => id),
                lesson_answers: approvedLessons.map(({ id }) => {
                    const { isRemovingCheck, note } = answerFor(id);
                    return {
                        entry_id: id,
                        is_removing_check: isRemovingCheck,
                        note: isRemovingCheck ? note : null,
                    };
                }),
            },
            {
                onStart: () => setIsSubmitting(true),
                onFinish: () => setIsSubmitting(false),
                onError: (errors) => setError(Object.values(errors)[0]),
                onHttpException: (response) => {
                    if (response.status !== 423 && response.status !== 504) {
                        return;
                    }

                    setError(
                        t(
                            response.status === 423
                                ? 'review.decisions.identityRequired'
                                : 'review.decisions.confirmationFailed',
                        ),
                    );
                    return false;
                },
                onNetworkError: () => {
                    setError(t('review.decisions.confirmationFailed'));
                    return false;
                },
            },
        );
    };

    return { error, isSubmitting, submit };
}

/** The saved selection survives filters and can be confirmed once, including entries outside the current view. */
export default function ReviewDecisions(props: Props) {
    const { id, state } = props.decisionSet;

    return (
        <ReviewDecisionSetView
            key={id + (state === 'preparing' ? ':preparing' : '')}
            {...props}
        />
    );
}

/** Initializes the selection when a preparing set first becomes reviewable. */
function ReviewDecisionSetView({ decisionSet, leftOut }: Props) {
    const { t, i18n } = useTranslation();
    const { entries, state, problem } = decisionSet;
    const isPreparing = state === 'preparing';
    const canConfirm = state === 'waiting' && problem === null;
    const isApplying = state === 'queued' || state === 'processing';
    const shouldPoll = isPreparing || isApplying;
    const isAdmin = decisionSet.purpose === 'admin';
    const { start, stop } = usePoll(
        REVIEW_POLL_INTERVAL_MS,
        { only: ['decisionSet'] },
        { autoStart: false },
    );
    useEffect(() => {
        if (shouldPoll) {
            start();
            return stop;
        }
    }, [shouldPoll, start, stop]);

    const {
        sharedAnswerId,
        search,
        setSearch,
        filters,
        setFilters,
        selection,
        setSelection,
        sharedAnswer,
        setSharedAnswer,
        ownAnswers,
        setOwnAnswers,
        expanded,
        setExpanded,
        answerFor,
        ticked,
        approvedLessons,
        unanswered,
        hasMissingSharedNote,
        clearFilters,
        needsOwnAnswer,
        shown,
        explainEntry,
    } = useReviewSelection(decisionSet);
    const { error, isSubmitting, submit } = useReviewConfirmation(
        decisionSet.id,
        ticked,
        approvedLessons,
        answerFor,
    );
    const words = isAdmin
        ? 'review.decisions.admin'
        : decisionSet.is_prepared_in_browser
          ? 'review.decisions.own'
          : 'review.decisions';
    const hasFailures =
        !isAdmin &&
        state === 'confirmed' &&
        entries.some(({ result }) => result === 'failed');
    const notice =
        problem ??
        (state === 'waiting' || shouldPoll
            ? null
            : hasFailures
              ? 'completed_with_failures'
              : state);
    const effect = isAdmin
        ? t('review.decisions.admin.effect', { count: ticked.length })
        : new Intl.ListFormat(i18n.language).format(
              REVIEW_DECISIONS.map((decision) => ({
                  decision,
                  count: ticked.filter((entry) => entry.decision === decision)
                      .length,
              }))
                  .filter(({ count }) => count > 0)
                  .map(({ decision, count }) =>
                      t(`review.decisions.effect.${decision}`, { count }),
                  ),
          );
    return (
        <AppLayout
            breadcrumbs={[
                { title: t('review.title'), href: reviewIndex.url() },
                { title: t(`${words}.title`), href: show.url(decisionSet.id) },
            ]}
            headerActions={
                canConfirm ? (
                    <Button
                        type="button"
                        disabled={
                            isSubmitting ||
                            ticked.length === 0 ||
                            unanswered.length > 0
                        }
                        onClick={submit}
                    >
                        {ticked.length === 0 || unanswered.length > 0
                            ? t(`${words}.title`)
                            : effect}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t(`${words}.title`)} />
            <PageLayout
                scrollContent
                description={t(
                    canConfirm
                        ? `${words}.description`
                        : `${words}.closedDescription`,
                )}
            >
                <div className="space-y-4">
                    <LeftOutEntries entries={leftOut} hasList />
                    <DecisionSetFacts
                        decisionSet={decisionSet}
                        isBusy={isSubmitting}
                    >
                        {canConfirm && entries.some(({ lesson }) => lesson) ? (
                            <p className="text-sm text-muted-foreground">
                                {t('brain.proposals.lesson.evidence')}
                            </p>
                        ) : null}
                        {canConfirm &&
                        entries.some(
                            (entry) =>
                                isApprovedLesson(entry) &&
                                !entry.is_marked_removing_check,
                        ) ? (
                            <div className="space-y-2">
                                <LessonAnswerFields
                                    id={sharedAnswerId}
                                    label={t(
                                        'review.decisions.allLessonsCheck',
                                    )}
                                    answer={sharedAnswer}
                                    onChange={setSharedAnswer}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t('review.decisions.allLessonsHint')}
                                </p>
                            </div>
                        ) : null}
                        {canConfirm && hasMissingSharedNote ? (
                            <FieldError>
                                {t('review.decisions.explainCheckHint')}
                            </FieldError>
                        ) : null}
                        {isApplying ? (
                            <p role="status" className="text-sm">
                                {t('review.decisions.progress', {
                                    processed: decisionSet.processed_count,
                                    total: decisionSet.entries_count,
                                })}
                            </p>
                        ) : null}
                    </DecisionSetFacts>
                    {notice ? (
                        <Alert
                            variant={
                                notice === 'confirmed' ? 'success' : 'warning'
                            }
                        >
                            <AlertDescription>
                                {t(
                                    `${words}.notice.${notice}`,
                                    t(`review.decisions.notice.${notice}`),
                                )}
                                {state === 'cancelled' ? (
                                    <RevokePreparer
                                        revokeIn={decisionSet.revoke_in}
                                    />
                                ) : null}
                            </AlertDescription>
                        </Alert>
                    ) : null}
                    {error ? <FieldError>{error}</FieldError> : null}
                    {!isPreparing ? (
                        <div className="space-y-4">
                            <FilterBar
                                search={search}
                                onSearchChange={setSearch}
                                searchPlaceholder={t('review.decisions.search')}
                                filters={
                                    isAdmin
                                        ? []
                                        : reviewFilters(t, entries, canConfirm)
                                }
                                values={filters}
                                onValuesChange={setFilters}
                                onClearAll={clearFilters}
                            />
                            {canConfirm ? (
                                <p
                                    role="status"
                                    className="text-sm text-muted-foreground"
                                >
                                    {t('review.decisions.selected', {
                                        selected: ticked.length,
                                        total: entries.length,
                                    })}
                                </p>
                            ) : null}
                            <DataTable
                                columns={reviewColumns(
                                    t,
                                    canConfirm,
                                    isAdmin,
                                    (entry) =>
                                        canConfirm &&
                                        Boolean(selection[entry.id]) &&
                                        needsOwnAnswer(entry) &&
                                        ownAnswers[entry.id].isRemovingCheck ===
                                            true,
                                    explainEntry,
                                )}
                                data={shown}
                                getRowId={({ id }) => id}
                                rowSelection={
                                    canConfirm ? selection : undefined
                                }
                                onRowSelectionChange={setSelection}
                                expanded={expanded}
                                onExpandedChange={setExpanded}
                                canExpandRow={hasEntryDetails}
                                emptyState={
                                    <FilterBarNoResults
                                        onClearAll={clearFilters}
                                    />
                                }
                                columnPinning={{ left: [], right: [] }}
                                renderExpandedRow={(entry) => (
                                    <div className="space-y-3 py-3 whitespace-normal">
                                        <EntryDetails entry={entry} />
                                        {canConfirm &&
                                        selection[entry.id] &&
                                        isApprovedLesson(entry) ? (
                                            <LessonAnswerFields
                                                id={entry.id}
                                                answer={answerFor(entry.id)}
                                                onChange={(answer) =>
                                                    setOwnAnswers(
                                                        (current) => ({
                                                            ...current,
                                                            [entry.id]: answer,
                                                        }),
                                                    )
                                                }
                                            />
                                        ) : null}
                                    </div>
                                )}
                            />
                        </div>
                    ) : null}
                </div>
            </PageLayout>
        </AppLayout>
    );
}
