import { Head, router } from '@inertiajs/react';
import { useId, useState } from 'react';
import { flushSync } from 'react-dom';
import { useTranslation } from 'react-i18next';
import {
    isApprovedLesson,
    isLessonAnswered,
    LessonAnswerFields,
    lessonNoteId,
    ReviewDecisionEntry,
} from '@/components/brain/review-decision-entry';
import type {
    LessonAnswer,
    ReviewDecisionEntryData,
} from '@/components/brain/review-decision-entry';
import { LeftOutEntries } from '@/components/brain/left-out-entries';
import type { LeftOutEntry } from '@/components/brain/left-out-entries';
import { PageLayout } from '@/components/layout/page-layout';
import { Accordion } from '@/components/ui/accordion';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { FieldError } from '@/components/ui/field';
import AppLayout from '@/layouts/app-layout';
import { appLocale } from '@/lib/format';
import { index as reviewIndex } from '@/routes/review';
import { confirm, show } from '@/routes/review/decisions';

type Props = {
    decisionSet: {
        id: string;
        purpose: 'review' | 'admin';
        is_prepared_in_browser: boolean;
        state: 'waiting' | 'confirmed' | 'expired' | 'stale';
        scope: string | null;
        key_name: string | null;
        expires_at: string;
        problem: 'access_lost' | 'key_inactive' | 'changed' | 'blocked' | null;
        entries: ReviewDecisionEntryData[];
    };
    /** Rows this person selected that are not in the set. */
    leftOut: LeftOutEntry[];
};

const DECISIONS = ['approve', 'reject', 'dismiss'] as const;

/**
 * Where a person confirms, once, the decisions or admin changes their agent prepared, or the
 * proposals they selected under Review. Everything here comes from
 * the server's own reading of each change. The agent's words appear only as its note.
 */
