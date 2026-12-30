import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { graph } from '@/routes';

export const GRAPH_CONTENT_PROPS = [
    'nodes',
    'edges',
    'pagination',
    'hasTruncatedNodes',
    'hasTruncatedEdges',
    'availableAreas',
    'areaNames',
    'collectionQuery',
];

/** Reloads graph collections when search or area filters change and resets their page. */
export function useGraphCollectionQuery(
    search: string,
    shownAreas: string[],
    collectionQuery: { search: string; areas: string[] },
) {
    const [urlSearch, setUrlSearch] = useState(collectionQuery.search);
    useEffect(() => {
        const timer = window.setTimeout(
            () => setUrlSearch(search.trim().slice(0, 200)),
            350,
        );

        return () => window.clearTimeout(timer);
    }, [search]);
    const areaFilter = shownAreas.join(',');
    const hasCollectionChanged =
        urlSearch !== collectionQuery.search ||
        areaFilter !== collectionQuery.areas.join(',');

    useEffect(() => {
        if (!hasCollectionChanged) {
            return;
        }

        const query = new URLSearchParams(window.location.search);
        for (const key of ['page', 'focus', 'to', 'search', 'area']) {
            query.delete(key);
        }

        if (urlSearch !== '') {
            query.set('search', urlSearch);
        }
        if (areaFilter !== '') {
            query.set('area', areaFilter);
        }

        let cancelVisit: (() => void) | undefined;
        router.get(graph.url(), Object.fromEntries(query), {
            only: GRAPH_CONTENT_PROPS,
            preserveScroll: true,
            preserveState: true,
            replace: true,
            onCancelToken: (token) => {
                cancelVisit = token.cancel;
            },
        });

        return () => cancelVisit?.();
    }, [areaFilter, hasCollectionChanged, urlSearch]);

    return { hasCollectionChanged, urlSearch };
}
