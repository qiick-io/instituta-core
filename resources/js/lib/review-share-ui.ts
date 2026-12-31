import type { ReviewCountsShare } from '@/lib/review-tab-counts';

/** True while the deferred `review` prop is still loading and nothing is held yet. */
export function isReviewCountsPlaceholder(
    review: ReviewCountsShare | undefined,
    heldReview: ReviewCountsShare | undefined,
    isReviewRescued: boolean,
    isReviewDeferLoading: boolean,
): boolean {
    return (
        !isReviewRescued &&
        review === undefined &&
        heldReview === undefined &&
        isReviewDeferLoading
    );
}

/** Sidebar review badge for deferred totals. */
export function resolveReviewNavBadge(
    review: ReviewCountsShare | undefined,
    heldReview: ReviewCountsShare | undefined,
    isReviewRescued: boolean,
    isReviewCountPlaceholder: boolean,
): { badgeCount: number; isBadgeCountPending: boolean } {
    if (isReviewRescued) {
        return { badgeCount: 0, isBadgeCountPending: false };
    }

    const reviewCounts = review ?? heldReview;

    return {
        badgeCount: reviewCounts
            ? reviewCounts.open_proposals + reviewCounts.open_gaps
            : 0,
        isBadgeCountPending: isReviewCountPlaceholder,
    };
}