export default function ReviewDecisions({ decisionSet, leftOut }: Props) {
    const { t, i18n } = useTranslation();
    const { entries, state, problem } = decisionSet;
    const canConfirm = state === 'waiting' && problem === null;
    const selectAllId = useId();
    // The person confirms what was prepared as one list, so everything starts ticked.
    const [untickedIds, setUntickedIds] = useState<string[]>([]);
    const [sharedAnswer, setSharedAnswer] = useState<LessonAnswer>({
        isRemovingCheck: null,
        note: '',
    });
    // Lessons answered on their own keep that answer when the shared one changes. One that the
    // agent marked is among them from the start, so the shared answer never covers it.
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
    const answerFor = (id: string): LessonAnswer =>
        ownAnswers[id] ?? sharedAnswer;
    const [isProcessing, setIsProcessing] = useState(false);
    const [error, setError] = useState<string>();
    const ticked = entries.filter((entry) => !untickedIds.includes(entry.id));
    const isAdmin = decisionSet.purpose === 'admin';
    const approvedLessons = ticked.filter(isApprovedLesson);
    const unanswered = approvedLessons.filter(
        ({ id }) => !isLessonAnswered(answerFor(id)),
    );
    // Every open question has a choice, and only an explanation is missing.
    const missingNote = unanswered.every(
        ({ id }) => answerFor(id).isRemovingCheck,
    )
        ? unanswered[0]
        : undefined;
    // Access, deletions, high risk and marked lessons are never behind a click, and neither is a single entry.
    const [openIds, setOpenIds] = useState<string[]>(() =>
        entries
            .filter(
                (entry) =>
                    isAdmin ||
                    entries.length === 1 ||
                    entry.summary?.risk === 'high' ||
                    (isApprovedLesson(entry) && entry.is_marked_removing_check),
            )
            .map(({ id }) => id),
    );
    // Admin changes say what they do, and no agent took part in a selection under Review.
    const words = isAdmin
        ? 'review.decisions.admin'
        : decisionSet.is_prepared_in_browser
          ? 'review.decisions.own'
          : 'review.decisions';
    const reviewEffect = new Intl.ListFormat(i18n.language).format(
        DECISIONS.map((decision) => ({
            decision,
            count: ticked.filter((entry) => entry.decision === decision).length,
        }))
            .filter(({ count }) => count > 0)
            .map(({ decision, count }) =>
                t(`review.decisions.effect.${decision}`, { count }),
            ),
    );
    const effect = isAdmin
        ? t('review.decisions.admin.effect', { count: ticked.length })
        : reviewEffect;
    const expiryTime = new Intl.DateTimeFormat(appLocale(), {
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(decisionSet.expires_at));
    const notice = problem ?? (state === 'waiting' ? null : state);

    /** Leads to the empty explanation, and opens its card first. */
    const showMissingNote = (id: string): void => {
        const isOwn = id in ownAnswers;
        if (isOwn) {
            flushSync(() =>
                setOpenIds((current) => [...new Set([...current, id])]),
            );
        }
        document
            .getElementById(lessonNoteId(isOwn ? id : `${selectAllId}-lessons`))
            ?.focus();
    };

    const submit = (): void => {
        setError(undefined);
        router.post(
            confirm.url(decisionSet.id),
            {
                entry_ids: ticked.map((entry) => entry.id),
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
                onStart: () => setIsProcessing(true),
                onFinish: () => setIsProcessing(false),
                onError: (errors) => setError(Object.values(errors)[0]),
            },
        );
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('review.title'), href: reviewIndex.url() },
                {
                    title: t(`${words}.title`),
                    href: show.url(decisionSet.id),
                },
            ]}
            headerActions={
                canConfirm ? (
                    <Button
                        type="button"
                        disabled={
                            isProcessing ||
                            ticked.length === 0 ||
                            (unanswered.length > 0 && !missingNote)
                        }
                        onClick={() =>
                            missingNote
                                ? showMissingNote(missingNote.id)
                                : submit()
                        }
                    >
                        {ticked.length === 0
                            ? t('review.decisions.nothingSelected')
                            : unanswered.length === 0
                              ? effect
                              : t(
                                    missingNote
                                        ? 'review.decisions.explainCheck'
                                        : 'review.decisions.answerLessons',
                                )}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t(`${words}.title`)} />
            <PageLayout
                description={t(
                    canConfirm
                        ? `${words}.description`
                        : `${words}.closedDescription`,
                )}
                subheader={
                    <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <Badge variant="secondary">
                            {t(`review.decisions.state.${state}`)}
                        </Badge>
                        {decisionSet.scope ? (
                            <span>{decisionSet.scope}</span>
                        ) : null}
                        {decisionSet.key_name ? (
                            <span>
                                {t('review.decisions.preparedWith', {
                                    key: decisionSet.key_name,
                                })}
                            </span>
                        ) : null}
                        {state === 'waiting' ? (
                            <span>
                                {t('review.decisions.expiresAt', {
                                    time: expiryTime,
                                })}
                            </span>
                        ) : null}
                    </div>
                }
                scrollContent
            >
                <div className="space-y-4">
                    <LeftOutEntries entries={leftOut} hasList />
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
                            </AlertDescription>
                        </Alert>
                    ) : null}
                    {error ? <FieldError>{error}</FieldError> : null}
                    {entries.some(({ lesson }) => lesson) ? (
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
                                id={`${selectAllId}-lessons`}
                                label={t('review.decisions.allLessonsCheck')}
                                answer={sharedAnswer}
                                onChange={setSharedAnswer}
                            />
                            <p className="text-xs text-muted-foreground">
                                {t('review.decisions.allLessonsHint')}
                            </p>
                        </div>
                    ) : null}
                    {canConfirm && entries.length > 1 ? (
                        <div className="flex items-center gap-3 px-4">
                            <Checkbox
                                id={selectAllId}
                                aria-describedby={`${selectAllId}-count`}
                                checked={
                                    ticked.length === entries.length ||
                                    (ticked.length > 0 && 'indeterminate')
                                }
                                onCheckedChange={(value) =>
                                    setUntickedIds(
                                        value === true
                                            ? []
                                            : entries.map(({ id }) => id),
                                    )
                                }
                            />
                            <label htmlFor={selectAllId} className="text-sm">
                                {t('a11y.selectAll')}
                            </label>
                            <span
                                id={`${selectAllId}-count`}
                                className="text-sm text-muted-foreground"
                            >
                                {t('review.decisions.selected', {
                                    selected: ticked.length,
                                    total: entries.length,
                                })}
                            </span>
                        </div>
                    ) : null}
                    <Accordion
                        type="multiple"
                        value={openIds}
                        onValueChange={setOpenIds}
                        asChild
                    >
                        <ul className="space-y-3">
                            {entries.map((entry) => (
                                <ReviewDecisionEntry
                                    key={entry.id}
                                    entry={entry}
                                    isTicked={!untickedIds.includes(entry.id)}
                                    answer={answerFor(entry.id)}
                                    onAnswerChange={(answer) =>
                                        setOwnAnswers((current) => ({
                                            ...current,
                                            [entry.id]: answer,
                                        }))
                                    }
                                    onTickedChange={
                                        canConfirm
                                            ? (isTicked) =>
                                                  setUntickedIds((current) =>
                                                      isTicked
                                                          ? current.filter(
                                                                (id) =>
                                                                    id !==
                                                                    entry.id,
                                                            )
                                                          : [
                                                                ...current,
                                                                entry.id,
                                                            ],
                                                  )
                                            : undefined
                                    }
                                />
                            ))}
                        </ul>
                    </Accordion>
                </div>
            </PageLayout>
        </AppLayout>
    );
}
