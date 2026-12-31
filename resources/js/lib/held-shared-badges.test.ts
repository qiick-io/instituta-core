import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    heldBadgePermissionKey,
    heldNotificationsShare,
    heldReviewShare,
    rememberHeldNotificationsUnreadCount,
    resetHeldSharedBadges,
} from '@/lib/held-shared-badges';

const ownerPermissions = heldBadgePermissionKey('owner', [
    'can-show-users',
    'can-review',
]);
const memberPermissions = heldBadgePermissionKey('member', ['can-review']);

describe('held shared sidebar badges', () => {
    beforeEach(() => {
        resetHeldSharedBadges();
    });

    it('keeps the last review counts while the deferred prop is absent', () => {
        expect(
            heldReviewShare('user-1', 'organisation:org-1', ownerPermissions, {
                open_proposals: 2,
                open_lessons: 0,
                open_gaps: 1,
            }),
        ).toEqual({ open_proposals: 2, open_lessons: 0, open_gaps: 1 });

        expect(
            heldReviewShare(
                'user-1',
                'organisation:org-1',
                ownerPermissions,
                undefined,
            ),
        ).toEqual({
            open_proposals: 2,
            open_lessons: 0,
            open_gaps: 1,
        });
    });

    it('replaces the held review counts when a new deferred payload arrives', () => {
        heldReviewShare('user-1', 'organisation:org-1', ownerPermissions, {
            open_proposals: 2,
            open_lessons: 0,
            open_gaps: 0,
        });

        expect(
            heldReviewShare('user-1', 'organisation:org-1', ownerPermissions, {
                open_proposals: 0,
                open_lessons: 0,
                open_gaps: 0,
            }),
        ).toEqual({ open_proposals: 0, open_lessons: 0, open_gaps: 0 });
    });

    it('drops held review counts when the session scope changes', () => {
        heldReviewShare('user-1', 'organisation:org-1', ownerPermissions, {
            open_proposals: 4,
            open_lessons: 0,
            open_gaps: 0,
        });

        expect(
            heldReviewShare(
                'user-1',
                'organisation:org-2',
                ownerPermissions,
                undefined,
            ),
        ).toBeUndefined();
    });

    it('drops held review counts when the same-scope role is downgraded', () => {
        heldReviewShare('user-1', 'organisation:org-1', ownerPermissions, {
            open_proposals: 2,
            open_lessons: 0,
            open_gaps: 1,
        });

        expect(
            heldReviewShare(
                'user-1',
                'organisation:org-1',
                memberPermissions,
                undefined,
            ),
        ).toBeUndefined();
    });

    it('keeps the last notifications share while the deferred prop is absent', () => {
        heldNotificationsShare('user-1', {
            unread_count: 3,
            sound_enabled: true,
            resolved_at: '2026-12-22T18:00:00.000000Z',
        });

        expect(heldNotificationsShare('user-1', undefined)).toEqual({
            unread_count: 3,
            sound_enabled: true,
        });
    });

    it('keeps a confirmed mark-read count across the next deferred gap', () => {
        heldNotificationsShare('user-1', {
            unread_count: 2,
            sound_enabled: false,
            resolved_at: '2026-12-22T18:00:00.000000Z',
        });
        rememberHeldNotificationsUnreadCount('user-1', 0);

        expect(heldNotificationsShare('user-1', undefined)).toEqual({
            unread_count: 0,
            sound_enabled: false,
        });
    });

    it('keeps a confirmed mark-read count over an unchanged notifications prop', () => {
        const originalShare = {
            unread_count: 2,
            sound_enabled: false,
            resolved_at: '2026-12-22T18:00:00.000000Z',
        };

        heldNotificationsShare('user-1', originalShare);
        rememberHeldNotificationsUnreadCount('user-1', 0, originalShare);

        expect(heldNotificationsShare('user-1', originalShare)).toEqual({
            unread_count: 0,
            sound_enabled: false,
        });
    });

    it('adopts a newly resolved notifications payload when the unread count matches the pre-read prop', () => {
        const originalShare = {
            unread_count: 1,
            sound_enabled: false,
            resolved_at: '2026-12-22T18:00:00.000000Z',
        };

        heldNotificationsShare('user-1', originalShare);
        rememberHeldNotificationsUnreadCount('user-1', 0, originalShare);

        expect(heldNotificationsShare('user-1', originalShare)).toEqual({
            unread_count: 0,
            sound_enabled: false,
        });

        expect(
            heldNotificationsShare('user-1', {
                unread_count: 1,
                sound_enabled: false,
                resolved_at: '2026-12-22T18:00:05.000000Z',
            }),
        ).toEqual({
            unread_count: 1,
            sound_enabled: false,
        });
    });

    it('replaces the confirmed count when the notifications prop actually changes', () => {
        const originalShare = {
            unread_count: 2,
            sound_enabled: false,
            resolved_at: '2026-12-22T18:00:00.000000Z',
        };

        heldNotificationsShare('user-1', originalShare);
        rememberHeldNotificationsUnreadCount('user-1', 0, originalShare);

        expect(
            heldNotificationsShare('user-1', {
                unread_count: 1,
                sound_enabled: false,
                resolved_at: '2026-12-22T18:00:05.000000Z',
            }),
        ).toEqual({
            unread_count: 1,
            sound_enabled: false,
        });
    });

    it('retains notifications for a signed-in user without a review perimeter', () => {
        heldReviewShare('user-1', null, null, undefined);
        heldNotificationsShare('user-1', {
            unread_count: 4,
            sound_enabled: true,
            resolved_at: '2026-12-22T18:00:00.000000Z',
        });

        expect(heldNotificationsShare('user-1', undefined)).toEqual({
            unread_count: 4,
            sound_enabled: true,
        });
    });

    it('drops held badges when the signed-in user changes', () => {
        heldNotificationsShare('user-1', {
            unread_count: 3,
            sound_enabled: false,
            resolved_at: '2026-12-22T18:00:00.000000Z',
        });

        expect(heldNotificationsShare('user-2', undefined)).toBeUndefined();
    });
});
