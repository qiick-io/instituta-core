import { useCallback, useEffect, useState } from 'react';
import type {
    BrainGraphEdgeInput,
    BrainGraphNodeInput,
} from '@/lib/brain-force-layout';
import { expand as expandRoute } from '@/routes/graph';

type ExpandPage = {
    nodes: BrainGraphNodeInput[];
    edges: BrainGraphEdgeInput[];
};

function mergeById(
    current: BrainGraphNodeInput[],
    incoming: BrainGraphNodeInput[],
): BrainGraphNodeInput[] {
    const nodesById = new Map(current.map((node) => [node.id, node]));

    for (const node of incoming) {
        nodesById.set(node.id, node);
    }

    return [...nodesById.values()];
}

function mergeEdges(
    current: BrainGraphEdgeInput[],
    incoming: BrainGraphEdgeInput[],
): BrainGraphEdgeInput[] {
    const seen = new Set(
        current.map((edge) =>
            edge.from < edge.to
                ? `${edge.from}|${edge.to}`
                : `${edge.to}|${edge.from}`,
        ),
    );
    const merged = [...current];

    for (const edge of incoming) {
        const key =
            edge.from < edge.to
                ? `${edge.from}|${edge.to}`
                : `${edge.to}|${edge.from}`;

        if (seen.has(key)) {
            continue;
        }

        seen.add(key);
        merged.push(edge);
    }

    return merged;
}

function withDegrees(
    nodes: BrainGraphNodeInput[],
    edges: BrainGraphEdgeInput[],
): BrainGraphNodeInput[] {
    const degrees = new Map<string, number>();

    for (const edge of edges) {
        degrees.set(edge.from, (degrees.get(edge.from) ?? 0) + 1);
        degrees.set(edge.to, (degrees.get(edge.to) ?? 0) + 1);
    }

    return nodes.map((node) => ({
        ...node,
        degree: degrees.get(node.id) ?? 0,
    }));
}

/**
 * Keeps the graph payload bounded: starts from the server page and merges neighbours on expand.
 */
export function useBoundedGraph(
    initialNodes: BrainGraphNodeInput[],
    initialEdges: BrainGraphEdgeInput[],
): {
    nodes: BrainGraphNodeInput[];
    edges: BrainGraphEdgeInput[];
    expandNode: (stableKey: string) => Promise<void>;
    isExpanding: boolean;
} {
    const [nodes, setNodes] = useState(initialNodes);
    const [edges, setEdges] = useState(initialEdges);
    const [isExpanding, setIsExpanding] = useState(false);

    useEffect(() => {
        setNodes(initialNodes);
        setEdges(initialEdges);
    }, [initialNodes, initialEdges]);

    const expandNode = useCallback(
        async (stableKey: string) => {
            setIsExpanding(true);

            try {
                const response = await fetch(
                    expandRoute.url(stableKey, {
                        query: {
                            shown: nodes.map((node) => node.id).join(','),
                        },
                    }),
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                    },
                );

                if (!response.ok) {
                    throw new Error(`Expand failed: ${response.status}`);
                }

                const page = (await response.json()) as ExpandPage;
                setEdges((currentEdges) => {
                    const nextEdges = mergeEdges(currentEdges, page.edges);
                    setNodes((currentNodes) =>
                        withDegrees(
                            mergeById(currentNodes, page.nodes),
                            nextEdges,
                        ),
                    );

                    return nextEdges;
                });
            } finally {
                setIsExpanding(false);
            }
        },
        [nodes],
    );

    return { nodes, edges, expandNode, isExpanding };
}
