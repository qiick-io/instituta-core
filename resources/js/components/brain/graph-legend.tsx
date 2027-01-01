import { useTranslation } from 'react-i18next';
import type { GraphColourBy } from '@/components/brain/brain-graph-canvas';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { legendColour } from '@/lib/brain-graph-render';

type Props = {
    colourBy: GraphColourBy;
    visibleAreas: string[];
    areas: string[];
    countsByArea: Map<string, number>;
    areaLabel: (area: string) => string;
    hasReviewItems: boolean;
    onExpandArea?: (area: string) => void;
};

/**
 * Overlay legend for the graph canvas: freshness gradient, area colours and counts, and the
 * review marker when any visible node is waiting on a proposal or a gap.
 */
export function GraphLegend({
    colourBy,
    visibleAreas,
    areas,
    countsByArea,
    areaLabel,
    hasReviewItems,
    onExpandArea,
}: Props) {
    const { t } = useTranslation();

    return (
        <ul
            className={cn(
                'absolute top-3 right-3 hidden max-h-[55%] flex-col gap-1 overflow-y-auto rounded-lg border bg-card/80 px-3 py-2 text-xs text-muted-foreground shadow-sm backdrop-blur sm:flex',
                !onExpandArea && 'pointer-events-none',
            )}
            aria-label={t('brain.graph.legendLabel')}
        >
            {colourBy === 'freshness' ? (
                <li className="flex flex-col gap-1">
                    <span
                        aria-hidden="true"
                        className="h-1.5 w-32 rounded-full"
                        style={{
                            backgroundImage:
                                'linear-gradient(to right, var(--muted-foreground), var(--primary))',
                        }}
                    />
                    <span className="flex justify-between gap-4">
                        <span>{t('brain.graph.freshOld')}</span>
                        <span>{t('brain.graph.freshNew')}</span>
                    </span>
                </li>
            ) : null}
            {(colourBy === 'area' ? visibleAreas : []).map((area) => (
                <li key={area} className="flex items-center gap-2">
                    <span
                        aria-hidden="true"
                        className="size-2 rounded-full"
                        style={{
                            backgroundColor: legendColour(area, areas),
                        }}
                    />
                    {onExpandArea ? (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="h-6 grow justify-between gap-2 px-1 text-xs"
                            onClick={() => onExpandArea(area)}
                        >
                            <span>{areaLabel(area)}</span>
                            <span className="tabular-nums">
                                {countsByArea.get(area)}
                            </span>
                        </Button>
                    ) : (
                        <>
                            <span className="flex-1">{areaLabel(area)}</span>
                            <span className="tabular-nums">
                                {countsByArea.get(area) ?? 0}
                            </span>
                        </>
                    )}
                </li>
            ))}
            {hasReviewItems ? (
                <li className="flex items-center gap-2 border-t pt-1">
                    <span
                        aria-hidden="true"
                        className="size-2 rounded-full bg-warning"
                    />
                    <span className="flex-1">
                        {t('brain.graph.reviewLegend')}
                    </span>
                </li>
            ) : null}
        </ul>
    );
}
