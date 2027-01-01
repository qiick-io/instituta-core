import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    LessonDetails,
    LessonTakeaway,
    type LessonGroup,
} from '@/components/brain/lesson-review-view';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { show, update as decide } from '@/routes/review/proposals';

/** Similar drafts to read side by side. Each one is opened and decided on its own page. */
export function SimilarLessons({
    similar,
}: {
    similar: LessonGroup['similar'];
}) {
    const { t } = useTranslation();

    return (
        <section className="space-y-3">
            <h2 className="text-sm font-medium">
                {t('brain.proposals.lesson.similarTitle', {
                    count: similar.length,
                })}
            </h2>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.similarHint')}
            </p>
            <ul className="space-y-3">
                {similar.map((draft) => (
                    <li
                        key={draft.proposal_id}
                        className="space-y-3 rounded-xl border border-sidebar-border/70 p-3 dark:border-sidebar-border"
                    >
                        <LessonTakeaway takeaway={draft.takeaway} />
                        <LessonDetails lesson={{ ...draft, evidence: null }} />
                        <Button asChild variant="outline" size="sm">
                            <Link
                                href={show(draft.proposal_id)}
                                aria-label={t(
                                    'brain.proposals.lesson.openSimilarLabel',
                                    { takeaway: draft.takeaway },
                                )}
                            >
                                {t('brain.proposals.lesson.openSimilar')}
                            </Link>
                        </Button>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** Published lessons this draft may repeat. Choosing one rejects the draft and keeps its tasks. */
export function RepeatedLessons({
    proposalId,
    published,
}: {
    proposalId: string;
    published: LessonGroup['published'];
}) {
    const { t } = useTranslation();
    const { instanceSettings } = usePage().props;
    const [error, setError] = useState<string>();

    return (
        <section className="space-y-3">
            <h2 className="text-sm font-medium">
                {t('brain.proposals.lesson.repeats.title')}
            </h2>
            <p className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.repeats.hint')}
            </p>
            <ul className="space-y-3">
                {published.map((lesson) => (
                    <li
                        key={lesson.id}
                        className="space-y-3 rounded-xl border border-sidebar-border/70 p-3 text-sm dark:border-sidebar-border"
                    >
                        <LessonTakeaway takeaway={lesson.takeaway} />
                        <div>
                            <p className="text-xs text-muted-foreground">
                                {instanceSettings?.isLessonIndexEnabled
                                    ? t('brain.proposals.lesson.whenItApplies')
                                    : t('brain.proposals.lesson.situation')}
                            </p>
                            <blockquote className="wrap-anywhere whitespace-pre-wrap">
                                {lesson.situation}
                            </blockquote>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            aria-label={t(
                                'brain.proposals.lesson.repeats.countLabel',
                                { takeaway: lesson.takeaway },
                            )}
                            onClick={() =>
                                router.patch(
                                    decide.url(proposalId),
                                    {
                                        status: 'rejected',
                                        repeated_lesson_id: lesson.id,
                                    },
                                    {
                                        onError: (errors) =>
                                            setError(Object.values(errors)[0]),
                                    },
                                )
                            }
                        >
                            {t('brain.proposals.lesson.repeats.count')}
                        </Button>
                    </li>
                ))}
            </ul>
            <FieldError>{error}</FieldError>
        </section>
    );
}
