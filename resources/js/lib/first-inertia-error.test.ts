import { describe, expect, it } from 'vite-plus/test';
import { firstInertiaError } from './first-inertia-error';

describe('firstInertiaError', () => {
    it('prefers the first non-empty field message', () => {
        expect(
            firstInertiaError(
                {
                    ids: 'You cannot change groups that carry roles you cannot grant.',
                    name: 'Unused',
                },
                'fallback',
            ),
        ).toBe('You cannot change groups that carry roles you cannot grant.');
    });

    it('uses the fallback when the bag has no messages', () => {
        expect(firstInertiaError({}, 'Try again.')).toBe('Try again.');
        expect(firstInertiaError({ ids: '' }, 'Try again.')).toBe('Try again.');
    });
});
