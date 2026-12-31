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
    /** True when no resolved or held counts exist yet (placeholder badge only). */
    isCountPending: boolean;
};

/**
 * Tab badge value while Inertia defers `review`: use the last held counts, or a
 * width-stable placeholder until the first payload arrives.
 */
export function resolveReviewTabCount(
    kind: ReviewKind,
    deferredReview: ReviewCountsShare | undefined,
    heldReview: ReviewCountsShare | undefined,
): ReviewTabCountDisplay {
    const effectiveReview = deferredReview ?? heldReview;

    if (effectiveReview === undefined) {
        return { count: 0, isCountPending: true };
    }

    return {
        count: reviewCountForKind(kind, effectiveReview),
        isCountPending: deferredReview === undefined,
    };
}
