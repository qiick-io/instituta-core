import { usePage } from '@inertiajs/react';
import { LoaderCircle, Network, RefreshCw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format';

type Props = {
    totalCount: number;
    loadedCount: number;
    /** What the graph shows now, for the tooltip before loading ("Showing 2 of 203 items."). */
    shownText: string;
    isLoading: boolean;
    hasStarted: boolean;
    hasFinished: boolean;
    /** Epoch milliseconds when the shown brain was read. */
    loadedAt: number;
    onStart: () => void;
    onStop: () => void;
    onRefresh: () => void;
};

/**
 * One header button carries the graph's state: it loads the brain, shows progress and stops on
 * click, continues a partial load, and once loaded says how many items and when, refreshing on click.
 */
export function GraphLoadControls({
    totalCount,
    loadedCount,
    shownText,
    isLoading,
    hasStarted,
    hasFinished,
    loadedAt,
    onStart,
    onStop,
    onRefresh,
}: Props) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const counts = { shown: loadedCount, total: totalCount };
    const time = formatDateTime(
        loadedAt,
        { hour: '2-digit', minute: '2-digit' },
        undefined,
        auth.user?.timezone,
    );
    const progress = t('brain.graph.loadingItems', counts);
    // A small brain can be whole without a stream; then the page's own count applies.
    const itemCount = hasStarted ? loadedCount : totalCount;
    const summary = t('brain.graph.loadedSummary', { count: itemCount, time });
    // Each accessible name starts with the visible text (WCAG 2.5.3) and names the click action.
    const state = isLoading
        ? {
              text: progress,
              label: t('brain.graph.stopLoadingProgress', counts),
              title: t('brain.graph.stopLoadingProgress', counts),
              onClick: onStop,
          }
        : hasFinished
          ? {
                text: summary,
                label: t('brain.graph.refreshLoaded', {
                    count: itemCount,
                    time,
                }),
                title: t('brain.graph.refreshHint', { time }),
                onClick: onRefresh,
            }
          : hasStarted
            ? {
                  text: t('brain.graph.continueLoading', counts),
                  label: t('brain.graph.continueLoading', counts),
                  title: t('brain.graph.continueLoading', counts),
                  onClick: onStart,
              }
            : {
                  text: t('brain.graph.loadWholeBrain'),
                  label: t('brain.graph.loadWholeBrain'),
                  title: `${t('brain.graph.loadWholeBrain')}. ${shownText}`,
                  onClick: onStart,
              };
    const percent =
        totalCount > 0 ? Math.min(100, (loadedCount / totalCount) * 100) : 0;
    const Icon = isLoading ? LoaderCircle : hasFinished ? RefreshCw : Network;

    return (
        <>
            <Button
                type="button"
                variant="outline"
                aria-label={state.label}
                aria-busy={isLoading || undefined}
                title={state.title}
                onClick={state.onClick}
                className="relative max-w-56 min-w-0 overflow-hidden sm:max-w-none"
            >
                {isLoading ? (
                    <span
                        aria-hidden="true"
                        data-slot="graph-load-progress"
                        className="absolute inset-y-0 left-0 bg-primary/10 transition-[width] duration-300 motion-reduce:transition-none"
                        style={{ width: `${percent}%` }}
                    />
                ) : null}
                <Icon
                    className={
                        isLoading
                            ? 'relative animate-spin motion-reduce:animate-none'
                            : 'relative'
                    }
                />
                {/* Phones keep the status in view, shortened; the title holds the full text. */}
                <span
                    data-slot="graph-load-text"
                    className="relative min-w-0 truncate tabular-nums"
                >
                    {state.text}
                </span>
            </Button>
            <span role="status" aria-live="polite" className="sr-only">
                {isLoading
                    ? progress
                    : hasStarted && hasFinished
                      ? summary
                      : null}
            </span>
        </>
    );
}
