import type { Page } from '@inertiajs/core';
import { describe, expect, it, vi } from 'vite-plus/test';
import type { GraphBatch } from '@/hooks/use-progressive-graph';
import {
    clearGraph,
    discardGraph,
    forgetOnSessionChange,
    graphGeneration,
    graphStoreKey,
    readGraph,
    saveGraph,
} from '@/lib/graph-session-store';
import type { InstitutaPerimeter } from '@/types/instituta';

vi.mock('@inertiajs/react', () => ({
    router: { on: () => () => undefined },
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

function save(): string {
    const key = graphStoreKey('user-a', perimeter) as string;
    forgetOnSessionChange(page('user-a'));
    saveGraph(
        { key, revision: 'r1', streamed: batch, hasFinished: false },
        graphGeneration(),
    );

    return key;
}

describe('graph session store', () => {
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

    it('ignores saves from a stream started before an invalidation', () => {
        const key = save();
        const since = graphGeneration();
        clearGraph();
        saveGraph(
            { key, revision: 'r1', streamed: batch, hasFinished: true },
            since,
        );
        expect(readGraph(key)).toBeNull();

        // A change of identity also invalidates a stream saved later under the old key.
        forgetOnSessionChange(page('user-a'));
        const before = graphGeneration();
        forgetOnSessionChange(page('user-b'));
        saveGraph(
            { key, revision: 'r1', streamed: batch, hasFinished: true },
            before,
        );
        expect(readGraph(key)).toBeNull();
    });

    it('discards only the stale entry it checked', () => {
        const key = save();
        const stale = readGraph(key);
        saveGraph(
            { key, revision: 'r2', streamed: batch, hasFinished: true },
            graphGeneration(),
        );
        discardGraph(stale!);
        expect(readGraph(key)?.revision).toBe('r2');
    });
});
