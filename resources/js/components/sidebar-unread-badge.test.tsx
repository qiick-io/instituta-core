import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vite-plus/test';
import { SidebarUnreadBadge } from '@/components/sidebar-unread-badge';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string, options?: { count?: number }) =>
            key === 'a11y.unreadCount'
                ? `${options?.count ?? 0} unread`
                : key,
    }),
}));

describe('SidebarUnreadBadge', () => {
    it('renders a decorative placeholder pill while counts are unknown', () => {
        const html = renderToStaticMarkup(
            createElement(SidebarUnreadBadge, {
                count: 0,
                isCountPlaceholder: true,
                decorative: true,
                'data-test': 'review-unread-badge',
            }),
        );

        expect(html).toContain('data-test="review-unread-badge"');
        expect(html).toContain('animate-pulse');
        expect(html).not.toContain('>0<');
    });
});