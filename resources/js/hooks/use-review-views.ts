import { usePage } from '@inertiajs/react';
import { BookOpen, CircleHelp, FilePenLine, List } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { index as proposalsIndex } from '@/routes/review/proposals';

export type ReviewKind = 'all' | 'proposal' | 'lesson' | 'gap';

/** Review views shared by the tabs and command palette. */
export function useReviewViews(query?: Record<string, string>) {
    const { t } = useTranslation();
    const { review } = usePage().props;
    const href = (kind: ReviewKind) =>
        proposalsIndex.url({
            query: { ...query, kind: kind === 'all' ? null : kind },
        });

    return [
        {
            value: 'all',
            href: href('all'),
            icon: List,
            label: t('review.tabs.all'),
            count: review && review.open_proposals + review.open_gaps,
        },
        {
            value: 'proposal',
            href: href('proposal'),
            icon: FilePenLine,
            label: t('review.tabs.proposals'),
            count: review && review.open_proposals - review.open_lessons,
        },
        {
            value: 'lesson',
            href: href('lesson'),
            icon: BookOpen,
            label: t('review.tabs.lessons'),
            count: review?.open_lessons,
        },
        {
            value: 'gap',
            href: href('gap'),
            icon: CircleHelp,
            label: t('review.tabs.gaps'),
            count: review?.open_gaps,
        },
    ] as const;
}
