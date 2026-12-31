import { describe, expect, it } from 'vite-plus/test';
import {
    resolveReviewTabCount,
    reviewCountForKind,
} from '@/lib/review-tab-counts';
import {
    isReviewCountsPlaceholder,
    resolveReviewNavBadge,
} from '@/lib/review-share-ui';

const sampleReview = {
    open_proposals: 5,
    open_lessons: 2,
    open_gaps: 3,
};

describe('review tab counts', () => {
    it('maps each tab kind to the scoped open count', () => {
        expect(reviewCountForKind('all', sampleReview)).toBe(8);
        expect(reviewCountForKind('proposal', sampleReview)).toBe(3);
        expect(reviewCountForKind('lesson', sampleReview)).toBe(2);
        expect(reviewCountForKind('gap', sampleReview)).toBe(3);
    });

    it('keeps held counts visible while the deferred prop is absent', () => {
        expect(
            resolveReviewTabCount(
                'proposal',
                undefined,
                sampleReview,
                false,
                false,
            ),
        ).toEqual({
            count: 3,
            isCountPlaceholder: false,
        });
    });

    it('marks the badge resolved when the deferred prop is present', () => {
        expect(
            resolveReviewTabCount(
                'gap',
                sampleReview,
                sampleReview,
                false,
                false,
            ),
        ).toEqual({
            count: 3,
            isCountPlaceholder: false,
        });
    });

    it('uses a skeleton placeholder only while the defer is still loading', () => {
        expect(
            resolveReviewTabCount(
                'all',
                undefined,
                undefined,
                false,
                true,
            ),
        ).toEqual({
            count: 0,
            isCountPlaceholder: true,
        });
    });

    it('drops placeholders when the deferred prop was rescued', () => {
        expect(
            resolveReviewTabCount('all', undefined, undefined, true, true),
        ).toEqual({
            count: 0,
            isCountPlaceholder: false,
        });
    });
});

describe('review share ui', () => {
    it('shows a sidebar placeholder only while counts are still loading', () => {
        expect(
            isReviewCountsPlaceholder(undefined, undefined, false, true),
        ).toBe(true);
        expect(
            isReviewCountsPlaceholder(undefined, sampleReview, false, true),
        ).toBe(false);
        expect(
            isReviewCountsPlaceholder(undefined, undefined, true, true),
        ).toBe(false);
    });

    it('reserves the sidebar badge while deferred counts load', () => {
        expect(
            resolveReviewNavBadge(undefined, undefined, false, true),
        ).toEqual({ badgeCount: 0, isBadgeCountPending: true });
    });

    it('clears the sidebar placeholder when review was rescued', () => {
        expect(resolveReviewNavBadge(undefined, undefined, true, true)).toEqual(
            { badgeCount: 0, isBadgeCountPending: false },
        );
    });
});