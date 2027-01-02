import { useEffect, useMemo, useRef, useState } from 'react';
import {
    type BrainGraphEdgeInput,
    type BrainGraphNodeInput,
    layoutBrainGraph,
    layoutProgressiveBrainGraph,
    type PlacedBrainNode,
} from '@/lib/brain-force-layout';
import { readGraphView, saveGraphLayout } from '@/lib/graph-session-store';

type Layouts = {
    nodes: BrainGraphNodeInput[] | null;
    free: PlacedBrainNode[] | null;
    grouped: PlacedBrainNode[] | null;
};

/**
 * The brain laid out for the graph (#282), computed in a Web Worker so a big brain does not
 * freeze the page; where workers are not available it runs on the main thread. Streaming
 * uses a stable spiral, then the worker starts from those positions once the stream stops.
 */
export function useBrainLayout(
    nodes: BrainGraphNodeInput[],
    edges: BrainGraphEdgeInput[],
    grouped: boolean,
    isProgressive: boolean,
    isStreaming: boolean,
    areaCounts: Record<string, number>,
) {
    // The kept brain comes back already settled, so it does not start from the spiral again.
    const [layouts, setLayouts] = useState<Layouts>(() => {
        const kept = readGraphView(nodes);

        return kept === null
            ? { nodes: null, free: null, grouped: null }
            : { nodes, free: kept.free, grouped: kept.grouped };
    });
    const workerRef = useRef<Worker | null>(null);
    const requestId = useRef(0);

    // New items: start over.
    const current: Layouts =
        layouts.nodes === nodes
            ? layouts
            : { nodes, free: null, grouped: null };
    const requested = grouped ? 'grouped' : 'free';
    const settled = current[requested];
    const wanted = settled === null ? requested : null;
    const progressive = useMemo(
        () =>
            isProgressive
                ? layoutProgressiveBrainGraph(
                      nodes,
                      grouped ? areaCounts : null,
                  )
                : null,
        [nodes, isProgressive, grouped, areaCounts],
    );

    useEffect(() => {
        if (isStreaming || wanted === null || nodes.length === 0) {
            return;
        }

        const options = {
            groupByArea: wanted === 'grouped',
            initialPositions: progressive?.map(({ x, y }) => ({ x, y })),
        };
        const store = (placed: PlacedBrainNode[]): void =>
            setLayouts((previous) => {
                const base =
                    previous.nodes === nodes
                        ? previous
                        : { nodes, free: null, grouped: null };

                return { ...base, nodes, [wanted]: placed };
            });

        if (typeof Worker === 'undefined') {
            store(layoutBrainGraph(nodes, edges, options));

            return;
        }

        workerRef.current ??= new Worker(
            new URL('../lib/brain-layout.worker.ts', import.meta.url),
            { type: 'module' },
        );
        const worker = workerRef.current;
        const id = ++requestId.current;
        const onMessage = (
            event: MessageEvent<{ id: number; placed: PlacedBrainNode[] }>,
        ): void => {
            if (event.data.id === id) {
                store(event.data.placed);
            }
        };
        const onError = (): void =>
            store(layoutBrainGraph(nodes, edges, options));

        worker.addEventListener('message', onMessage);
        worker.addEventListener('error', onError);
        worker.postMessage({ id, nodes, edges, options });

        return () => {
            worker.removeEventListener('message', onMessage);
            worker.removeEventListener('error', onError);
        };
    }, [wanted, nodes, edges, isStreaming, progressive]);

    useEffect(() => {
        if (layouts.nodes !== null) {
            saveGraphLayout(layouts.nodes, layouts.free, layouts.grouped);
        }
    }, [layouts]);

    useEffect(
        () => () => {
            workerRef.current?.terminate();
            workerRef.current = null;
        },
        [],
    );

    return {
        layout:
            nodes.length === 0
                ? []
                : (settled ?? current.free ?? current.grouped ?? progressive),
        hasSettled: settled !== null,
    };
}
