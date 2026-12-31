import { Link, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { ReviewTabCountBadge } from '@/components/brain/review-tab-count-badge';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useReviewViews } from '@/hooks/use-review-views';
import type { ReviewKind } from '@/hooks/use-review-views';
/** URL-backed line tabs under the page header (app-ui's page pattern). */
export function ReviewTabs({ view }: { view: ReviewKind }) {
    const { t } = useTranslation();
    const {
        url,
        props: { review },
    } = usePage();
    const query = new URLSearchParams(url.split('?')[1]);
    // Each view starts at its first row. Other filters follow the user between views.
    for (const key of ['kind', 'type', 'page', 'cursor', 'lesson_cursor']) {
        query.delete(key);
    }
    const views = useReviewViews(Object.fromEntries(query));
    const isLoadingTabCounts = views.some((tab) => tab.isCountPlaceholder);

    useEffect(() => {
        // Deferred counts can widen the tabs after the visit has restored focus.
        document
            .querySelector('[data-review-tabs] [aria-selected="true"]:focus')
            ?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [review]);

    return (
        <Tabs
            value={view}
            activationMode="manual"
            className="overflow-x-auto border-b px-4"
        >
            {isLoadingTabCounts ? (
                <span role="status" className="sr-only">
                    {t('review.tabs.loadingCounts')}
                </span>
            ) : null}
            <TabsList
                data-review-tabs
                variant="line"
                aria-label={t('review.tabs.label')}
            >
                {views.map((tab) => (
                    <TabsTrigger
                        key={tab.value}
                        value={tab.value}
                        asChild
                        aria-controls={undefined}
                        className="scroll-mx-1"
                    >
                        <Link
                            href={tab.href}
                            preserveScroll
                            onSuccess={() => {
                                // The visit can remount the tab list. Focus the selected tab in the new page.
                                window.requestAnimationFrame(() => {
                                    const activeTab =
                                        document.querySelector<HTMLElement>(
                                            '[data-review-tabs] [aria-selected="true"]',
                                        );
                                    activeTab?.scrollIntoView({
                                        block: 'nearest',
                                        inline: 'nearest',
                                    });
                                    activeTab?.focus({ preventScroll: true });
                                });
                            }}
                        >
                            <tab.icon />
                            {tab.label}
                            <ReviewTabCountBadge
                                count={tab.count}
                                isCountPlaceholder={tab.isCountPlaceholder}
                                isCountSuppressed={tab.isCountSuppressed}
                            />
                        </Link>
                    </TabsTrigger>
                ))}
            </TabsList>
        </Tabs>
    );
}
