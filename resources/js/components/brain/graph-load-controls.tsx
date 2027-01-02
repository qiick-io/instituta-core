import { usePage } from '@inertiajs/react';
import { LoaderCircle, Network } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format';

type Props = {
    totalCount: number;
    loadedCount: number;
    isLoading: boolean;
    hasStarted: boolean;
    onStart: () => void;
    onStop: () => void;
};

/** One header button loads the brain and, while loading, shows progress and stops on click. */
export function GraphLoadControls({
    totalCount,
    loadedCount,
    isLoading,
    hasStarted,
    onStart,
    onStop,
}: Props) {
    const { t } = useTranslation();
    const counts = { shown: loadedCount, total: totalCount };
    const progress = t('brain.graph.loadingItems', counts);
    // The accessible name starts with the visible progress text (WCAG 2.5.3) and names the click action.
    const label = isLoading
        ? t('brain.graph.stopLoadingProgress', counts)
        : t(
              hasStarted
                  ? 'brain.graph.continueLoading'
                  : 'brain.graph.loadWholeBrain',
          );
    const percent =
        totalCount > 0 ? Math.min(100, (loadedCount / totalCount) * 100) : 0;

    return (
        <>
            <Button
                type="button"
                variant="outline"
                aria-label={label}
                aria-busy={isLoading || undefined}
                title={label}
                onClick={isLoading ? onStop : onStart}
                className="relative overflow-hidden"
            >
                {isLoading ? (
                    <span
                        aria-hidden="true"
                        data-slot="graph-load-progress"
                        className="absolute inset-y-0 left-0 bg-primary/10 transition-[width] duration-300 motion-reduce:transition-none"
                        style={{ width: `${percent}%` }}
                    />
                ) : null}
                {isLoading ? (
                    <LoaderCircle className="relative animate-spin motion-reduce:animate-none" />
                ) : (
                    <Network />
                )}
                <span className="relative hidden tabular-nums lg:inline">
                    {isLoading ? progress : label}
                </span>
            </Button>
            <span role="status" aria-live="polite" className="sr-only">
                {isLoading ? progress : null}
            </span>
        </>
    );
}

type SnapshotProps = {
    loadedAt: number;
    isLoading: boolean;
    onRefresh: () => void;
};

/** A graph kept in memory says when it was loaded, so it never passes for live data. */
export function GraphSnapshotNotice({
    loadedAt,
    isLoading,
    onRefresh,
}: SnapshotProps) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const time = formatDateTime(
        loadedAt,
        { hour: '2-digit', minute: '2-digit' },
        undefined,
        auth.user?.timezone,
    );

    return (
        <p className="flex items-center gap-2 text-sm text-muted-foreground">
            {t('brain.graph.loadedAt', { time })}
            <Button
                type="button"
                variant="link"
                size="sm"
                className="h-auto p-0"
                disabled={isLoading}
                onClick={onRefresh}
            >
                {t('brain.graph.refresh')}
            </Button>
        </p>
    );
}
