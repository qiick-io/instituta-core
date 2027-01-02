import { Head, router, usePage } from '@inertiajs/react';
import type { TFunction } from 'i18next';
import { Network } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import {
    FirstSourceEmptyState,
    useAddSource,
} from '@/components/brain/add-source';
import type { GraphColourBy } from '@/components/brain/brain-graph-canvas';
import {
    FirstSourceSyncStatus,
    type FirstSourceSync,
} from '@/components/brain/first-source-sync-status';
import { GraphLoadControls } from '@/components/brain/graph-load-controls';
import { GraphScene } from '@/components/brain/graph-scene';
import { GraphViewMenu } from '@/components/brain/graph-view-menu';
import type { SourceCreationOptions } from '@/components/brain/source-form-drawer';
import { PageLayout } from '@/components/layout/page-layout';
import { useAreaLabel } from '@/hooks/use-area-label';
import { useDebouncedSearch } from '@/hooks/use-debounced-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import {
    useProgressiveGraph,
    type GraphBatch,
} from '@/hooks/use-progressive-graph';
import AppLayout from '@/layouts/app-layout';
import type { BrainGraphEdgeInput } from '@/lib/brain-force-layout';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { legendColour } from '@/lib/brain-graph-render';
import { graphStoreKey } from '@/lib/graph-session-store';
import { cn } from '@/lib/utils';
import { graph } from '@/routes';

type ReviewSignal = 'proposals' | 'gaps';

type Props = {
    hasPerimeter: boolean;
    hasSources: boolean;
    sourceCreation: SourceCreationOptions | null;
    firstSync: FirstSourceSync | null;
    batch: GraphBatch;
    isOverview: boolean;
    overviewEdges: BrainGraphEdgeInput[];
    isWholeBrainBatch: boolean;
    areaCounts: Record<string, number>;
    scopeId: string | null;
    revision: string | null;
    collectionQuery: {
        search: string;
        areas: string[];
        focus: string;
        review: ReviewSignal[];
    };
    focus: string | null;
    view: {
        layout: 'free' | 'constellations';
        to: string | null;
        colour: GraphColourBy;
    };
};

const GRAPH_CONTENT_PROPS = [
    'batch',
    'isOverview',
    'overviewEdges',
    'isWholeBrainBatch',
    'areaCounts',
    'areaNames',
    'collectionQuery',
    'focus',
    'view',
    'revision',
];

/** Saves the current graph view in its shareable URL without refetching items. */
function replaceGraphQuery(values: Record<string, string | null>): void {
    const query = new URLSearchParams(window.location.search);
    query.delete('page');

    for (const [key, value] of Object.entries(values)) {
        if (value) {
            query.set(key, value);
        } else {
            query.delete(key);
        }
    }

    const url = graph.url({ query: Object.fromEntries(query) });

    if (url !== window.location.pathname + window.location.search) {
        router.replace({ url, preserveState: true, preserveScroll: true });
    }
}

/** Filter options share area colours with the canvas and reveal gaps only to owners. */
function graphFilterDefinitions(
    areas: string[],
    areaLabel: (area: string) => string,
    canSeeGaps: boolean,
    t: TFunction,
): FilterDefinition[] {
    return [
        {
            key: 'area',
            label: t('brain.graph.areaFilter'),
            type: 'multiSelect',
            options: areas.map((area) => ({
                value: area,
                label: areaLabel(area),
                icon: ({ className }) => (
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
                ),
            })),
        },
        {
            key: 'review',
            label: t('brain.graph.reviewFilter'),
            type: 'multiSelect',
            options: [
                {
                    value: 'proposals',
                    label: t('brain.graph.reviewProposals'),
                },
                ...(canSeeGaps
                    ? [
                          {
                              value: 'gaps',
                              label: t('brain.graph.reviewGaps'),
                          },
                      ]
                    : []),
            ],
        },
    ];
}

