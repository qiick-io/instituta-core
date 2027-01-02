import { describe, expect, it, vi } from 'vite-plus/test';
import type { GraphBatch } from '@/hooks/use-progressive-graph';
import {
    clearGraph,
    graphStoreKey,
    readGraph,
    saveGraph,
} from '@/lib/graph-session-store';
import type { InstitutaPerimeter } from '@/types/instituta';

const listeners = vi.hoisted(
    () => [] as Array<(event: { detail: { page: unknown } }) => void>,
);

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (_name: string, listener: (typeof listeners)[number]) => {
            listeners.push(listener);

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

function navigate(userId: string | null, next = perimeter): void {
    const page = {
        props: {
            auth: { user: userId === null ? null : { id: userId } },
            instituta: { perimeter: next },
        },
    };
    listeners.forEach((listener) => listener({ detail: { page } }));
}

function save(): string {
    const key = graphStoreKey('user-a', perimeter) as string;
    saveGraph({ key, revision: 'r1', streamed: batch, hasFinished: false });

    return key;
}

describe('graph session store', () => {
    it('keeps the graph only for the same user and perimeter', () => {
        const key = save();

        navigate('user-a');
        expect(readGraph(key)?.streamed.nextCursor).toBe('cursor');
        expect(readGraph(graphStoreKey('user-b', perimeter))).toBeNull();
        expect(graphStoreKey(null, perimeter)).toBeNull();
    });

    it('forgets the graph on sign-out, session end and scope change', () => {
        let key = save();
        navigate(null);
        expect(readGraph(key)).toBeNull();

        key = save();
        navigate('user-a', { ...perimeter, scope_id: 'company-b' });
        expect(readGraph(key)).toBeNull();

        key = save();
        clearGraph();
        expect(readGraph(key)).toBeNull();
        expect(listeners).toHaveLength(1);
    });
});
