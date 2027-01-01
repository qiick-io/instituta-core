import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { ExternalLink } from '@/components/external-link';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';

export type LessonReview = {
    activity_type: string;
    outcome_kind: 'mistake' | 'success';
    situation: string;
    what_happened: string;
    takeaway: string;
    scope: { product_id: string };
    product_name?: string;
    expires_at: string;
    evidence: { title: string; href: string }[] | null;
    review_hash?: string;
    cases?: {
        title: string;
        href: string;
        signal: string | null;
        evidence: { title: string; href: string }[];
    }[];
};

export type LessonGroup = {
    signal: string | null;
    occurrence_count: number;
    similar: (Omit<LessonReview, 'evidence' | 'review_hash'> & {
        proposal_id: string;
    })[];
    published: PublishedLesson[];
};

type PublishedLesson = Pick<LessonReview, 'situation' | 'takeaway'> & {
    id: string;
};

type LessonText = Omit<LessonReview, 'evidence' | 'review_hash'>;

export type LessonFact = [label: string, value: ReactNode];

/** What agents receive once the lesson is approved, set apart from the rest of its text. */
export function LessonTakeaway({
    id,
    takeaway,
    isProminent = false,
}: {
    id?: string;
    takeaway: string;
    /** On the page of a single lesson the takeaway is the headline. */
    isProminent?: boolean;
}) {
    const { t } = useTranslation();
    const Label = isProminent ? 'h2' : 'p';

    return (
        <div
            className={cn(
                'rounded-lg bg-muted px-3 py-2 text-sm',
                isProminent && 'border-s-4 border-primary px-4 py-3',
            )}
        >
            <Label className="text-xs text-muted-foreground">
                {t('brain.proposals.lesson.recall')}
            </Label>
            <blockquote
                id={id}
                className={cn(
                    'font-medium wrap-anywhere whitespace-pre-wrap',
                    isProminent && 'mt-1 text-lg',
                )}
            >
                {takeaway}
            </blockquote>
        </div>
    );
}

/** Short facts as a grid of labels and values. */
export function LessonFactGrid({ facts }: { facts: LessonFact[] }) {
    return (
        <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm lg:grid-cols-4">
            {facts.map(([label, value]) => (
                <div key={label} className="min-w-0">
                    <dt className="text-xs text-muted-foreground">{label}</dt>
                    <dd className="wrap-anywhere">{value}</dd>
                </div>
            ))}
        </dl>
    );
}

export function useLessonFacts(lesson: LessonText | null): LessonFact[] {
    const { t } = useTranslation();

    if (!lesson) {
        return [];
    }

    return [
        [
            t('brain.proposals.lesson.activity'),
            t(`brain.proposals.lesson.activities.${lesson.activity_type}`),
        ],
        [
            t('brain.proposals.lesson.outcome'),
            t(`brain.proposals.lesson.outcomes.${lesson.outcome_kind}`),
        ],
        [
            t('brain.proposals.lesson.product'),
            lesson.product_name ?? lesson.scope.product_id,
        ],
        [
            t('brain.proposals.lesson.expiry'),
            <time key="expiry" dateTime={lesson.expires_at}>
                {formatDateTime(lesson.expires_at)}
            </time>,
        ],
    ];
}

/** Situation and result, always quoted, next to each other where there is room. */
export function LessonAccount({ lesson }: { lesson: LessonText }) {
    const { t } = useTranslation();
    const { instanceSettings } = usePage().props;
    const isLessonIndexEnabled = instanceSettings?.isLessonIndexEnabled;
    const quotes: [label: string, text: string, help?: string][] = [
        [
            isLessonIndexEnabled
                ? t('brain.proposals.lesson.whenItApplies')
                : t('brain.proposals.lesson.situation'),
            lesson.situation,
            isLessonIndexEnabled
                ? t('brain.proposals.lesson.situationReview')
                : undefined,
        ],
        [t('brain.proposals.lesson.whatHappened'), lesson.what_happened],
    ];

    return (
        <dl className="grid gap-x-6 gap-y-3 text-sm md:grid-cols-2">
            {quotes.map(([label, text, help]) => (
                <div key={label} className="min-w-0">
                    <dt className="text-xs text-muted-foreground">{label}</dt>
                    <dd>
                        <blockquote className="wrap-anywhere whitespace-pre-wrap">
                            {text}
                        </blockquote>
                        {help && (
                            <p className="mt-1 text-xs text-muted-foreground">
                                {help}
                            </p>
                        )}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/** The records at the revisions that support the lesson. */
export function LessonRecords({
    evidence,
}: {
    evidence: NonNullable<LessonReview['evidence']>;
}) {
    return (
        <ul className="divide-y rounded-lg border text-sm">
            {evidence.map((record) => (
                <li key={record.href} className="px-3 py-2">
                    <ExternalLink
                        href={record.href}
                        className="min-w-0 wrap-anywhere text-foreground underline"
                    >
                        {record.title}
                    </ExternalLink>
                </li>
            ))}
        </ul>
    );
}

/** Cases are quoted task records with independently pinned evidence. */
export function LessonCases({ cases }: { cases?: LessonReview['cases'] }) {
    const { t } = useTranslation();

    if (!cases?.length) {
        return null;
    }

    return (
        <details className="space-y-2 rounded-lg border p-3 text-sm">
            <summary className="cursor-pointer font-medium">
                {t('brain.proposals.lesson.occurrences', {
                    count: cases.length,
                })}
            </summary>
            <ul className="divide-y">
                {cases.map((record) => (
                    <li key={record.href} className="space-y-2 py-2">
                        <ExternalLink
                            href={record.href}
                            className="wrap-anywhere underline"
                        >
                            {record.title}
                        </ExternalLink>
                        {record.signal && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    `brain.proposals.lesson.signals.${record.signal}`,
                                )}
                            </p>
                        )}
                        {record.evidence.length > 0 && (
                            <LessonRecords evidence={record.evidence} />
                        )}
                    </li>
                ))}
            </ul>
        </details>
    );
}

/** Everything about a lesson except its takeaway, with the records that support it. */
export function LessonDetails({ lesson }: { lesson: LessonReview }) {
    const { t } = useTranslation();
    const facts = useLessonFacts(lesson);

    return (
        <>
            <LessonFactGrid facts={facts} />
            <LessonAccount lesson={lesson} />
            <LessonCases cases={lesson.cases} />
            {lesson.evidence ? (
                <div className="space-y-1">
                    <p className="text-xs text-muted-foreground">
                        {t('brain.proposals.lesson.taskRecords')}
                    </p>
                    <LessonRecords evidence={lesson.evidence} />
                </div>
            ) : null}
        </>
    );
}