/** Opens an area overview or focused graph, with an opt-in stream for the current scope. */
export default function BrainGraph({
    hasPerimeter,
    hasSources,
    sourceCreation,
    firstSync,
    batch,
    areaCounts,
    isOverview,
    overviewEdges,
    isWholeBrainBatch,
    scopeId,
    revision,
    collectionQuery,
    focus,
    view,
}: Props) {
    const { t } = useTranslation();
    const { auth, instituta } = usePage().props;
    const canSeeGaps = instituta.perimeter?.role === 'owner';
    const areaLabel = useAreaLabel();
    const addSource = useAddSource(sourceCreation, 'graph');
    const [isGrouped, setIsGrouped] = useState(
        view.layout === 'constellations',
    );
    const [colourBy, setColourBy] = useState(view.colour);
    const stream = useProgressiveGraph(batch, scopeId, isWholeBrainBatch, {
        key: graphStoreKey(auth.user?.id, instituta.perimeter),
        revision,
        // Focused links and filters keep their own server selection.
        canRestore:
            focus === null &&
            view.to === null &&
            collectionQuery.search === '' &&
            collectionQuery.areas.length === 0 &&
            collectionQuery.review.length === 0,
    });
    const areas = useMemo(() => Object.keys(areaCounts), [areaCounts]);
    const totalCount = Object.values(areaCounts).reduce(
        (total, count) => total + count,
        0,
    );
    const shownAreas = stream.hasStarted ? [] : collectionQuery.areas;
    const review = stream.hasStarted ? [] : collectionQuery.review;
    const committedSearch = stream.hasStarted ? '' : collectionQuery.search;
    const visit = useFilterBarVisit({ only: GRAPH_CONTENT_PROPS });
    const { search, setSearch } = useDebouncedSearch(
        (value, signal) => {
            if (value !== committedSearch) {
                visit(
                    { search: value.slice(0, 200), focus: null, to: null },
                    signal,
                );
            }
        },
        { initialSearch: committedSearch },
    );
    const showsOverview = isOverview && stream.batch.nodes.length === 0;
    const hiddenIds = useMemo(
        () =>
            review.length === 0
                ? null
                : stream.batch.nodes
                      .filter(
                          (node) =>
                              !(
                                  (review.includes('proposals') &&
                                      node.open_proposals > 0) ||
                                  (review.includes('gaps') &&
                                      node.open_gaps > 0)
                              ),
                      )
                      .map((node) => node.id),
        [stream.batch.nodes, review],
    );
    const shownCount = stream.batch.nodes.length - (hiddenIds?.length ?? 0);
    const filters = useMemo(
        () => graphFilterDefinitions(areas, areaLabel, canSeeGaps, t),
        [areas, areaLabel, canSeeGaps, t],
    );

    function applyFilters(values: FilterValues): void {
        visit({
            area: Array.isArray(values.area) ? values.area.join(',') : null,
            review: Array.isArray(values.review)
                ? values.review.join(',')
                : null,
            focus: null,
            to: null,
        });
    }

    function start(): void {
        if (!stream.hasStarted) {
            replaceGraphQuery({ area: null, search: null, review: null });
            setSearch('');
        }

        void stream.start();
    }

    const hasNoMatches =
        !showsOverview && shownCount === 0 && !stream.isLoading;
    const hasGraph = hasPerimeter && hasSources && totalCount > 0;
    const hasFinished =
        stream.hasFinished ||
        (!showsOverview && shownCount >= totalCount && !stream.hasStarted);
    const graphActions =
        hasGraph && !hasFinished ? (
            <GraphLoadControls
                totalCount={totalCount}
                loadedCount={stream.loadedCount}
                isLoading={stream.isLoading}
                hasStarted={stream.hasStarted}
                onStart={start}
                onStop={stream.stop}
            />
        ) : null;

    return (
        <AppLayout
            breadcrumbs={[{ title: t('brain.nav.graph'), href: graph.url() }]}
            headerActions={
                graphActions ? (
                    <>
                        {graphActions}
                        {addSource.action}
                    </>
                ) : (
                    addSource.action
                )
            }
        >
            <Head title={t('brain.nav.graph')} />
            <PageLayout
                className="min-h-0"
                description={
                    hasGraph ? (
                        <span role={stream.isLoading ? undefined : 'status'}>
                            {showsOverview
                                ? t('brain.graph.overviewCount', {
                                      count: totalCount,
                                  })
                                : t('brain.graph.shownCount', {
                                      shown: shownCount,
                                      total: totalCount,
                                  })}
                            {stream.batch.hasTruncatedEdges
                                ? ` ${t('brain.graph.partialLinks')}`
                                : null}
                        </span>
                    ) : undefined
                }
                subheader={
                    firstSync || stream.hasFailed || stream.isOutdated ? (
                        <>
                            {firstSync ? (
                                <FirstSourceSyncStatus
                                    key={firstSync.id}
                                    sync={firstSync}
                                    contentProps={GRAPH_CONTENT_PROPS}
                                />
                            ) : null}
                            {stream.isOutdated ? (
                                <p
                                    role="status"
                                    className="text-sm text-muted-foreground"
                                >
                                    {t('brain.graph.brainUpdated')}
                                </p>
                            ) : null}
                            {stream.hasFailed ? (
                                <p
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {t('brain.graph.loadFailed')}
                                </p>
                            ) : null}
                        </>
                    ) : undefined
                }
                filters={
                    hasPerimeter ? (
                        <FilterBar
                            isDisabled={!hasSources}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.graph.searchPlaceholder',
                            )}
                            filters={filters}
                            values={{ area: shownAreas, review }}
                            onValuesChange={applyFilters}
                            viewMenu={
                                <GraphViewMenu
                                    colourBy={colourBy}
                                    onColourByChange={(value) => {
                                        setColourBy(value);
                                        replaceGraphQuery({
                                            colour:
                                                value === 'freshness'
                                                    ? value
                                                    : null,
                                        });
                                    }}
                                    isGrouped={isGrouped}
                                    isDisabled={!hasSources}
                                    onGroupedChange={(value) => {
                                        setIsGrouped(value);
                                        replaceGraphQuery({
                                            layout: value
                                                ? 'constellations'
                                                : null,
                                        });
                                    }}
                                />
                            }
                        />
                    ) : undefined
                }
            >
                {!hasPerimeter ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.scope.none')}
                    </p>
                ) : !hasSources ? (
                    <FirstSourceEmptyState action={addSource.action} />
                ) : totalCount === 0 ? (
                    <PageEmptyState
                        icon={Network}
                        title={t('brain.graph.empty')}
                        description={t('brain.graph.emptyDescription')}
                    />
                ) : hasNoMatches ? (
                    <FilterBarNoResults
                        onClearAll={() => {
                            setSearch('');
                            visit({
                                area: null,
                                search: null,
                                review: null,
                                focus: null,
                                to: null,
                            });
                        }}
                    />
                ) : (
                    <GraphScene
                        key={JSON.stringify([
                            scopeId,
                            collectionQuery.areas,
                            collectionQuery.search,
                            collectionQuery.review,
                        ])}
                        batch={stream.batch}
                        overviewEdges={overviewEdges}
                        areas={areas}
                        areaCounts={areaCounts}
                        hiddenIds={hiddenIds}
                        search={committedSearch}
                        focus={focus}
                        to={view.to}
                        colourBy={colourBy}
                        isGrouped={isGrouped}
                        isOverview={showsOverview}
                        isProgressive={stream.hasStarted}
                        isStreaming={stream.isLoading}
                        isPartial={
                            shownCount < totalCount ||
                            stream.batch.hasTruncatedEdges
                        }
                        onExpandArea={(area) =>
                            visit({
                                area,
                                focus: null,
                                to: null,
                                review: null,
                                search: null,
                            })
                        }
                        onExpandNode={(key) =>
                            visit({
                                focus: key,
                                to: null,
                                area: null,
                                review: null,
                                search: null,
                            })
                        }
                        onUpdatePath={(key, to) =>
                            replaceGraphQuery({ focus: key, to })
                        }
                    />
                )}
            </PageLayout>
            {addSource.drawer}
        </AppLayout>
    );
}
