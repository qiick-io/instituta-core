import type { Page } from '@inertiajs/core';
import { describe, expect, it, vi } from 'vite-plus/test';
import type { GraphBatch } from '@/hooks/use-progressive-graph';
import {
    clearGraph,
    forgetOnSessionChange,
    GRAPH_SESSION_CHANNEL,
    GRAPH_KEEP_MILLISECONDS,
    graphGeneration,
    graphStoreKey,
    onGraphCleared,
    readGraph,
    readGraphCamera,
    readGraphView,
    saveGraph,
    saveGraphCamera,
    saveGraphLayout,
    wasGraphGrouped,
} from '@/lib/graph-session-store';
import type { InstitutaPerimeter } from '@/types/instituta';

const listeners = vi.hoisted(
    () => new Map<string, (event: { detail: unknown }) => void>(),
);

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (name: string, listener: (event: { detail: unknown }) => void) => {
            listeners.set(name, listener);

            return () => undefined;
        },
    },
}));

const perimeter = {
    principal_id: 'principal-a',
    scope_type: 'organisation',
    scope_id: 'org-a',
    role: 'owner',
} as InstitutaPerimeter;
const batch: GraphBatch = {
    nodes: [],
    edges: [],
    nextCursor: 'cursor',
    hasTruncatedEdges: false,
};

function page(userId: string | null, next = perimeter): Page {
    return {
        props: {
            auth: { user: userId === null ? null : { id: userId } },
            instituta: { perimeter: next },
        },
    } as unknown as Page;
}

function save(loadedAt = Date.now()): string {
    const key = graphStoreKey('user-a', perimeter) as string;
    forgetOnSessionChange(page('user-a'));
    saveGraph(
        { key, loadedAt, streamed: batch, hasFinished: false },
        graphGeneration(),
    );

    return key;
}

describe('graph session store', () => {
    it('keeps the settled layout and camera of the kept stream until it is forgotten', () => {
        save();
        const placed = [{ ...batch, x: 1, y: 2, radius: 6 }] as never[];
        const other: GraphBatch['nodes'] = [];

        saveGraphLayout(other, placed, null);
        expect(readGraphView(other)).toBeNull();

        saveGraphLayout(batch.nodes, placed, null);
        saveGraphCamera(placed, { x: 10, y: 20, k: 0.5 });
        expect(readGraphView(batch.nodes)?.free).toBe(placed);
        expect(readGraphCamera(placed)).toEqual({ x: 10, y: 20, k: 0.5 });

        clearGraph();
        expect(readGraphView(batch.nodes)).toBeNull();
        expect(readGraphCamera(placed)).toBeNull();
    });

    it('keeps the camera only for the layout that was on screen', () => {
        save();
        const free = [] as never[];
        const grouped = [] as never[];

        saveGraphLayout(batch.nodes, free, grouped);
        saveGraphCamera(grouped, { x: 1, y: 2, k: 3 });

        expect(wasGraphGrouped(batch.nodes)).toBe(true);
        expect(readGraphCamera(grouped)).toEqual({ x: 1, y: 2, k: 3 });
        expect(readGraphCamera(free)).toBeNull();

        saveGraphCamera(free, { x: 4, y: 5, k: 6 });
        expect(wasGraphGrouped(batch.nodes)).toBe(false);
        expect(readGraphCamera(grouped)).toBeNull();
    });

    it('keeps the graph only for the same user and perimeter', () => {
        const key = save();

        forgetOnSessionChange(page('user-a'));
        expect(readGraph(key)?.streamed.nextCursor).toBe('cursor');
        expect(readGraph(graphStoreKey('user-b', perimeter))).toBeNull();
        expect(graphStoreKey(null, perimeter)).toBeNull();
    });

    it('forgets the graph on sign-out, session end and scope change', () => {
        let key = save();
        forgetOnSessionChange(page(null));
        expect(readGraph(key)).toBeNull();

        key = save();
        forgetOnSessionChange(
            page('user-a', { ...perimeter, scope_id: 'company-b' }),
        );
        expect(readGraph(key)).toBeNull();
    });

    it('expires the graph after the keep time', () => {
        const loadedAt = Date.now();
        const key = save(loadedAt);

        expect(
            readGraph(key, loadedAt + GRAPH_KEEP_MILLISECONDS - 1),
        ).not.toBeNull();
        expect(readGraph(key, loadedAt + GRAPH_KEEP_MILLISECONDS)).toBeNull();
        expect(readGraph(key, loadedAt)).toBeNull();
    });

    it('forgets the graph on any write visit but not on reads', () => {
        const key = save();
        const before = listeners.get('before');

        before?.({ detail: { visit: { method: 'get' } } });
        expect(readGraph(key)).not.toBeNull();
        before?.({ detail: { visit: { method: 'post' } } });
        expect(readGraph(key)).toBeNull();
    });

    it('ignores saves from a stream started before an invalidation', () => {
        const key = save();
        const since = graphGeneration();
        clearGraph();
        saveGraph(
            { key, loadedAt: Date.now(), streamed: batch, hasFinished: true },
            since,
        );
        expect(readGraph(key)).toBeNull();
    });

    it('tells a mounted view when the graph is forgotten', () => {
        save();
        const cleared = vi.fn();
        const stopListening = onGraphCleared(cleared);

        clearGraph();
        stopListening();
        clearGraph();

        expect(cleared).toHaveBeenCalledTimes(1);
    });

    it('forgets the graph when another tab signs out or invalidates, without sending data', async () => {
        const key = save();
        const cleared = vi.fn();
        const stopListening = onGraphCleared(cleared);
        const otherTab = new BroadcastChannel(GRAPH_SESSION_CHANNEL);
        const received: unknown[] = [];
        otherTab.onmessage = (event) => received.push(event.data);

        otherTab.postMessage('clear');
        await vi.waitFor(() => expect(cleared).toHaveBeenCalled());
        expect(readGraph(key)).toBeNull();

        clearGraph();
        await vi.waitFor(() => expect(received).toEqual(['clear']));
        stopListening();
        otherTab.close();
    });
});
