import { describe, expect, it } from 'vite-plus/test';
import {
    resolveReviewTabCount,
    reviewCountForKind,
} from '@/lib/review-tab-counts';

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
            resolveReviewTabCount('proposal', undefined, sampleReview),
        ).toEqual({
            count: 3,
            isCountPlaceholder: false,
        });
    });

    it('marks the badge resolved when the deferred prop is present', () => {
        expect(
            resolveReviewTabCount('gap', sampleReview, sampleReview),
        ).toEqual({
            count: 3,
            isCountPlaceholder: false,
        });
    });

    it('uses a skeleton placeholder when no counts are known yet', () => {
        expect(resolveReviewTabCount('all', undefined, undefined)).toEqual({
            count: 0,
            isCountPlaceholder: true,
        });
    });
});
