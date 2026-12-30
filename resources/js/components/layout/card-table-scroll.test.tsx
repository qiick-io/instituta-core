import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vite-plus/test';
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
 * Unit tests cannot scroll a real layout box. The scroll hook is mocked so the
 * region is named the same way a tall dashboard card is named in the browser.
 * Prefer renderToStaticMarkup over @testing-library/react: this app does not
 * declare that package, and `tsc` would fail the PHP CI types job.
 */
vi.mock('@/hooks/use-scroll-region', () => ({
    useScrollRegion: (accessibleName?: string) => {
        return (element: HTMLElement | null): void => {
            if (!element || !accessibleName) {
                return;
            }

            element.tabIndex = 0;
            element.setAttribute('role', 'region');
            element.setAttribute('aria-label', accessibleName);
        };
    },
}));

describe('CardTableScroll', () => {
    it('keeps sticky header classes and accepts a region label', () => {
        const html = renderToStaticMarkup(
            createElement(CardTableScroll, {
                className: 'max-h-64',
                label: 'Areas',
                children: createElement(
                    'table',
                    null,
                    createElement(
                        'thead',
                        null,
                        createElement(
                            'tr',
                            null,
                            createElement('th', null, 'Name'),
                        ),
                    ),
                    createElement(
                        'tbody',
                        null,
                        createElement(
                            'tr',
                            null,
                            createElement('td', null, 'Rules'),
                        ),
                    ),
                ),
            }),
        );

        expect(html).toContain('data-slot="card-table-scroll"');
        expect(html).toContain('max-h-64');
        // React's static markup escapes `&` in class names as `&amp;`.
        expect(html.replaceAll('&amp;', '&')).toContain('[&_thead]:sticky');
        expect(html).toContain('scroll-pt-10');
        expect(html).toContain('<thead');
        // `label` is a supported prop (TypeScript). SSR does not run the scroll
        // hook ref callback that would write aria-label onto the node.
    });
});
