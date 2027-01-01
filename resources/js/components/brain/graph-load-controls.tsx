import { Network, Square } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';

type Props = {
    totalCount: number;
    loadedCount: number;
    isLoading: boolean;
    hasStarted: boolean;
    onStart: () => void;
    onStop: () => void;
};

/** The graph's secondary header action shows progress while a stream is active. */
export function GraphLoadControls({
    totalCount,
    loadedCount,
    isLoading,
    hasStarted,
    onStart,
    onStop,
}: Props) {
    const { t } = useTranslation();
    const statusId = useId();
    const counts = { shown: loadedCount, total: totalCount };

    const action = t(
        hasStarted
            ? 'brain.graph.continueLoading'
            : 'brain.graph.loadWholeBrain',
    );
    const stop = t('brain.graph.stopLoading');

    return isLoading ? (
        <div className="flex items-center gap-2">
            <span
                id={statusId}
                role="status"
                className="text-sm whitespace-nowrap text-muted-foreground tabular-nums"
            >
                <span className="sr-only lg:not-sr-only">
                    {t('brain.graph.loadingItems', counts)}
                </span>
                <span aria-hidden="true" className="lg:hidden">
                    {t('brain.graph.loadingItemsCompact', counts)}
                </span>
            </span>
            <Button
                type="button"
                variant="outline"
                aria-label={stop}
                aria-describedby={statusId}
                title={stop}
                onClick={onStop}
            >
                <Square />
                <span className="hidden lg:inline">{stop}</span>
            </Button>
        </div>
    ) : (
        <Button
            type="button"
            variant="outline"
            aria-label={action}
            title={action}
            onClick={onStart}
        >
            <Network />
            <span className="hidden lg:inline">{action}</span>
        </Button>
    );
}
