<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\EvidenceDependency;
use App\Models\Item;
use App\Models\ItemRevision;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * Text drafted from cited items keeps their audience (#753): a perimeter reads a derived item or
 * its proposal only when it reads every source, directly or through other derived items.
 *
 * @phpstan-type Edge array{cited: string, derived: string|null, proposal: string|null}
 */
final readonly class DerivedContentPerimeterService
{
    private const int LOOKUP_CHUNK = 1000;

    /** Deeper chains are rare: past this depth one linear read replaces a query per level. */
    private const int MAX_INDEXED_LEVELS = 20;

    public function existsIn(string $organisationId): bool
    {
        return EvidenceDependency::query()->useWritePdo()->where('organisation_id', $organisationId)->exists();
    }

    /**
     * Everything the perimeter must not read in the organisation, for queries without known
     * candidates. Starts from the sources it cannot read, so only their descendants are visited.
     *
     * @param  Closure(Model, list<string>): list<string>  $readable  The IDs of this model the perimeter reads, before this rule.
     * @return array{items: list<string>, proposals: list<string>}
     */
    public function hidden(PerimeterData $perimeter, string $organisationId, Closure $readable): array
    {
        $citedIds = $this->strings($this->edges($organisationId)->distinct()->pluck('cited_item_id')->all());
        $edges = $this->walk($organisationId, $this->unreadable($perimeter, $citedIds, $readable), 'cited');

        return ['items' => $this->ids($edges, 'derived'), 'proposals' => $this->ids($edges, 'proposal')];
    }

    /**
     * The hidden ones among known items. Visits only these items and their ancestors.
     *
     * @param  list<string>  $itemIds
     * @param  Closure(Model, list<string>): list<string>  $readable
     * @return list<string>
     */
    public function hiddenItems(PerimeterData $perimeter, string $organisationId, array $itemIds, Closure $readable): array
    {
        return array_values(array_intersect($itemIds, $this->blocked($perimeter, $this->walk($organisationId, $itemIds, 'derived'), $readable)));
    }

    /** @param Closure(Model, list<string>): list<string> $readable */
    public function isProposalHidden(PerimeterData $perimeter, string $organisationId, string $proposalId, Closure $readable): bool
    {
        $own = $this->read($this->edges($organisationId)->where('proposal_id', $proposalId));
        $targetIds = Item::query()->useWritePdo()->join('proposals', static fn (JoinClause $join): JoinClause => $join
            ->on('proposals.source_id', '=', 'items.source_id')->on('proposals.path', '=', 'items.path'))
            ->where('proposals.id', $proposalId)->pluck('items.id')->all();
        $itemIds = array_values(array_unique([...$this->ids($own, 'cited'), ...$this->strings($targetIds)]));

        return array_intersect($itemIds, $this->blocked($perimeter, [...$own, ...$this->walk($organisationId, $itemIds, 'derived')], $readable)) !== [];
    }

    /**
     * The unreadable sources among these edges and every item derived from them.
     *
     * @param  list<Edge>  $edges
     * @param  Closure(Model, list<string>): list<string>  $readable
     * @return list<string>
     */
    private function blocked(PerimeterData $perimeter, array $edges, Closure $readable): array
    {
        $derivedBy = [];
        foreach ($edges as $edge) {
            if ($edge['derived'] !== null) {
                $derivedBy[$edge['cited']][] = $edge['derived'];
            }
        }

        $pending = $this->unreadable($perimeter, $this->ids($edges, 'cited'), $readable);
        $blocked = array_fill_keys($pending, true);
        while ($pending !== []) {
            foreach ($derivedBy[array_pop($pending)] ?? [] as $derivedId) {
                if (! isset($blocked[$derivedId])) {
                    $blocked[$derivedId] = true;
                    $pending[] = $derivedId;
                }
            }
        }

        return array_map(strval(...), array_keys($blocked));
    }

    /**
     * Follows the indexed edges level by level. Each item is visited once, so a cycle ends.
     *
     * @param  list<string>  $itemIds
     * @param  'cited'|'derived'  $from  `cited` walks to the text derived from an item, `derived` to its sources.
     * @return list<Edge>
     */
    private function walk(string $organisationId, array $itemIds, string $from): array
    {
        $to = $from === 'cited' ? 'derived' : 'cited';
        $visited = array_fill_keys($itemIds, true);
        $frontier = $itemIds;
        $edges = [];
        $all = null;

        for ($level = 0; $frontier !== []; $level++) {
            if ($level === self::MAX_INDEXED_LEVELS) {
                $all = [];
                foreach ($this->read($this->edges($organisationId)) as $edge) {
                    $all[$edge[$from] ?? ''][] = $edge;
                }
            }

            $found = [];
            if ($all === null) {
                foreach (array_chunk($frontier, self::LOOKUP_CHUNK) as $chunk) {
                    $found = [...$found, ...$this->read($this->edges($organisationId)->whereIn($from.'_item_id', $chunk))];
                }
            } else {
                foreach ($frontier as $itemId) {
                    foreach ($all[$itemId] ?? [] as $edge) {
                        $found[] = $edge;
                    }
                }
            }

            $frontier = [];
            foreach ($found as $edge) {
                $edges[] = $edge;
                $next = $edge[$to];
                if ($next !== null && ! isset($visited[$next])) {
                    $visited[$next] = true;
                    $frontier[] = $next;
                }
            }
        }

        return $edges;
    }

    /** @return Builder<EvidenceDependency> */
    private function edges(string $organisationId): Builder
    {
        return EvidenceDependency::query()->useWritePdo()->where('organisation_id', $organisationId);
    }

    /**
     * @param  Builder<EvidenceDependency>  $edges
     * @return list<Edge>
     */
    private function read(Builder $edges): array
    {
        // Plain rows: hydrating thousands of models would dominate the check.
        return array_values($edges->toBase()->get(['cited_item_id', 'derived_item_id', 'proposal_id'])->map(static fn (object $row): array => [
            'cited' => is_string($row->cited_item_id) ? $row->cited_item_id : '',
            'derived' => is_string($row->derived_item_id) ? $row->derived_item_id : null,
            'proposal' => is_string($row->proposal_id) ? $row->proposal_id : null,
        ])->all());
    }

    /**
     * @param  list<Edge>  $edges
     * @param  'cited'|'derived'|'proposal'  $end
     * @return list<string>
     */
    private function ids(array $edges, string $end): array
    {
        return array_values(array_unique($this->strings(array_column($edges, $end))));
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }

    /**
     * A deleted source is judged by its last revision. When erasure left none, only a signed-in owner
     * without any limit still reads the derived text, to correct or remove it. A key never does.
     *
     * @param  list<string>  $citedIds
     * @param  Closure(Model, list<string>): list<string>  $readable
     * @return list<string>
     */
    private function unreadable(PerimeterData $perimeter, array $citedIds, Closure $readable): array
    {
        $canRecover = $perimeter->canReadPersonalData() && $perimeter->role === RoleEnum::Owner
            && $perimeter->maxVisibility === VisibilityEnum::Restricted && $perimeter->areas === [] && $perimeter->pathPrefixes === [];

        // Live items first, by key: the perimeter then never looks for sources that no longer exist.
        $live = [];
        foreach (array_chunk($citedIds, self::LOOKUP_CHUNK) as $chunk) {
            $live = [...$live, ...$this->strings(Item::query()->useWritePdo()->whereKey($chunk)->pluck('id')->all())];
        }
        $unreadable = $live === [] ? [] : array_diff($live, $readable(new Item, $live));
        $deleted = array_values(array_diff($citedIds, $live));

        return [...array_values($unreadable), ...($deleted === [] ? [] : $this->unreadableDeleted($deleted, $canRecover, $readable))];
    }

    /**
     * @param  non-empty-list<string>  $deletedIds
     * @param  Closure(Model, list<string>): list<string>  $readable
     * @return list<string>
     */
    private function unreadableDeleted(array $deletedIds, bool $canRecover, Closure $readable): array
    {
        $lastRevisions = [];
        foreach (array_chunk($deletedIds, self::LOOKUP_CHUNK) as $chunk) {
            foreach (ItemRevision::query()->useWritePdo()->whereIn('item_id', $chunk)->whereNull('withdrawn_at')
                ->orderBy('binding_generation')->orderBy('revision_generation')->orderBy('id')->get(['id', 'item_id']) as $revision) {
                $lastRevisions[$revision->item_id] = $revision->id;
            }
        }
        $readableRevisions = $lastRevisions === [] ? [] : array_fill_keys($readable(new ItemRevision, array_values($lastRevisions)), true);

        return array_values(array_filter($deletedIds, static fn (string $itemId): bool => isset($lastRevisions[$itemId])
            ? ! isset($readableRevisions[$lastRevisions[$itemId]])
            : ! $canRecover));
    }
}
