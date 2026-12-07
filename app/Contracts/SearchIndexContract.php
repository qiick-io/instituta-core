<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Brain\Data\PerimeterData;
use Illuminate\Database\Query\Builder;

/**
 * Full-text search behind the public contract. Perimeter is applied by the caller
 * (a query selecting eligible item IDs); drivers only rank and snippet within that set.
 */
interface SearchIndexContract
{
    /**
     * @return list<array{
     *     id: string,
     *     title: string,
     *     summary: string,
     *     status: string,
     *     superseded_by: string|null,
     *     anchor: string|null,
     *     heading: string|null,
     *     snippet: string,
     *     score: float,
     *     citation: array{source: string, path: string, section: string|null, commit: string|null}
     * }>
     */
    public function search(
        PerimeterData $perimeter,
        string $query,
        Builder $allowedItems,
        ?string $area = null,
        int $limit = 20,
    ): array;
}
