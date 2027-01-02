import { router } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type {
    BrainGraphEdgeInput,
    BrainGraphNodeInput,
} from '@/lib/brain-force-layout';
import {
    clearGraph,
    GRAPH_KEEP_MILLISECONDS,
    graphGeneration,
    onGraphCleared,
    readGraph,
    saveGraph,
    type StoredGraph,
} from '@/lib/graph-session-store';
import { batch as graphBatch } from '@/routes/graph';

export type GraphBatch = {
    nodes: BrainGraphNodeInput[];
    edges: BrainGraphEdgeInput[];
    nextCursor: string | null;
    hasTruncatedEdges: boolean;
};

const BATCH_PAUSE_MILLISECONDS = 200;
const DEFAULT_RETRY_PAUSE_MILLISECONDS = 1_000;
const MAX_TIMEOUT_MILLISECONDS = 2_147_483_647;

/**
 * Signed out, access withdrawn, no perimeter any more, or the session now has another scope:
 * the kept graph is not theirs.
 */
function isSessionRejection(status: number): boolean {
    return [401, 403, 404, 409].includes(status);
}

const EMPTY_BATCH: GraphBatch = {
    nodes: [],
    edges: [],
    nextCursor: null,
    hasTruncatedEdges: false,
};

/** Leave time between reads and clear the delay immediately when the user stops. */
function pauseBetweenBatches(
    signal: AbortSignal,
    milliseconds = BATCH_PAUSE_MILLISECONDS,
): Promise<void> {
    return new Promise((resolve) => {
        function resume(): void {
            window.clearTimeout(timer);
            signal.removeEventListener('abort', resume);
            resolve();
        }

        const timer = window.setTimeout(
            resume,
            Math.min(milliseconds, MAX_TIMEOUT_MILLISECONDS),
        );
        signal.addEventListener('abort', resume, { once: true });
    });
}

/** Retry-After can be a delay in seconds or an HTTP date. */
function retryPause(retryAfter: string | null): number {
    if (retryAfter === null) {
        return DEFAULT_RETRY_PAUSE_MILLISECONDS;
    }

    const delay = /^\d+$/.test(retryAfter)
        ? Number(retryAfter) * 1_000
        : Date.parse(retryAfter) - Date.now();

    return Number.isFinite(delay)
        ? Math.max(BATCH_PAUSE_MILLISECONDS, delay)
        : DEFAULT_RETRY_PAUSE_MILLISECONDS;
}

/** Repeated items and links can occur where a focused view overlaps the stream. */
function mergeBatches(first: GraphBatch, second: GraphBatch): GraphBatch {
    const nodes = new Map(
        [...first.nodes, ...second.nodes].map((node) => [node.id, node]),
    );
    const edges = new Map<string, BrainGraphEdgeInput>();
    const degrees = new Map<string, number>();

    for (const edge of [...first.edges, ...second.edges]) {
        const key = `${edge.from}:${edge.to}`;
        if (edges.has(key) || !nodes.has(edge.from) || !nodes.has(edge.to)) {
            continue;
        }

        edges.set(key, edge);
        for (const id of [edge.from, edge.to]) {
            degrees.set(id, (degrees.get(id) ?? 0) + 1);
        }
    }

    return {
        nodes: Array.from(nodes.values(), (node) => ({
            ...node,
            degree: degrees.get(node.id) ?? 0,
        })),
        hasTruncatedEdges: first.hasTruncatedEdges || second.hasTruncatedEdges,
        nextCursor: second.nextCursor,
        edges: [...edges.values()],
    };
}

type LoadState = {
    initial: GraphBatch;
    /** Epoch milliseconds when the load began. */
    loadedAt: number;
    /** Shown from the session's memory rather than loaded on this visit. */
    isRestored: boolean;
    streamed: GraphBatch;
    displayed: GraphBatch;
    isLoading: boolean;
    hasFinished: boolean;
    hasFailed: boolean;
};

/** A kept stream shows over the page's first batch, like a stream that was stopped here. */
function restoredState(
    initial: GraphBatch,
    isWholeBrainBatch: boolean,
    entry: StoredGraph,
): LoadState {
    const hasInitialSelection = !isWholeBrainBatch && initial.nodes.length > 0;

    return {
        initial,
        loadedAt: entry.loadedAt,
        isRestored: true,
        streamed: entry.streamed,
        displayed:
            entry.hasFinished || !hasInitialSelection
                ? entry.streamed
                : mergeBatches(initial, entry.streamed),
        isLoading: false,
        hasFinished: entry.hasFinished,
        hasFailed: false,
    };
}

type GraphSession = {
    /** From graphStoreKey(); null keeps nothing. */
    key: string | null;
    /** Filtered and focused views show their own server selection instead of the kept stream. */
    canRestore: boolean;
};

/**
 * Keeps one live background request, preserving completed batches on Stop or Retry.
 * The loaded stream stays in memory for a short time, so returning to the page shows that
 * snapshot with the time it was loaded; Refresh reads it again.
 */
