import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    heldNotificationsShare,
    heldReviewShare,
    resetHeldSharedBadges,
} from '@/lib/held-shared-badges';

describe('held shared sidebar badges', () => {
    beforeEach(() => {
        resetHeldSharedBadges();
    });

    it('keeps the last review counts while the deferred prop is absent', () => {
        expect(
            heldReviewShare('user-1', 'organisation:org-1', {
                open_proposals: 2,
                open_gaps: 1,
            }),
        ).toEqual({ open_proposals: 2, open_gaps: 1 });

        expect(
            heldReviewShare('user-1', 'organisation:org-1', undefined),
        ).toEqual({
            open_proposals: 2,
            open_gaps: 1,
        });
    });

    it('replaces the held review counts when a new deferred payload arrives', () => {
        heldReviewShare('user-1', 'organisation:org-1', {
            open_proposals: 2,
            open_gaps: 0,
        });

        expect(
            heldReviewShare('user-1', 'organisation:org-1', {
                open_proposals: 0,
                open_gaps: 0,
            }),
        ).toEqual({ open_proposals: 0, open_gaps: 0 });
    });

    it('drops held review counts when the session scope changes', () => {
        heldReviewShare('user-1', 'organisation:org-1', {
            open_proposals: 4,
            open_gaps: 0,
        });

        expect(
            heldReviewShare('user-1', 'organisation:org-2', undefined),
        ).toBeUndefined();
    });

    it('keeps the last notifications share while the deferred prop is absent', () => {
        heldNotificationsShare('user-1', {
            unread_count: 3,
            sound_enabled: true,
        });

        expect(heldNotificationsShare('user-1', undefined)).toEqual({
            unread_count: 3,
            sound_enabled: true,
        });
    });

    it('drops held badges when the signed-in user changes', () => {
        heldNotificationsShare('user-1', {
            unread_count: 3,
            sound_enabled: false,
        });

        expect(heldNotificationsShare('user-2', undefined)).toBeUndefined();
    });
});
