import { Head, router } from '@inertiajs/react';
import { Network } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import type { ComponentType } from 'react';
import { useTranslation } from 'react-i18next';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    FirstSourceEmptyState,
    useAddSource,
} from '@/components/brain/add-source';
import {
    BrainGraphCanvas,
    type CentreRequest,
    type GraphColourBy,
} from '@/components/brain/brain-graph-canvas';
import {
    FirstSourceSyncStatus,
    type FirstSourceSync,
} from '@/components/brain/first-source-sync-status';
import { GraphItemCard } from '@/components/brain/graph-item-card';
import { GraphLegend } from '@/components/brain/graph-legend';
import { GraphPathCard } from '@/components/brain/graph-path-card';
import { GraphViewMenu } from '@/components/brain/graph-view-menu';
import type { SourceCreationOptions } from '@/components/brain/source-form-drawer';
import {
    AdjacentPageLinks,
    type AdjacentPages,
} from '@/components/layout/adjacent-page-links';
import { PageLayout } from '@/components/layout/page-layout';
import { Spinner } from '@/components/ui/spinner';
import { useBrainLayout } from '@/hooks/use-brain-layout';
import {
    GRAPH_CONTENT_PROPS,
    useGraphCollectionQuery,
} from '@/hooks/use-graph-collection-query';
import { useAreaLabel } from '@/hooks/use-area-label';
import AppLayout from '@/layouts/app-layout';
import {
    type BrainGraphEdgeInput,
    type BrainGraphNodeInput,
    type PlacedBrainNode,
} from '@/lib/brain-force-layout';
import { initialGraphPath, shortestPath } from '@/lib/brain-graph-path';
import { legendColour, matchingNodeIds } from '@/lib/brain-graph-render';
import type {
    FilterDefinition,
    FilterOption,
    FilterValues,
} from '@/lib/filter-bar';
import { cn } from '@/lib/utils';
import { graph } from '@/routes';
import { show as explorerShow } from '@/routes/explorer';

type Props = {
    hasPerimeter: boolean;
    hasSources: boolean;
    sourceCreation: SourceCreationOptions | null;
    firstSync: FirstSourceSync | null;
    nodes: BrainGraphNodeInput[];
    edges: BrainGraphEdgeInput[];
    pagination: AdjacentPages;
    hasTruncatedNodes: boolean;
    hasTruncatedEdges: boolean;
    availableAreas: string[];
    collectionQuery: { search: string; areas: string[]; focus: string };
    /** Stable key of the item to select first (`?focus=`). */
    focus: string | null;
    /** The rest of the view from the query string (#279). */
    view: {
        areas: string[];
        layout: 'free' | 'constellations';
        /** Stable key of the item to trace a path to from `focus` (`?to=`). */
        to: string | null;
        /** Review signals to show only (`?review=proposals,gaps`) (#287). */
        review: ReviewSignal[];
        colour: GraphColourBy;
    };
};

type ReviewSignal = 'proposals' | 'gaps';

/**
 * The brain as a graph (#254, #270, #273, #275): a page of visible items and the links between
 * them. Clicking a node selects it and the side card previews its content, lists its linked items
 * and opens it; double click opens it straight away; Shift-click a second node traces how the two
 * connect. The legend switches areas on and off, Constellations groups the nodes by area; search
 * highlights every match and centres the best one (selecting it when it is the only one).
 */
