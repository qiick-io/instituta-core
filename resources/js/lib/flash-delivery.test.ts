import { describe, expect, it } from 'vite-plus/test';
import { flashToastFromEventDetail } from './flash-delivery';

describe('flashToastFromEventDetail', () => {
    it('reads a toast from a flash delivery', () => {
        expect(
            flashToastFromEventDetail({
                flash: {
                    toast: { type: 'success', message: 'User group deleted.' },
                },
            }),
        ).toEqual({ type: 'success', message: 'User group deleted.' });
    });

    it('returns null when the delivery has no toast', () => {
        expect(flashToastFromEventDetail({ flash: { success: 'Saved' } })).toBe(
            null,
        );
        expect(flashToastFromEventDetail({})).toBe(null);
        expect(flashToastFromEventDetail(null)).toBe(null);
    });

    it('keeps two same-copy payloads as distinct deliveries for the caller', () => {
        const first = flashToastFromEventDetail({
            flash: {
                toast: { type: 'success', message: 'Bulk action completed.' },
            },
        });
        const second = flashToastFromEventDetail({
            flash: {
                toast: { type: 'success', message: 'Bulk action completed.' },
            },
        });

        expect(first).toEqual(second);
        expect(first?.message).toBe('Bulk action completed.');
    });
});
