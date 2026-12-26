import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { show } from '@/routes/review/proposals';

export type ReadyLesson = {
    proposal_id: string;
    takeaway: string;
    product_name: string;
    cases: number;
    helped: number;
    repeats: number;
    new_mistakes: number;
};

/** Published lessons that have proved enough to end, with the two ways to end them. */
export function ReadyLessons({ lessons }: { lessons: ReadyLesson[] }) {
    const { t } = useTranslation();

    if (lessons.length === 0) {
        return null;
    }

    return (
        <section
            aria-labelledby="ready-lessons"
            className="mb-4 space-y-3 rounded-lg border p-4"
        >
            <div className="space-y-1">
                <h2 id="ready-lessons" className="text-sm font-medium">
                    {t('brain.proposals.lesson.ready.title')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t('brain.proposals.lesson.ready.description')}
                </p>
            </div>
            <ul className="divide-y">
                {lessons.map((lesson) => (
                    <li
                        key={lesson.proposal_id}
                        className="flex flex-wrap items-center justify-between gap-3 py-3 last:pb-0"
                    >
                        <div className="min-w-0 flex-1 basis-64 space-y-1 text-sm">
                            <Link
                                href={show(lesson.proposal_id)}
                                className="font-medium wrap-anywhere underline-offset-4 hover:underline"
                            >
                                {lesson.takeaway}
                            </Link>
                            <p className="text-xs text-muted-foreground">
                                {[
                                    lesson.product_name,
                                    t('brain.proposals.lesson.ready.cases', {
                                        count: lesson.cases,
                                    }),
                                    t('brain.proposals.lesson.ready.helped', {
                                        count: lesson.helped,
                                    }),
                                    t('brain.proposals.lesson.ready.repeats', {
                                        count: lesson.repeats,
                                    }),
                                    t(
                                        'brain.proposals.lesson.ready.newMistakes',
                                        { count: lesson.new_mistakes },
                                    ),
                                ].join(' · ')}
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {(
                                ['fixed_at_source', 'promoted_to_rule'] as const
                            ).map((ending) => (
                                <Button
                                    key={ending}
                                    asChild
                                    size="sm"
                                    variant={
                                        ending === 'fixed_at_source'
                                            ? 'primary-outline'
                                            : 'outline'
                                    }
                                >
                                    <Link
                                        href={show(lesson.proposal_id, {
                                            query: { ending },
                                        })}
                                        aria-label={t(
                                            `brain.proposals.lesson.ready.endLabel.${ending}`,
                                            { takeaway: lesson.takeaway },
                                        )}
                                    >
                                        {t(
                                            `brain.proposals.lesson.ready.end.${ending}`,
                                        )}
                                    </Link>
                                </Button>
                            ))}
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}