export default function BrainGraph({
    hasPerimeter,
    hasSources,
    sourceCreation,
    firstSync,
    nodes,
    edges,
    pagination,
    hasTruncatedNodes,
    hasTruncatedEdges,
    availableAreas,
    collectionQuery,
    focus,
    view,
}: Props) {
    const { t } = useTranslation();
    const areaLabel = useAreaLabel();
    const addSource = useAddSource(sourceCreation, 'graph');
    const [search, setSearch] = useState(collectionQuery.search);
    /** Areas picked in the Area filter; none picked shows every area. */
    const [shownAreas, setShownAreas] = useState(view.areas);
    const [fitRequest, setFitRequest] = useState(0);
    const [selectedId, setSelectedId] = useState<string | null>(
        () => nodes.find((node) => node.stable_key === focus)?.id ?? null,
    );
    const [centreRequest, setCentreRequest] = useState<CentreRequest>(null);
    const [reviewSignals, setReviewSignals] = useState<ReviewSignal[]>(
        () => view.review,
    );
    const [colourBy, setColourBy] = useState<GraphColourBy>(() => view.colour);
    const [grouped, setGrouped] = useState(
        () => view.layout === 'constellations',
    );
    /** A traced path: its two ends and the chain between them (null when not connected). */
    const [trace, setTrace] = useState(() =>
        initialGraphPath(nodes, edges, focus, view.to, view.areas),
    );

    const layout = useBrainLayout(nodes, edges, grouped);
    const placedNodes = useMemo(() => layout ?? [], [layout]);
    const nodesById = useMemo(
        () => new Map(placedNodes.map((node) => [node.id, node])),
        [placedNodes],
    );
    const areas = useMemo(
        () =>
            [
                ...new Set([
                    ...availableAreas,
                    ...nodes.map((node) => node.area),
                ]),
            ].sort(),
        [availableAreas, nodes],
    );
    const hiddenAreas = useMemo(
        () =>
            shownAreas.length === 0
                ? []
                : areas.filter((area) => !shownAreas.includes(area)),
        [areas, shownAreas],
    );
    const countsByArea = useMemo(() => {
        const counts = new Map<string, number>();

        for (const node of nodes) {
            counts.set(node.area, (counts.get(node.area) ?? 0) + 1);
        }

        return counts;
    }, [nodes]);
    const selected = placedNodes.find((node) => node.id === selectedId) ?? null;
    const matchIds =
        search.trim() === ''
            ? null
            : matchingNodeIds(nodes, hiddenAreas, search);

    const neighbours = useMemo(() => {
        if (selectedId === null) {
            return [];
        }

        const ids = new Set<string>();

        for (const edge of edges) {
            if (edge.from === selectedId) {
                ids.add(edge.to);
            } else if (edge.to === selectedId) {
                ids.add(edge.from);
            }
        }

        return placedNodes
            .filter(
                (node) => ids.has(node.id) && !hiddenAreas.includes(node.area),
            )
            .sort((first, second) => second.degree - first.degree);
    }, [edges, placedNodes, selectedId, hiddenAreas]);

    const areaLabels = useMemo(
        () => (grouped ? areas.map(areaLabel) : null),
        [grouped, areas, areaLabel],
    );

    const select = useCallback((id: string | null): void => {
        setSelectedId(id);
        setTrace(null);
    }, []);

    /** Shift-click: trace from the selected node to this one (or just select it). */
    const traceTo = useCallback(
        (id: string): void => {
            if (selectedId === null || selectedId === id) {
                setSelectedId(id);
                setTrace(null);

                return;
            }

            setTrace({
                fromId: selectedId,
                toId: id,
                ids: shortestPath(selectedId, id, edges, (candidate) => {
                    const node = nodesById.get(candidate);

                    return (
                        node !== undefined && !hiddenAreas.includes(node.area)
                    );
                }),
            });
            setFitRequest((request) => request + 1);
        },
        [selectedId, edges, nodesById, hiddenAreas],
    );

    const selectAndCentre = (id: string): void => {
        setSelectedId(id);
        setTrace(null);
        setCentreRequest({ id, nonce: Date.now() });
    };

    const open = useCallback((node: PlacedBrainNode): void => {
        router.visit(explorerShow.url(node.stable_key));
    }, []);

    const findMatches = (value: string, hidden: string[]): void => {
        const matches = matchingNodeIds(nodes, hidden, value);

        if (matches.length === 1) {
            selectAndCentre(matches[0]);
        } else if (matches.length > 1) {
            setSelectedId(null);
            setTrace(null);
            setCentreRequest({ id: matches[0], nonce: Date.now() });
        }
    };

    const searchFor = (value: string): void => {
        setSearch(value);
        findMatches(value, hiddenAreas);
    };

    const showAreas = (shown: string[]): void => {
        const hidden =
            shown.length === 0
                ? []
                : areas.filter((area) => !shown.includes(area));
        setShownAreas(shown);
        setFitRequest((request) => request + 1);
        setTrace(null);

        if (selected !== null && hidden.includes(selected.area)) {
            setSelectedId(null);
        }

        if (search.trim() !== '') {
            findMatches(search, hidden);
        }
    };

    const areaOptions = useMemo<FilterOption[]>(
        () =>
            areas.map((area) => {
                const AreaDot: ComponentType<{ className?: string }> = ({
                    className,
                }) => (
                    <span
                        aria-hidden="true"
                        className={cn(
                            'flex items-center justify-center',
                            className,
                        )}
                    >
                        <span
                            className="size-2.5 rounded-full"
                            style={{
                                backgroundColor: legendColour(area, areas),
                            }}
                        />
                    </span>
                );

                return {
                    value: area,
                    label: areaLabel(area),
                    icon: AreaDot,
                };
            }),
        [areas, areaLabel],
    );
    const visibleAreas = areas.filter(
        (area) => countsByArea.has(area) && !hiddenAreas.includes(area),
    );
    const hasGaps = nodes.some((node) => node.open_gaps > 0);
    const reviewOptions = useMemo<FilterOption[]>(
        () => [
            { value: 'proposals', label: t('brain.graph.reviewProposals') },
            ...(hasGaps
                ? [{ value: 'gaps', label: t('brain.graph.reviewGaps') }]
                : []),
        ],
        [hasGaps, t],
    );
    const hiddenIds = useMemo(
        () =>
            reviewSignals.length === 0
                ? null
                : nodes
                      .filter(
                          (node) =>
                              !(
                                  (reviewSignals.includes('proposals') &&
                                      node.open_proposals > 0) ||
                                  (reviewSignals.includes('gaps') &&
                                      node.open_gaps > 0)
                              ),
                      )
                      .map((node) => node.id),
        [nodes, reviewSignals],
    );
    const showReviewSignals = (values: string[]): void => {
        setReviewSignals(
            values.filter(
                (value): value is ReviewSignal =>
                    value === 'proposals' || value === 'gaps',
            ),
        );
        setFitRequest((request) => request + 1);
        setTrace(null);
    };

    const graphFilters: FilterDefinition[] = [
        {
            key: 'area',
            label: t('brain.graph.areaFilter'),
            type: 'multiSelect',
            options: areaOptions,
        },
        {
            key: 'review',
            label: t('brain.graph.reviewFilter'),
            type: 'multiSelect',
            options: reviewOptions,
        },
    ];

    const applyFilterValues = (next: FilterValues): void => {
        showAreas(Array.isArray(next.area) ? next.area : []);
        showReviewSignals(Array.isArray(next.review) ? next.review : []);
    };

    const viewMenu = (
        <GraphViewMenu
            colourBy={colourBy}
            onColourByChange={setColourBy}
            isGrouped={grouped}
            isDisabled={!hasSources}
            onGroupedChange={setGrouped}
        />
    );

    const selectedKey = selected?.stable_key ?? null;
    const traceToKey =
        trace === null ? null : (nodesById.get(trace.toId)?.stable_key ?? null);
    const { hasCollectionChanged, urlSearch } = useGraphCollectionQuery(
        search,
        shownAreas,
        collectionQuery,
    );

    // View-only changes update the URL without fetching the same graph page again.
    useEffect(() => {
        if (hasCollectionChanged) {
            return;
        }

        const currentQuery = new URLSearchParams(window.location.search);
        const query: Record<string, string> = {};

        const page = currentQuery.get('page');
        if (page !== null) {
            query.page = page;
        }

        if (selectedKey !== null) {
            query.focus = selectedKey;
        }

        if (traceToKey !== null) {
            query.to = traceToKey;
        }

        if (shownAreas.length > 0) {
            query.area = shownAreas.join(',');
        }

        if (grouped) {
            query.layout = 'constellations';
        }

        if (reviewSignals.length > 0) {
            query.review = reviewSignals.join(',');
        }

        if (colourBy === 'freshness') {
            query.colour = 'freshness';
        }

        if (urlSearch !== '') {
            query.search = urlSearch;
        }

        const newSource = currentQuery.get('new');
        if (newSource !== null) {
            query.new = newSource;
        }

        const url = graph.url({ query });

        if (url === `${window.location.pathname}${window.location.search}`) {
            return;
        }

        router.replace({
            url,
            props: (current) => ({
                ...current,
                focus: selectedKey,
                view: {
                    areas: shownAreas,
                    layout: grouped ? 'constellations' : 'free',
                    to: traceToKey,
                    review: reviewSignals,
                    colour: colourBy,
                },
            }),
            preserveState: true,
            preserveScroll: true,
        });
    }, [
        selectedKey,
        traceToKey,
        shownAreas,
        grouped,
        reviewSignals,
        colourBy,
        urlSearch,
        hasCollectionChanged,
    ]);

    const hiddenNodeIds = new Set(hiddenIds);
    const matchingIds = matchIds === null ? null : new Set(matchIds);
    const hasNoMatches = !nodes.some(
        (node) =>
            !hiddenAreas.includes(node.area) &&
            !hiddenNodeIds.has(node.id) &&
            (matchingIds === null || matchingIds.has(node.id)),
    );
    const traceFrom = trace === null ? undefined : nodesById.get(trace.fromId);
    const traceEnd = trace === null ? undefined : nodesById.get(trace.toId);

    return (
        <AppLayout
            breadcrumbs={[{ title: t('brain.nav.graph'), href: graph.url() }]}
            headerActions={addSource.action}
        >
            <Head title={t('brain.nav.graph')} />
            <PageLayout
                className="min-h-0"
                subheader={
                    firstSync ? (
                        <FirstSourceSyncStatus
                            key={firstSync.id}
                            sync={firstSync}
                            contentProps={GRAPH_CONTENT_PROPS}
                        />
                    ) : undefined
                }
                filters={
                    hasPerimeter ? (
                        <FilterBar
                            isDisabled={!hasSources}
                            search={search}
                            onSearchChange={searchFor}
                            searchPlaceholder={t(
                                'brain.graph.searchPlaceholder',
                            )}
                            filters={graphFilters}
                            values={{
                                area: shownAreas,
                                review: reviewSignals,
                            }}
                            onValuesChange={applyFilterValues}
                            viewMenu={viewMenu}
                        />
                    ) : undefined
                }
            >
                {hasTruncatedNodes || hasTruncatedEdges ? (
                    <div className="flex items-center justify-between gap-2">
                        <p
                            role="status"
                            className="text-sm text-muted-foreground"
                        >
                            {t('brain.graph.partialGraph')}
                        </p>
                        <AdjacentPageLinks pagination={pagination} />
                    </div>
                ) : null}
                {!hasPerimeter ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.scope.none')}
                    </p>
                ) : !hasSources ? (
                    <FirstSourceEmptyState action={addSource.action} />
                ) : nodes.length === 0 &&
                  search.trim() === '' &&
                  shownAreas.length === 0 ? (
                    <PageEmptyState
                        icon={Network}
                        title={t('brain.graph.empty')}
                        description={t('brain.graph.emptyDescription')}
                    />
                ) : hasNoMatches ? (
                    <FilterBarNoResults
                        onClearAll={() => {
                            applyFilterValues({});
                            searchFor('');
                        }}
                    />
                ) : layout === null ? (
                    <div
                        className="flex min-h-[28rem] flex-1 items-center justify-center gap-2 rounded-xl border bg-card text-sm text-muted-foreground"
                        role="status"
                    >
                        <Spinner />
                        {t('brain.graph.layingOut')}
                    </div>
                ) : (
                    <div className="relative min-h-0 flex-1">
                        <BrainGraphCanvas
                            nodes={placedNodes}
                            edges={edges}
                            areas={areas}
                            hiddenAreas={hiddenAreas}
                            matchIds={matchIds}
                            hiddenIds={hiddenIds}
                            colourBy={colourBy}
                            pathIds={trace?.ids ?? null}
                            areaLabels={areaLabels}
                            selectedId={selectedId}
                            onSelect={select}
                            onTrace={traceTo}
                            onOpen={open}
                            centreRequest={centreRequest}
                            fitRequest={fitRequest}
                        />
                        <GraphLegend
                            colourBy={colourBy}
                            visibleAreas={visibleAreas}
                            areas={areas}
                            countsByArea={countsByArea}
                            areaLabel={areaLabel}
                            hasReviewItems={nodes.some(
                                (node) =>
                                    node.open_proposals + node.open_gaps > 0,
                            )}
                        />
                        {matchIds !== null &&
                        selected === null &&
                        trace === null ? (
                            <p
                                className="absolute top-3 left-3 rounded-full border bg-card/90 px-3 py-1 text-xs text-muted-foreground shadow-sm backdrop-blur"
                                aria-live="polite"
                            >
                                {t('brain.graph.matches', {
                                    count: matchIds.length,
                                })}
                            </p>
                        ) : null}
                        {traceFrom && traceEnd && trace !== null ? (
                            <GraphPathCard
                                from={traceFrom}
                                to={traceEnd}
                                steps={
                                    trace.ids === null
                                        ? null
                                        : trace.ids.flatMap((id) => {
                                              const node = nodesById.get(id);

                                              return node ? [node] : [];
                                          })
                                }
                                areaColour={(area) => legendColour(area, areas)}
                                isPartial={
                                    hasTruncatedNodes ||
                                    hasTruncatedEdges ||
                                    collectionQuery.search !== '' ||
                                    collectionQuery.areas.length > 0
                                }
                                onFocus={(id) =>
                                    setCentreRequest({ id, nonce: Date.now() })
                                }
                                onClose={() => setTrace(null)}
                            />
                        ) : selected ? (
                            <GraphItemCard
                                item={selected}
                                neighbours={neighbours}
                                focusGraphHref={
                                    (hasTruncatedNodes || hasTruncatedEdges) &&
                                    collectionQuery.focus !==
                                        selected.stable_key
                                        ? graph.url({
                                              query: {
                                                  focus: selected.stable_key,
                                              },
                                          })
                                        : undefined
                                }
                                areaLabel={areaLabel}
                                areaColour={(area) => legendColour(area, areas)}
                                onSelectNeighbour={selectAndCentre}
                                onClose={() => select(null)}
                            />
                        ) : null}
                    </div>
                )}
            </PageLayout>
            {addSource.drawer}
        </AppLayout>
    );
}
