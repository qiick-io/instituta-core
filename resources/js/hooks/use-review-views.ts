import { BookOpen, CircleHelp, FilePenLine, List } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useReviewShareBinding } from '@/hooks/use-review-share-binding';
import {
    resolveReviewTabCount,
    type ReviewKind,
} from '@/lib/review-tab-counts';
import { index as proposalsIndex } from '@/routes/review/proposals';

export type { ReviewKind };

/** Review views shared by the tabs and command palette. */
export function useReviewViews(query?: Record<string, string>) {
    const { t } = useTranslation();
    const { review, heldReview, isReviewRescued, isReviewCountPlaceholder } =
        useReviewShareBinding();
    const href = (kind: ReviewKind) =>
        proposalsIndex.url({
            query: { ...query, kind: kind === 'all' ? null : kind },
        });

    const countFor = (kind: ReviewKind) =>
        resolveReviewTabCount(
            kind,
            review,
            heldReview,
            isReviewRescued,
            isReviewCountPlaceholder,
        );

    return [
        {
            value: 'all' as const,
            href: href('all'),
            icon: List,
            label: t('review.tabs.all'),
            ...countFor('all'),
        },
        {
            value: 'proposal' as const,
            href: href('proposal'),
            icon: FilePenLine,
            label: t('review.tabs.proposals'),
            ...countFor('proposal'),
        },
        {
            value: 'lesson' as const,
            href: href('lesson'),
            icon: BookOpen,
            label: t('review.tabs.lessons'),
            ...countFor('lesson'),
        },
        {
            value: 'gap' as const,
            href: href('gap'),
            icon: CircleHelp,
            label: t('review.tabs.gaps'),
            ...countFor('gap'),
        },
    ] as const;
}
