import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type {
    BrainGraphEdgeInput,
    BrainGraphNodeInput,
} from '@/lib/brain-force-layout';
import {
    clearGraph,
    discardGraph,
    graphGeneration,
    readGraph,
    saveGraph,
    type StoredGraph,
} from '@/lib/graph-session-store';
import { batch as graphBatch, revision as graphRevision } from '@/routes/graph';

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

/** Abort reason that tells a running stream to drop its batches instead of keeping them. */
const SESSION_REJECTED = 'graph-session-rejected';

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
    revision: string | null;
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
        revision: entry.revision,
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
    /** The brain revision when the page was rendered. */
    revision: string | null;
    /** Filtered views show their own server selection instead of the kept stream. */
    canRestore: boolean;
};

/**
 * Keeps one live background request, preserving completed batches on Stop or Retry.
 * The loaded stream is kept in memory for the session and shown again once its revision is confirmed.
 */
export function useProgressiveGraph(
    initial: GraphBatch,
    scopeId: string | null,
    isWholeBrainBatch: boolean,
    session: GraphSession,
) {
    const [state, setState] = useState<LoadState | null>(null);
    const [isOutdated, setIsOutdated] = useState(false);
    const active = useRef<AbortController | null>(null);
    const retryAt = useRef(0);
    const { key, revision, canRestore } = session;
    const stream = state?.initial === initial ? state : null;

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

    // The server batch stays on screen until the server confirms the kept graph is current.
    useEffect(() => {
        const entry = canRestore ? readGraph(key) : null;
        if (entry === null || scopeId === null) {
            return;
        }

        // The server disabled reuse, for example above the item limit: load fresh without a hint.
        if (revision === null) {
            discardGraph(entry);

            return;
        }

        if (entry.revision !== revision) {
            discardGraph(entry);
            setIsOutdated(true);

            return;
        }

        const controller = new AbortController();
        const since = graphGeneration();
        // Never replace a stream the user started while the check was running.
        const adopt = (current: LoadState | null): LoadState =>
            current?.initial === initial
                ? current
                : restoredState(initial, isWholeBrainBatch, entry);

        fetch(graphRevision.url({ query: { scope: scopeId } }), {
            signal: controller.signal,
            headers: { Accept: 'application/json' },
        })
            .then(async (response) => {
                if (isSessionRejection(response.status)) {
                    active.current?.abort(SESSION_REJECTED);
                    clearGraph();
                    setState(null);

                    return;
                }

                if (!response.ok) {
                    return;
                }

                const current = (await response.json()) as {
                    revision?: unknown;
                };
                const isStillKept =
                    graphGeneration() === since && readGraph(key) === entry;
                if (!isStillKept || controller.signal.aborted) {
                    return;
                }

                if (current.revision === null) {
                    discardGraph(entry);
                } else if (current.revision === entry.revision) {
                    setState(adopt);
                } else {
                    discardGraph(entry);
                    setIsOutdated(active.current === null);
                }
            })
            // A failed check keeps the server batch; the kept graph is never shown unconfirmed.
            .catch(() => undefined);

        return () => controller.abort();
    }, [initial, isWholeBrainBatch, key, revision, canRestore, scopeId]);

    async function start(): Promise<void> {
        if (
            active.current !== null ||
            scopeId === null ||
            stream?.hasFinished
        ) {
            return;
        }

        const controller = new AbortController();
        active.current = controller;
        const { signal } = controller;
        // Without a revision the server does not allow reuse, so nothing is kept.
        const loadRevision = stream?.revision ?? revision;
        const since = graphGeneration();
        let streamed =
            stream?.streamed ?? (isWholeBrainBatch ? initial : EMPTY_BATCH);
        let displayed = stream?.displayed ?? initial;
        const hasInitialSelection =
            !isWholeBrainBatch && initial.nodes.length > 0;
        let hasFinished = false;
        let hasFailed = false;
        let isRejected = false;

        function publish(isLoading: boolean): void {
            if (key !== null && loadRevision !== null) {
                saveGraph(
                    { key, revision: loadRevision, streamed, hasFinished },
                    since,
                );
            }

            setState({
                initial,
                revision: loadRevision,
                streamed,
                displayed,
                isLoading,
                hasFinished,
                hasFailed,
            });
        }

        setIsOutdated(false);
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
            active.current = null;
            if (isRejected || signal.reason === SESSION_REJECTED) {
                // Drop what this session streamed instead of keeping it on screen or in memory.
                clearGraph();
                setState(null);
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
        isOutdated,
        start,
        stop,
    };
}
