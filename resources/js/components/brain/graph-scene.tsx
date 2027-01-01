import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    BrainGraphCanvas,
    type CentreRequest,
    type GraphColourBy,
} from '@/components/brain/brain-graph-canvas';
import { GraphItemCard } from '@/components/brain/graph-item-card';
import { GraphLegend } from '@/components/brain/graph-legend';
import { GraphPathCard } from '@/components/brain/graph-path-card';
import { Spinner } from '@/components/ui/spinner';
import { useAreaLabel } from '@/hooks/use-area-label';
import { useBrainLayout } from '@/hooks/use-brain-layout';
import type {
    BrainGraphEdgeInput,
    BrainGraphNodeInput,
    PlacedBrainNode,
} from '@/lib/brain-force-layout';
import { initialGraphPath, shortestPath } from '@/lib/brain-graph-path';
import { legendColour, matchingNodeIds } from '@/lib/brain-graph-render';
import type { GraphBatch } from '@/hooks/use-progressive-graph';
import { graph } from '@/routes';
import { show as explorerShow } from '@/routes/explorer';

type Props = {
    batch: GraphBatch;
    overviewEdges: BrainGraphEdgeInput[];
    areas: string[];
    areaCounts: Record<string, number>;
    hiddenIds: string[] | null;
    search: string;
    focus: string | null;
    to: string | null;
    colourBy: GraphColourBy;
    isGrouped: boolean;
    isOverview: boolean;
    isProgressive: boolean;
    isStreaming: boolean;
    isPartial: boolean;
    onExpandArea: (area: string) => void;
    onExpandNode: (key: string) => void;
    onUpdatePath: (focus: string | null, to: string | null) => void;
};

