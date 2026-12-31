import { createElement, type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vite-plus/test';
import { ReviewTabs } from '@/components/brain/review-tabs';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
    }),
}));

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children }: { href: string; children: ReactNode }) =>
        createElement('a', { href }, children),
    usePage: () => ({
        url: '/review/proposals',
        props: { review: undefined },
    }),
}));

type TabView = {
    value: string;
    href: string;
    icon: () => null;
    label: string;
    count: number;
    isCountPlaceholder: boolean;
    isCountSuppressed: boolean;
};

let tabViews: TabView[] = [];

vi.mock('@/hooks/use-review-views', () => ({
    useReviewViews: () => tabViews,
}));

function renderReviewTabs(): string {
    return renderToStaticMarkup(createElement(ReviewTabs, { view: 'all' }));
}

function badgeCount(html: string): number {
    return (
        (html.match(/data-test="review-tab-count-badge(-skeleton)?"/g) ?? [])
            .length
    );
}

describe('ReviewTabs', () => {
    it('renders four tab badges before deferred counts arrive and after they resolve', () => {
        tabViews = [
            {
                value: 'all',
                href: '/review/proposals',
                icon: () => null,
                label: 'review.tabs.all',
                count: 0,
                isCountPlaceholder: true,
                isCountSuppressed: false,
            },
            {
                value: 'proposal',
                href: '/review/proposals?kind=proposal',
                icon: () => null,
                label: 'review.tabs.proposals',
                count: 0,
                isCountPlaceholder: true,
                isCountSuppressed: false,
            },
            {
                value: 'lesson',
                href: '/review/proposals?kind=lesson',
                icon: () => null,
                label: 'review.tabs.lessons',
                count: 0,
                isCountPlaceholder: true,
                isCountSuppressed: false,
            },
            {
                value: 'gap',
                href: '/review/proposals?kind=gap',
                icon: () => null,
                label: 'review.tabs.gaps',
                count: 0,
                isCountPlaceholder: true,
                isCountSuppressed: false,
            },
        ];

        const pendingMarkup = renderReviewTabs();
        expect(badgeCount(pendingMarkup)).toBe(4);
        expect(pendingMarkup).toContain('review-tab-count-badge-skeleton');
        expect(pendingMarkup).toContain('role="status"');
        expect(pendingMarkup).toContain('review.tabs.loadingCounts');

        tabViews = tabViews.map((tab) => ({
            ...tab,
            count: tab.value === 'all' ? 12 : 4,
            isCountPlaceholder: false,
        }));

        const resolvedMarkup = renderReviewTabs();
        expect(badgeCount(resolvedMarkup)).toBe(4);
        expect(pendingMarkup).toContain('min-w-5');
        expect(resolvedMarkup).toContain('min-w-5');
    });

    it('renders a zero count in the tab badge when counts are resolved', () => {
        tabViews = [
            {
                value: 'gap',
                href: '/review/proposals?kind=gap',
                icon: () => null,
                label: 'review.tabs.gaps',
                count: 0,
                isCountPlaceholder: false,
                isCountSuppressed: false,
            },
        ];

        const markup = renderReviewTabs();
        expect(markup).toContain('data-test="review-tab-count-badge"');
        expect(markup).toContain('>0<');
    });
});
