import { usePage, useProp } from '@inertiajs/react';
import {
    heldBadgePermissionKey,
    heldReviewShare,
} from '@/lib/held-shared-badges';
import {
    isReviewCountsPlaceholder,
    resolveReviewNavBadge,
} from '@/lib/review-share-ui';
import type { ReviewCountsShare } from '@/lib/review-tab-counts';

/**
 * Shared deferred `review` state for tab and sidebar badges (held totals, rescue,
 * and placeholder skeletons).
 */
export function useReviewShareBinding() {
    const page = usePage();
    const { auth, review, instituta } = page.props;
    const isReviewRescued = page.rescuedProps?.includes('review') ?? false;
    const { loading: isReviewDeferLoading } =
        useProp<ReviewCountsShare>('review');
    const perimeter = instituta.perimeter;
    const heldReview = heldReviewShare(
        auth.user?.id ?? null,
        perimeter ? `${perimeter.scope_type}:${perimeter.scope_id}` : null,
        heldBadgePermissionKey(perimeter?.role ?? null, auth.permissions),
        review,
    );
    const isReviewCountPlaceholder = isReviewCountsPlaceholder(
        review,
        heldReview,
        isReviewRescued,
        isReviewDeferLoading,
    );
    const reviewNavBadge = resolveReviewNavBadge(
        review,
        heldReview,
        isReviewRescued,
        isReviewCountPlaceholder,
    );

    return {
        review,
        heldReview,
        isReviewRescued,
        isReviewCountPlaceholder,
        reviewNavBadge,
    };
}
