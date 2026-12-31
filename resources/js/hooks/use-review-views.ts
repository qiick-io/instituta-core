import { usePage } from '@inertiajs/react';
import { BookOpen, CircleHelp, FilePenLine, List } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import {
    heldBadgePermissionKey,
    heldReviewShare,
} from '@/lib/held-shared-badges';
import {
    resolveReviewTabCount,
    type ReviewKind,
} from '@/lib/review-tab-counts';
import { index as proposalsIndex } from '@/routes/review/proposals';

export type { ReviewKind };

/** Review views shared by the tabs and command palette. */
export function useReviewViews(query?: Record<string, string>) {
    const { t } = useTranslation();
    const { auth, review, instituta } = usePage().props;
    const perimeter = instituta.perimeter;
    const heldReview = heldReviewShare(
        auth.user?.id ?? null,
        perimeter ? `${perimeter.scope_type}:${perimeter.scope_id}` : null,
        heldBadgePermissionKey(perimeter?.role ?? null, auth.permissions),
        review,
    );
    const href = (kind: ReviewKind) =>
        proposalsIndex.url({
            query: { ...query, kind: kind === 'all' ? null : kind },
        });

    return [
        {
            value: 'all' as const,
            href: href('all'),
            icon: List,
            label: t('review.tabs.all'),
            ...resolveReviewTabCount('all', review, heldReview),
        },
        {
            value: 'proposal' as const,
            href: href('proposal'),
            icon: FilePenLine,
            label: t('review.tabs.proposals'),
            ...resolveReviewTabCount('proposal', review, heldReview),
        },
        {
            value: 'lesson' as const,
            href: href('lesson'),
            icon: BookOpen,
            label: t('review.tabs.lessons'),
            ...resolveReviewTabCount('lesson', review, heldReview),
        },
        {
            value: 'gap' as const,
            href: href('gap'),
            icon: CircleHelp,
            label: t('review.tabs.gaps'),
            ...resolveReviewTabCount('gap', review, heldReview),
        },
    ] as const;
}