/** Canvas and selection state shared by the area overview and expanded graph. */
export function GraphScene({
    batch,
    overviewEdges,
    areas,
    areaCounts,
    hiddenIds,
    search,
    focus,
    to,
    colourBy,
    isGrouped,
    isOverview,
    isProgressive,
    isStreaming,
    isPartial,
    onExpandArea,
    onExpandNode,
    onUpdatePath,
}: Props) {
    const { t } = useTranslation();
    const areaLabel = useAreaLabel();
    const overviewNodes = useMemo<BrainGraphNodeInput[]>(
        () =>
            isOverview
                ? areas.map((area) => ({
                      id: `area:${area}`,
                      stable_key: area,
                      area,
                      title: t('brain.graph.areaNode', {
                          area: areaLabel(area),
                          items: areaCounts[area],
                      }),
                      areaCount: areaCounts[area],
                      status: '',
                      degree: 0,
                      open_proposals: 0,
                      open_gaps: 0,
                      changed_at: null,
                  }))
                : [],
        [isOverview, areas, areaCounts, areaLabel, t],
    );
    const nodes = isOverview ? overviewNodes : batch.nodes;
    const edges = isOverview ? overviewEdges : batch.edges;
    const matchIds = useMemo(
        () => (search === '' ? null : matchingNodeIds(nodes, [], search)),
        [nodes, search],
    );
    const { layout, hasSettled } = useBrainLayout(
        nodes,
        edges,
        isGrouped && !isOverview,
        isProgressive && !isOverview,
        isStreaming && !isOverview,
        areaCounts,
    );
    const [selection, setSelection] = useState<{ id: string | null } | null>(
        null,
    );
    const [centreRequest, setCentreRequest] = useState<CentreRequest>(null);
    const [fitRequest, setFitRequest] = useState(0);
    const [traceOverride, setTraceOverride] = useState<{
        fromId: string;
        toId: string;
    } | null>();
    const selectedId =
        selection === null
            ? (nodes.find((node) => node.stable_key === focus)?.id ??
              (search !== '' && nodes.length === 1 ? nodes[0].id : null))
            : selection.id;
    const nodesById = useMemo(
        () => new Map(layout?.map((node) => [node.id, node])),
        [layout],
    );
    const selected =
        selectedId === null ? undefined : nodesById.get(selectedId);
    const trace = useMemo(() => {
        if (traceOverride === undefined) {
            return initialGraphPath(nodes, edges, focus, to, []);
        }

        return traceOverride === null
            ? null
            : {
                  ...traceOverride,
                  ids: shortestPath(
                      traceOverride.fromId,
                      traceOverride.toId,
                      edges,
                      (id) => !hiddenIds?.includes(id),
                  ),
              };
    }, [traceOverride, nodes, edges, focus, to, hiddenIds]);
    const neighbours = useMemo(() => {
        const ids = new Set<string>();

        for (const edge of edges) {
            if (edge.from === selectedId) {
                ids.add(edge.to);
            } else if (edge.to === selectedId) {
                ids.add(edge.from);
            }
        }

        return [...ids]
            .flatMap((id) => {
                const node = nodesById.get(id);

                return node === undefined || hiddenIds?.includes(id)
                    ? []
                    : [node];
            })
            .sort((first, second) => second.degree - first.degree);
    }, [edges, nodesById, selectedId, hiddenIds]);
    const { countsByArea, hasReviewItems } = useMemo(() => {
        const countsByArea = new Map<string, number>();
        const hidden = new Set(hiddenIds);
        let hasReviewItems = false;

        for (const node of nodes) {
            if (!hidden.has(node.id)) {
                countsByArea.set(
                    node.area,
                    (countsByArea.get(node.area) ?? 0) + (node.areaCount ?? 1),
                );
                hasReviewItems ||= node.open_gaps + node.open_proposals > 0;
            }
        }

        return { countsByArea, hasReviewItems };
    }, [nodes, hiddenIds]);
    const areaLabels = useMemo(
        () => (isGrouped && !isOverview ? areas.map(areaLabel) : null),
        [isGrouped, isOverview, areas, areaLabel],
    );

    function select(id: string | null, shouldExpand = false): void {
        const node = id === null ? undefined : nodesById.get(id);

        if (isOverview && shouldExpand && node) {
            onExpandArea(node.area);

            return;
        }

        setSelection({ id });
        setTraceOverride(null);

        if (!isOverview) {
            if (
                shouldExpand &&
                node &&
                isPartial &&
                !isProgressive &&
                node.stable_key !== focus
            ) {
                onExpandNode(node.stable_key);
            } else {
                onUpdatePath(node?.stable_key ?? null, null);
            }
        }
    }

    function open(node: PlacedBrainNode): void {
        if (isOverview) {
            onExpandArea(node.area);
        } else {
            router.visit(explorerShow.url(node.stable_key));
        }
    }

    function traceTo(id: string): void {
        const node = nodesById.get(id);

        if (
            isOverview ||
            selected === undefined ||
            node === undefined ||
            selected.id === id
        ) {
            select(id, isOverview);

            return;
        }

        setTraceOverride({ fromId: selected.id, toId: id });
        onUpdatePath(selected.stable_key, node.stable_key);
        setFitRequest((request) => request + 1);
    }

    function centreOn(id: string): void {
        setCentreRequest({ id, nonce: Date.now() });
    }

    if (layout === null) {
        return (
            <div
                className="flex min-h-[28rem] flex-1 items-center justify-center gap-2 rounded-xl border bg-card text-sm text-muted-foreground"
                role="status"
            >
                <Spinner />
                {t('brain.graph.layingOut')}
            </div>
        );
    }

    const traceFrom = trace === null ? undefined : nodesById.get(trace.fromId);
    const traceEnd = trace === null ? undefined : nodesById.get(trace.toId);

    return (
        <div className="relative min-h-[28rem] flex-1">
            <BrainGraphCanvas
                nodes={layout}
                edges={edges}
                areas={areas}
                hiddenAreas={[]}
                matchIds={matchIds}
                hiddenIds={hiddenIds}
                colourBy={isOverview ? 'area' : colourBy}
                pathIds={trace?.ids ?? null}
                areaLabels={areaLabels}
                selectedId={selectedId}
                onSelect={select}
                onOpen={open}
                onTrace={traceTo}
                centreRequest={centreRequest}
                fitRequest={fitRequest}
                isProgressive={isProgressive}
                isStreaming={isStreaming}
                isOverview={isOverview}
                hasSettled={hasSettled}
            />
            <GraphLegend
                colourBy={isOverview ? 'area' : colourBy}
                visibleAreas={areas.filter((area) => countsByArea.has(area))}
                areas={areas}
                countsByArea={countsByArea}
                areaLabel={areaLabel}
                hasReviewItems={hasReviewItems}
                onExpandArea={isOverview ? onExpandArea : undefined}
            />
            {search !== '' && selected === undefined && trace === null ? (
                <p
                    className="absolute top-3 left-3 rounded-full border bg-card/90 px-3 py-1 text-xs text-muted-foreground shadow-sm backdrop-blur"
                    aria-live="polite"
                >
                    {t('brain.graph.matches', {
                        count: nodes.length - (hiddenIds?.length ?? 0),
                    })}
                </p>
            ) : null}
            {traceFrom && traceEnd && trace !== null ? (
                <GraphPathCard
                    from={traceFrom}
                    to={traceEnd}
                    steps={
                        trace.ids?.flatMap((id) => {
                            const node = nodesById.get(id);

                            return node ? [node] : [];
                        }) ?? null
                    }
                    areaColour={(area) => legendColour(area, areas)}
                    isPartial={isPartial}
                    onFocus={centreOn}
                    onClose={() => {
                        setTraceOverride(null);
                        onUpdatePath(selected?.stable_key ?? null, null);
                    }}
                />
            ) : !isOverview && selected ? (
                <GraphItemCard
                    item={selected}
                    neighbours={neighbours}
                    focusGraphHref={
                        isPartial &&
                        !isProgressive &&
                        selected.stable_key !== focus
                            ? graph.url({
                                  query: { focus: selected.stable_key },
                              })
                            : undefined
                    }
                    areaLabel={areaLabel}
                    areaColour={(area) => legendColour(area, areas)}
                    onSelectNeighbour={(id) => {
                        select(id);
                        centreOn(id);
                    }}
                    onClose={() => select(null)}
                />
            ) : null}
        </div>
    );
}
