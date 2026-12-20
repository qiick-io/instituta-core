import { describe, expect, it, vi } from 'vite-plus/test';
import {
    announceFlashDelivery,
    flashAnnouncementsFromEventDetail,
} from './flash-delivery';

describe('flashAnnouncementsFromEventDetail', () => {
    it('reads a structured toast from a flash delivery', () => {
        expect(
            flashAnnouncementsFromEventDetail({
                flash: {
                    toast: { type: 'success', message: 'User group deleted.' },
                },
            }),
        ).toEqual([{ type: 'success', message: 'User group deleted.' }]);
    });

    it('reads legacy success, error and warning strings', () => {
        expect(
            flashAnnouncementsFromEventDetail({
                flash: {
                    success: 'Source moved.',
                    error: 'Sync failed.',
                    warning: 'Partial sync.',
                },
            }),
        ).toEqual([
            { type: 'success', message: 'Source moved.' },
            { type: 'error', message: 'Sync failed.' },
            { type: 'warning', message: 'Partial sync.' },
        ]);
    });

    it('returns nothing when the delivery has no announceable payload', () => {
        expect(
            flashAnnouncementsFromEventDetail({ flash: { success: true } }),
        ).toEqual([]);
        expect(flashAnnouncementsFromEventDetail({})).toEqual([]);
        expect(flashAnnouncementsFromEventDetail(null)).toEqual([]);
    });
});

describe('announceFlashDelivery', () => {
    it('announces two same-copy toast deliveries separately', () => {
        const success = vi.fn();
        const toastChannel = {
            success,
            info: vi.fn(),
            warning: vi.fn(),
            error: vi.fn(),
        };

        const first = announceFlashDelivery(
            {
                flash: {
                    toast: {
                        type: 'success',
                        message: 'Bulk action completed.',
                    },
                },
            },
            toastChannel as never,
        );
        const second = announceFlashDelivery(
            {
                flash: {
                    toast: {
                        type: 'success',
                        message: 'Bulk action completed.',
                    },
                },
            },
            toastChannel as never,
        );

        expect(first).toEqual([
            { type: 'success', message: 'Bulk action completed.' },
        ]);
        expect(second).toEqual(first);
        expect(success).toHaveBeenCalledTimes(2);
        expect(success).toHaveBeenNthCalledWith(1, 'Bulk action completed.');
        expect(success).toHaveBeenNthCalledWith(2, 'Bulk action completed.');
    });

    it('announces a legacy source success message', () => {
        const success = vi.fn();
        const toastChannel = {
            success,
            info: vi.fn(),
            warning: vi.fn(),
            error: vi.fn(),
        };

        expect(
            announceFlashDelivery(
                { flash: { success: 'Source moved to the destination.' } },
                toastChannel as never,
            ),
        ).toEqual([
            {
                type: 'success',
                message: 'Source moved to the destination.',
            },
        ]);
        expect(success).toHaveBeenCalledExactlyOnceWith(
            'Source moved to the destination.',
        );
    });

    it('announces nothing for an empty delivery (Back / spent flash)', () => {
        const toastChannel = {
            success: vi.fn(),
            info: vi.fn(),
            warning: vi.fn(),
            error: vi.fn(),
        };

        expect(
            announceFlashDelivery({ flash: {} }, toastChannel as never),
        ).toEqual([]);
        expect(toastChannel.success).not.toHaveBeenCalled();
    });
});
