// @vitest-environment happy-dom
import { createElement, type ComponentProps } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vite-plus/test';
import { ReviewTabCountBadge } from '@/components/brain/review-tab-count-badge';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
    }),
}));

/** Mirrors the secondary tab count badge shell closely enough to measure layout. */
function applyMeasuredBadgeStyles(badge: HTMLElement): void {
    badge.style.display = 'inline-flex';
    badge.style.alignItems = 'center';
    badge.style.justifyContent = 'center';
    badge.style.boxSizing = 'border-box';
    badge.style.minWidth = '1.25rem';
    badge.style.padding = '0 0.375rem';
    badge.style.fontSize = '12px';
    badge.style.lineHeight = '1';
    badge.style.border = '1px solid transparent';

    const anchor = badge.querySelector('.inline-flex');
    if (anchor instanceof HTMLElement) {
        anchor.style.minWidth = '2ch';
        anchor.style.position = 'relative';
        anchor.style.display = 'inline-flex';
        anchor.style.justifyContent = 'center';
    }
}

function measureBadgeWidth(
    props: ComponentProps<typeof ReviewTabCountBadge>,
): number {
    const host = document.createElement('div');
    host.innerHTML = renderToStaticMarkup(
        createElement(ReviewTabCountBadge, props),
    );
    document.body.append(host);
    const badge = host.querySelector('[data-slot="badge"]');
    if (!(badge instanceof HTMLElement)) {
        host.remove();

        return 0;
    }

    applyMeasuredBadgeStyles(badge);
    const width = Math.max(
        badge.getBoundingClientRect().width,
        badge.scrollWidth,
        badge.offsetWidth,
    );
    host.remove();

    return width;
}

describe('ReviewTabCountBadge', () => {
    it('renders placeholder and resolved badges in the DOM', () => {
        expect(
            renderToStaticMarkup(
                createElement(ReviewTabCountBadge, {
                    count: 0,
                    isCountPlaceholder: true,
                }),
            ),
        ).toContain('data-slot="badge"');
    });

    it('keeps the same rendered width for placeholder and resolved badges', () => {
        const placeholderWidth = measureBadgeWidth({
            count: 0,
            isCountPlaceholder: true,
        });
        const resolvedWidth = measureBadgeWidth({
            count: 4,
            isCountPlaceholder: false,
        });

        expect(placeholderWidth).toBe(resolvedWidth);
    });
});
