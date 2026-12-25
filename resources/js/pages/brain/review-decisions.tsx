import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    isLessonAnswered,
    ReviewDecisionEntry,
} from '@/components/brain/review-decision-entry';
import type {
    LessonAnswer,
    ReviewDecisionEntryData,
} from '@/components/brain/review-decision-entry';
import { LeftOutEntries } from '@/components/brain/left-out-entries';
import type { LeftOutEntry } from '@/components/brain/left-out-entries';
import { PageLayout } from '@/components/layout/page-layout';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
    // A lesson starts unticked: the person reads and ticks each one.
    const [untickedIds, setUntickedIds] = useState<string[]>(() =>
        entries.filter(({ kind }) => kind === 'lesson').map(({ id }) => id),
    );
    const [answers, setAnswers] = useState<Record<string, LessonAnswer>>({});
    const [isProcessing, setIsProcessing] = useState(false);
    const [error, setError] = useState<string>();
    const ticked = entries.filter((entry) => !untickedIds.includes(entry.id));
    const isAdmin = decisionSet.purpose === 'admin';
    const isAnswered = ticked.every((entry) =>
        isLessonAnswered(entry, answers[entry.id]),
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

    const submit = (): void => {
        setError(undefined);
        router.post(
            confirm.url(decisionSet.id),
            {
                entry_ids: ticked.map((entry) => entry.id),
                lesson_answers: ticked
                    .filter(
                        ({ kind, decision }) =>
                            kind === 'lesson' && decision === 'approve',
                    )
                    .map(({ id }) => ({
                        entry_id: id,
                        is_removing_check: answers[id]?.isRemovingCheck,
                        note: answers[id]?.isRemovingCheck
                            ? answers[id].note
                            : null,
                    })),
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
                    <ul className="space-y-4">
                        {entries.map((entry) => (
                            <ReviewDecisionEntry
                                key={entry.id}
                                entry={entry}
                                isTicked={!untickedIds.includes(entry.id)}
                                answer={answers[entry.id]}
                                onAnswerChange={(answer) =>
                                    setAnswers((current) => ({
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
                                                                id !== entry.id,
                                                        )
                                                      : [...current, entry.id],
                                              )
                                        : undefined
                                }
                            />
                        ))}
                    </ul>
                </div>
            </PageLayout>
        </AppLayout>
    );
}
