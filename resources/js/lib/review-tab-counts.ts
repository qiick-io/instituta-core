export type ReviewKind = 'all' | 'proposal' | 'lesson' | 'gap';

export type ReviewCountsShare = {
    open_proposals: number;
    open_lessons: number;
    open_gaps: number;
};

/**
 * Open-item count for one review tab from the shared deferred `review` prop shape.
 */
export function reviewCountForKind(
    kind: ReviewKind,
    review: ReviewCountsShare,
): number {
    switch (kind) {
        case 'all':
            return review.open_proposals + review.open_gaps;
        case 'proposal':
            return review.open_proposals - review.open_lessons;
        case 'lesson':
            return review.open_lessons;
        case 'gap':
            return review.open_gaps;
    }
}

export type ReviewTabCountDisplay = {
    count: number;
    /** True when no resolved or held counts exist yet (skeleton badge only). */
    isCountPlaceholder: boolean;
    /** True when the deferred prop was rescued and tab badges must stay hidden. */
    isCountSuppressed: boolean;
};

/**
 * Tab badge value while Inertia defers `review`: use the last held counts, or a
 * width-stable placeholder until the first payload arrives.
 */
export function resolveReviewTabCount(
    kind: ReviewKind,
    deferredReview: ReviewCountsShare | undefined,
    heldReview: ReviewCountsShare | undefined,
    isReviewRescued: boolean,
    isReviewCountPlaceholder: boolean,
): ReviewTabCountDisplay {
    if (isReviewRescued) {
        return {
            count: 0,
            isCountPlaceholder: false,
            isCountSuppressed: true,
        };
    }

    const effectiveReview = deferredReview ?? heldReview;

    if (effectiveReview !== undefined) {
        return {
            count: reviewCountForKind(kind, effectiveReview),
            isCountPlaceholder: false,
            isCountSuppressed: false,
        };
    }

    if (isReviewCountPlaceholder) {
        return {
            count: 0,
            isCountPlaceholder: true,
            isCountSuppressed: false,
        };
    }

    return {
        count: 0,
        isCountPlaceholder: false,
        isCountSuppressed: false,
    };
}
