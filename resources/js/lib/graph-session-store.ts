import { router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import type { GraphBatch } from '@/hooks/use-progressive-graph';
import type { InstitutaPerimeter } from '@/types/instituta';

export type StoredGraph = {
    key: string;
    revision: string;
    streamed: GraphBatch;
    hasFinished: boolean;
};

/**
 * Memory only, never storage: a shared browser must not keep one person's brain after sign-out,
 * and a full reload starts again from the overview.
 */
let stored: StoredGraph | null = null;
let isWatchingSession = false;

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

export function readGraph(key: string | null): StoredGraph | null {
    return key !== null && stored?.key === key ? stored : null;
}

export function saveGraph(entry: StoredGraph): void {
    stored = entry;

    // Sign-out, session end and a scope or organisation switch all arrive as a page without this key.
    if (!isWatchingSession) {
        isWatchingSession = true;
        router.on('navigate', (event) => {
            if (stored !== null && keyOf(event.detail.page) !== stored.key) {
                stored = null;
            }
        });
    }
}

export function clearGraph(): void {
    stored = null;
}
