import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';

type Props = {
    shownCount: number;
    totalCount: number;
    loadedCount: number;
    isOverview: boolean;
    isLoading: boolean;
    hasStarted: boolean;
    hasFinished: boolean;
    hasFailed: boolean;
    hasTruncatedEdges: boolean;
    onStart: () => void;
    onStop: () => void;
};

/** Shows the visible item count and controls the optional whole-brain stream. */
export function GraphLoadControls({
    shownCount,
    totalCount,
    loadedCount,
    isOverview,
    isLoading,
    hasStarted,
    hasFinished,
    hasFailed,
    hasTruncatedEdges,
    onStart,
    onStop,
}: Props) {
    const { t } = useTranslation();
    const counts = { shown: shownCount, total: totalCount };
    const status = isLoading
        ? t('brain.graph.loadingItems', {
              shown: loadedCount,
              total: totalCount,
          })
        : isOverview
          ? t('brain.graph.overviewCount', { count: totalCount })
          : t('brain.graph.shownCount', counts);

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p role="status" className="text-sm text-muted-foreground">
                    {status}
                    {hasTruncatedEdges
                        ? ` ${t('brain.graph.partialLinks')}`
                        : null}
                </p>
                {isLoading ? (
                    <Button type="button" variant="outline" onClick={onStop}>
                        {t('brain.graph.stopLoading')}
                    </Button>
                ) : !hasFinished ? (
                    <Button type="button" variant="outline" onClick={onStart}>
                        {t(
                            hasStarted
                                ? 'brain.graph.continueLoading'
                                : 'brain.graph.loadWholeBrain',
                        )}
                    </Button>
                ) : null}
            </div>
            {isLoading ? (
                <Progress
                    value={Math.min(100, (100 * loadedCount) / totalCount)}
                    aria-label={t('brain.graph.loadingProgress')}
                />
            ) : null}
            {hasFailed ? (
                <p role="alert" className="text-sm text-destructive">
                    {t('brain.graph.loadFailed')}
                </p>
            ) : null}
        </div>
    );
}
