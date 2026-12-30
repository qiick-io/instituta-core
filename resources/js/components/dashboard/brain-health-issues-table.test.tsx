import { createElement, type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vite-plus/test';
import type { DashboardHealthIssue } from '@/components/dashboard/dashboard-types';
import { BrainHealthIssuesTable } from '@/components/dashboard/brain-health-issues-table';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string, options?: { defaultValue?: string }) =>
            options?.defaultValue ?? key,
    }),
}));

vi.mock('@inertiajs/react', () => ({
    Link: ({
        href,
        children,
        className,
        'data-testid': dataTestId,
    }: {
        href: string;
        children: ReactNode;
        className?: string;
        'data-testid'?: string;
    }) =>
        createElement(
            'a',
            {
                href,
                className,
                'data-testid': dataTestId,
                'data-inertia-link': 'true',
            },
            children,
        ),
}));

vi.mock('@/routes/explorer', () => ({
    default: {
        show: {
            url: (stableKey: string) => `/explorer/${stableKey}`,
        },
    },
}));

const longMessage =
    'App Ui: Remove comments or characters hidden in rendered Markdown to restore the document configured trust.';
const longFix =
    'Open the file in the editor, switch to the raw Markdown view, and delete HTML comments or zero-width characters, then sync again.';

const sampleIssue: DashboardHealthIssue = {
    code: 'missing_superseded_by',
    severity: 'warning',
    item: '01a28046-b0ff-764d-9242-8487d16a985e',
    stable_key: 'rules/old-voice',
    path: 'rules/old-voice.md',
    message: longMessage,
    suggested_fix: longFix,
};

describe('BrainHealthIssuesTable', () => {
    it('renders stacked issues for phones and a wrapping table for md and up', () => {
        const html = renderToStaticMarkup(
            createElement(BrainHealthIssuesTable, { issues: [sampleIssue] }),
        );

        expect(html).toContain('data-testid="brain-health-issues-list"');
        expect(html).toContain('data-testid="brain-health-issues-table"');
        expect(html).toContain('data-testid="brain-health-issue-row"');
        expect(html).toContain('min-w-[40rem]');
        expect(html).toContain('wrap-anywhere');
        expect(html).toContain(longMessage);
        expect(html).toContain(longFix);
        expect(html).not.toContain('table-fixed');
    });
});
