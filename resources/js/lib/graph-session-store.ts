import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import type { GraphBatch } from '@/hooks/use-progressive-graph';
import type {
    BrainGraphNodeInput,
    PlacedBrainNode,
} from '@/lib/brain-force-layout';
import type { InstitutaPerimeter } from '@/types/instituta';

/** A kept graph is a snapshot, not live data, so it expires quickly. */
export const GRAPH_KEEP_MILLISECONDS = 10 * 60 * 1_000;

export type StoredGraph = {
    key: string;
    /** Epoch milliseconds when the load began; shown as "Loaded at" and used for expiry. */
    loadedAt: number;
    streamed: GraphBatch;
    hasFinished: boolean;
};

export type GraphCamera = { x: number; y: number; k: number };

/**
 * How the kept graph looked: its settled layouts and the camera, so coming back shows the same
 * picture instead of the seed spiral settling again. Tied to the kept stream by identity.
 */
export type GraphView = {
    nodes: BrainGraphNodeInput[];
    free: PlacedBrainNode[] | null;
    grouped: PlacedBrainNode[] | null;
    /** The layout on screen when the graph was left, and the camera that belongs to it. */
    shown: PlacedBrainNode[] | null;
    camera: GraphCamera | null;
};

/**
 * Memory only, never storage: a shared browser must not keep one person's brain after sign-out,
 * and a full reload starts again from the overview. No server marker exists, so every refresh
 * or continued load reads through the perimeter-checked batch endpoint.
 */
let stored: StoredGraph | null = null;
let view: GraphView | null = null;
/** Bumped on every invalidation, so a stream started before it can no longer save. */
let generation = 0;
let lastPageKey: string | null | undefined;
const listeners = new Set<() => void>();

/** Carries only "forget it" between this browser's tabs, never graph data. */
export const GRAPH_SESSION_CHANNEL = 'instituta-graph-session';
const channel =
    typeof BroadcastChannel === 'undefined'
        ? null
        : new BroadcastChannel(GRAPH_SESSION_CHANNEL);

/** The user and the whole perimeter (organisation principal, scope, role and limits) own the graph. */
export function graphStoreKey(
    userId: string | null | undefined,
    perimeter: InstitutaPerimeter | null | undefined,
): string | null {
    return userId && perimeter ? JSON.stringify([userId, perimeter]) : null;
}

function keyOf(page: Page): string | null {
    const props = page.props as {
        auth?: { user?: { id?: string } | null };
        instituta?: { perimeter?: InstitutaPerimeter | null };
    };

    return graphStoreKey(props.auth?.user?.id, props.instituta?.perimeter);
}

export function graphGeneration(): number {
    return generation;
}

/** The kept graph for this key, unless it expired. */
export function readGraph(
    key: string | null,
    now = Date.now(),
): StoredGraph | null {
    if (key === null || stored?.key !== key) {
        return null;
    }

    if (now - stored.loadedAt >= GRAPH_KEEP_MILLISECONDS) {
        // Read during render: forget it quietly, nothing on screen shows an expired entry.
        stored = null;
        view = null;
        generation++;

        return null;
    }

    return stored;
}

/** Ignored when the store was invalidated after the caller read graphGeneration(). */
export function saveGraph(entry: StoredGraph, since: number): void {
    if (since === generation) {
        stored = entry;
    }
}

/** Called when the kept graph is forgotten here or in another tab, so a mounted view can drop it. */
export function onGraphCleared(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** The kept view of these nodes, only while they are still the kept stream's nodes. */
export function readGraphView(nodes: BrainGraphNodeInput[]): GraphView | null {
    return view?.nodes === nodes && stored?.streamed.nodes === nodes
        ? view
        : null;
}

/** Keeps settled layouts of the kept stream; any other selection is ignored. */
export function saveGraphLayout(
    nodes: BrainGraphNodeInput[],
    free: PlacedBrainNode[] | null,
    grouped: PlacedBrainNode[] | null,
): void {
    if (stored?.streamed.nodes !== nodes || (free ?? grouped) === null) {
        return;
    }

    const isSameNodes = view?.nodes === nodes;
    view = {
        nodes,
        free,
        grouped,
        shown: isSameNodes ? (view?.shown ?? null) : null,
        camera: isSameNodes ? (view?.camera ?? null) : null,
    };
}

/** Whether the kept graph was left in the grouped layout, so a return keeps that layout. */
export function wasGraphGrouped(nodes: BrainGraphNodeInput[]): boolean {
    const kept = readGraphView(nodes);

    return kept !== null && kept.shown !== null && kept.shown === kept.grouped;
}

/** The camera last used on this kept layout; another layout has no camera of its own yet. */
export function readGraphCamera(placed: PlacedBrainNode[]): GraphCamera | null {
    const kept = view === null ? null : readGraphView(view.nodes);

    return kept !== null && kept.shown === placed ? kept.camera : null;
}

export function saveGraphCamera(
    placed: PlacedBrainNode[],
    camera: GraphCamera,
): void {
    const kept = view === null ? null : readGraphView(view.nodes);

    if (kept !== null && (kept.free === placed || kept.grouped === placed)) {
        view = { ...kept, shown: placed, camera: { ...camera } };
    }
}

function forget(): void {
    stored = null;
    view = null;
    generation++;
    listeners.forEach((listener) => listener());
}

/** Forgets the kept graph in this tab and tells the browser's other tabs to do the same. */
export function clearGraph(): void {
    forget();
    channel?.postMessage('clear');
}

if (channel !== null) {
    channel.onmessage = (event: MessageEvent) => {
        if (event.data === 'clear') {
            forget();
        }
    };
}

/** Sign-out, session end and an organisation or scope switch all arrive as a page with another key. */
export function forgetOnSessionChange(page: Page): void {
    const key = keyOf(page);

    if (
        (lastPageKey !== undefined && key !== lastPageKey) ||
        (stored !== null && stored.key !== key)
    ) {
        clearGraph();
    }

    lastPageKey = key;
}

// Inertia skips `navigate` when a visit replaces the current URL, such as the scope switch
// redirecting back, so successful visits are watched too.
router.on('navigate', (event) => forgetOnSessionChange(event.detail.page));
router.on('success', (event) => forgetOnSessionChange(event.detail.page));
// Any write this user makes in the session can change the brain, so the snapshot goes.
router.on('before', (event) => {
    if (event.detail.visit.method !== 'get') {
        clearGraph();
    }
});
