import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { CardTableScroll } from '@/components/layout/card-table-scroll';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string) =>
            ({
                'a11y.scrollableTable': 'Scrollable table',
            })[key] ?? key,
    }),
}));

/**
 * Unit tests cannot scroll a real layout box; treat overflow as present so the
 * hook names the region the same way a tall dashboard card does in the browser.
 */
vi.mock('@/hooks/use-scroll-region', () => ({
    useScrollRegion: (accessibleName?: string) => {
        return (element: HTMLElement | null): void => {
            if (!element) {
                return;
            }

            if (accessibleName) {
                element.tabIndex = 0;
                element.setAttribute('role', 'region');
                element.setAttribute('aria-label', accessibleName);
            }
        };
    },
}));

afterEach(() => {
    cleanup();
});

describe('CardTableScroll', () => {
    it('keeps sticky header classes and names the overflowing scroll region', () => {
        render(
            <CardTableScroll className="max-h-64" label="Areas">
                <table>
                    <thead>
                        <tr>
                            <th>{'Name'}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>{'Rules'}</td>
                        </tr>
                    </tbody>
                </table>
            </CardTableScroll>,
        );

        const region = screen.getByRole('region', { name: 'Areas' });

        expect(region.getAttribute('data-slot')).toBe('card-table-scroll');
        expect(region.className).toContain('max-h-64');
        expect(region.className).toContain('[&_thead]:sticky');
        expect(region.className).toContain('scroll-pt-10');
        expect(region.querySelector('thead')).not.toBeNull();
    });
});