export function useProgressiveGraph(
    initial: GraphBatch,
    scopeId: string | null,
    isWholeBrainBatch: boolean,
    session: GraphSession,
) {
    const [state, setState] = useState<LoadState | null>(null);
    // The page batch whose kept snapshot was dropped, so it is not shown again.
    const [dropped, setDropped] = useState<GraphBatch | null>(null);
    const active = useRef<AbortController | null>(null);
    const retryAt = useRef(0);
    const { key, canRestore } = session;
    const restored = useMemo(() => {
        const entry = canRestore ? readGraph(key) : null;

        return entry === null
            ? null
            : restoredState(initial, isWholeBrainBatch, entry);
    }, [initial, isWholeBrainBatch, key, canRestore]);
    const stream =
        state?.initial === initial
            ? state
            : dropped === initial
              ? null
              : restored;

    const stop = useCallback((): void => active.current?.abort(), []);

    useEffect(() => {
        const cancelVisit = router.on('before', stop);
        window.addEventListener('pagehide', stop);
        window.addEventListener('popstate', stop);

        return () => {
            stop();
            cancelVisit();
            window.removeEventListener('pagehide', stop);
            window.removeEventListener('popstate', stop);
        };
    }, [initial, stop]);

    // Forgotten here or in another tab (sign-out, a write, a scope change): leave the screen too.
    useEffect(
        () =>
            onGraphCleared(() => {
                active.current?.abort();
                setState(null);
                setDropped(initial);
            }),
        [initial],
    );

    // A snapshot from memory leaves the screen when it expires, even while the page stays open.
    const restoredAt = stream?.isRestored ? stream.loadedAt : null;
    useEffect(() => {
        if (restoredAt === null) {
            return;
        }

        const timer = window.setTimeout(
            () => {
                active.current?.abort();
                setState(null);
                setDropped(initial);
                clearGraph();
            },
            Math.max(0, restoredAt + GRAPH_KEEP_MILLISECONDS - Date.now()),
        );

        return () => window.clearTimeout(timer);
    }, [restoredAt, initial]);

    /** Drops the snapshot and loads the brain again from its first batch. */
    function refresh(): void {
        if (active.current !== null) {
            return;
        }

        clearGraph();
        setDropped(initial);
        void start(true);
    }

    async function start(isFresh = false): Promise<void> {
        const current = isFresh ? null : stream;
        if (
            active.current !== null ||
            scopeId === null ||
            current?.hasFinished
        ) {
            return;
        }

        const controller = new AbortController();
        active.current = controller;
        const { signal } = controller;
        const loadedAt = current?.loadedAt ?? Date.now();
        const isRestored = current?.isRestored ?? false;
        const since = graphGeneration();
        // A refresh rereads the first batch too, instead of trusting the page's copy of it.
        let streamed =
            current?.streamed ??
            (isWholeBrainBatch && !isFresh ? initial : EMPTY_BATCH);
        let displayed = current?.displayed ?? initial;
        const hasInitialSelection =
            !isWholeBrainBatch && initial.nodes.length > 0;
        let hasFinished = false;
        let hasFailed = false;
        let isRejected = false;

        function publish(isLoading: boolean): void {
            // After an invalidation this load's batches belong to nobody: keep them off screen too.
            if (since !== graphGeneration()) {
                return;
            }

            if (key !== null) {
                saveGraph({ key, loadedAt, streamed, hasFinished }, since);
            }

            setState({
                initial,
                loadedAt,
                isRestored,
                streamed,
                displayed,
                isLoading,
                hasFinished,
                hasFailed,
            });
        }

        publish(true);

        try {
            do {
                const wait = retryAt.current - Date.now();
                if (wait > 0) {
                    await pauseBetweenBatches(signal, wait);
                    continue;
                }

                const response = await fetch(
                    graphBatch.url({
                        query: { scope: scopeId, after: streamed.nextCursor },
                    }),
                    { signal, headers: { Accept: 'application/json' } },
                );

                if (response.status === 429) {
                    retryAt.current =
                        Date.now() +
                        retryPause(response.headers.get('Retry-After'));
                    continue;
                }

                if (isSessionRejection(response.status)) {
                    isRejected = true;
                }

                if (!response.ok) {
                    throw new Error('Graph batch failed');
                }

                const batch = (await response.json()) as GraphBatch;
                signal.throwIfAborted();
                streamed = mergeBatches(streamed, batch);
                hasFinished = batch.nextCursor === null;
                displayed =
                    hasFinished || !hasInitialSelection
                        ? streamed
                        : mergeBatches(displayed, batch);
                publish(!hasFinished);

                if (!hasFinished) {
                    await pauseBetweenBatches(signal);
                }
            } while (!signal.aborted && !hasFinished);
        } catch {
            hasFailed = !signal.aborted;
        } finally {
            if (active.current === controller) {
                active.current = null;
            }

            if (isRejected) {
                // Drop what this session streamed; the clear listener takes it off screen.
                clearGraph();
            } else {
                publish(false);
            }
        }
    }

    return {
        batch: stream?.displayed ?? initial,
        loadedCount: stream?.streamed.nodes.length ?? 0,
        isLoading: stream?.isLoading ?? false,
        hasStarted: stream !== null,
        hasFinished:
            stream?.hasFinished ??
            (isWholeBrainBatch && initial.nextCursor === null),
        hasFailed: stream?.hasFailed ?? false,
        /** When a snapshot from the session's memory is shown, the time it was loaded. */
        restoredAt,
        /** When the streamed brain began loading, or null before any stream. */
        loadedAt: stream?.loadedAt ?? null,
        start: () => start(),
        refresh,
        stop,
    };
}
