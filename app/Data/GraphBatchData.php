<?php

declare(strict_types=1);

namespace App\Data;

/**
 * The bounded item and link payload shared by the graph view and its background reads.
 *
 * @phpstan-type GraphNode array{id: string, title: string, stable_key: string, area: string, status: string, degree: int, open_proposals: int, open_gaps: int, changed_at: string|null}
 * @phpstan-type GraphEdge array{from: string, to: string}
 */
final readonly class GraphBatchData
{
    /**
     * @param  list<GraphNode>  $nodes
     * @param  list<GraphEdge>  $edges
     */
    public function __construct(
        public array $nodes = [],
        public array $edges = [],
        public ?string $nextCursor = null,
        public bool $hasTruncatedEdges = false,
    ) {}
}
