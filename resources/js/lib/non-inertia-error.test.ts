import { describe, expect, it } from 'vite-plus/test';
import { isNonInertiaResponse } from './non-inertia-error';

describe('isNonInertiaResponse', () => {
    it('flags a plain error so the modal is replaced', () => {
        expect(
            isNonInertiaResponse({
                status: 503,
                data: 'The database is temporarily unavailable.',
                headers: { 'content-type': 'text/plain' },
            }),
        ).toBe(true);
    });

    it('leaves an Inertia error page to Inertia, whatever the header case', () => {
        expect(
            isNonInertiaResponse({
                status: 500,
                data: { component: 'errors/error-page' },
                headers: { 'X-Inertia': 'true' },
            }),
        ).toBe(false);
    });
});
