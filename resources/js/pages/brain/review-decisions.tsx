import { Head, router } from '@inertiajs/react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    isApprovedLesson,
    isLessonAnswered,
    LessonAnswerFields,
    ReviewDecisionEntry,
} from '@/components/brain/review-decision-entry';
import type {
    LessonAnswer,
    ReviewDecisionEntryData,
} from '@/components/brain/review-decision-entry';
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
};

const DECISIONS = ['approve', 'reject', 'dismiss'] as const;

/**
 * Where a person confirms, once, the decisions or admin changes their agent prepared, or the
 * proposals they selected under Review. Everything here comes from
 * the server's own reading of each change. The agent's words appear only as its note.
 */
export default function ReviewDecisions({ decisionSet }: Props) {
    const { t, i18n } = useTranslation();
    const { entries, state, problem } = decisionSet;
    const canConfirm = state === 'waiting' && problem === null;
    const selectAllId = useId();
    // The person confirms what was prepared as one list, so everything starts ticked.
    const [untickedIds, setUntickedIds] = useState<string[]>([]);
    const [sharedAnswer, setSharedAnswer] = useState<LessonAnswer>({
        isRemovingCheck: false,
        note: '',
    });
    // Lessons answered on their own keep that answer when the shared one changes.
    const [ownAnswers, setOwnAnswers] = useState<Record<string, LessonAnswer>>(
        {},
    );
    const answerFor = (id: string): LessonAnswer =>
        ownAnswers[id] ?? sharedAnswer;
    const [isProcessing, setIsProcessing] = useState(false);
    const [error, setError] = useState<string>();
    const ticked = entries.filter((entry) => !untickedIds.includes(entry.id));
    const isAdmin = decisionSet.purpose === 'admin';
    const approvedLessons = ticked.filter(isApprovedLesson);
    const isAnswered = approvedLessons.every(({ id }) =>
        isLessonAnswered(answerFor(id)),
    );
    // Access, deletions and high risk are never behind a click, and neither is a single entry.
    const openIds = entries
        .filter(
            ({ summary }) =>
                isAdmin || entries.length === 1 || summary?.risk === 'high',
        )
        .map(({ id }) => id);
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
                            isProcessing || ticked.length === 0 || !isAnswered
                        }
                        onClick={submit}
                    >
                        {ticked.length === 0
                            ? t('review.decisions.nothingSelected')
                            : isAnswered
                              ? effect
                              : t('review.decisions.answerLessons')}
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
                    {canConfirm &&
                    entries.filter(isApprovedLesson).length > 1 ? (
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
                            <span className="text-sm text-muted-foreground">
                                {t('review.decisions.selected', {
                                    selected: ticked.length,
                                    total: entries.length,
                                })}
                            </span>
                        </div>
                    ) : null}
                    <Accordion type="multiple" defaultValue={openIds} asChild>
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
