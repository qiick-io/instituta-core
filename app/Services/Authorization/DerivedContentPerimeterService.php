<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\EvidenceDependency;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Proposal;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * Text drafted from cited items keeps their audience (#753): a perimeter reads a derived item or
 * its proposal only when it reads every source. A draft stores the sources of its sources too, so
 * no read follows a chain, and every check looks at a bounded number of dependencies.
 *
 * @phpstan-type Edge array{id: string, cited: string, derived: string|null, proposal: string|null}
 */
final readonly class DerivedContentPerimeterService
{
    /** What one check evaluates. Anything beyond it is hidden, never assumed readable. */
    public const int MAX_EVALUATED_DEPENDENCIES = 5000;

    private const int CANDIDATE_CHUNK = 100;

    private const int PROPOSAL_CHUNK = 25;

    private const int LOOKUP_CHUNK = 1000;

    public function existsIn(string $organisationId): bool
    {
        return $this->edges($organisationId)->exists();
    }

    /**
     * What a query without known candidates must not return. Only the newest dependencies are
     * evaluated: text with a dependency older than `before` is left out of lists and stays readable
     * by its exact name.
     *
     * @param  Closure(Model, list<string>): list<string>  $readable  The IDs of this model the perimeter reads, before this rule.
     * @return array{items: list<string>, proposals: list<string>, before: string|null}
     */
    public function hidden(PerimeterData $perimeter, string $organisationId, Closure $readable): array
    {
        $edges = $this->read($this->edges($organisationId)->orderByDesc('id'));
        $before = null;
        if (count($edges) > self::MAX_EVALUATED_DEPENDENCIES) {
            array_pop($edges);
            $before = $edges[count($edges) - 1]['id'];
        }

        $unreadable = array_fill_keys($this->unreadable($perimeter, $this->ids($edges, 'cited'), $readable), true);
        $blocked = array_values(array_filter($edges, static fn (array $edge): bool => isset($unreadable[$edge['cited']])));

        return ['items' => $this->ids($blocked, 'derived'), 'proposals' => $this->ids($blocked, 'proposal'), 'before' => $before];
    }

    /**
     * The hidden ones among known items.
     *
     * @param  list<string>  $itemIds
     * @param  Closure(Model, list<string>): list<string>  $readable
     * @return list<string>
     */
    public function hiddenItems(PerimeterData $perimeter, string $organisationId, array $itemIds, Closure $readable): array
    {
        $hidden = [];
        foreach (array_chunk($itemIds, self::CANDIDATE_CHUNK) as $chunk) {
            $edges = $this->read($this->edges($organisationId)->whereIn('derived_item_id', $chunk));
            if (count($edges) > self::MAX_EVALUATED_DEPENDENCIES) {
                $hidden = [...$hidden, ...$chunk];

                continue;
            }

            $unreadable = array_fill_keys($this->unreadable($perimeter, $this->ids($edges, 'cited'), $readable), true);
            $hidden = [...$hidden, ...$this->ids(array_values(array_filter($edges, static fn (array $edge): bool => isset($unreadable[$edge['cited']]))), 'derived')];
        }

        return $hidden;
    }

    /**
     * The hidden ones among known proposals: `evidence` cite something unreadable, and `targets` are
     * about an item that is hidden itself.
     *
     * @param  list<string>  $proposalIds
     * @param  Closure(Model, list<string>): list<string>  $readable
     * @return array{evidence: list<string>, targets: list<string>}
     */
    public function hiddenProposals(PerimeterData $perimeter, string $organisationId, array $proposalIds, Closure $readable): array
    {
        $hidden = ['evidence' => [], 'targets' => []];
        foreach (array_chunk($proposalIds, self::PROPOSAL_CHUNK) as $chunk) {
            $edges = $this->read($this->edges($organisationId)->whereIn('proposal_id', $chunk));
            $unreadable = array_fill_keys($this->unreadable($perimeter, $this->ids($edges, 'cited'), $readable), true);
            $hidden['evidence'] = [...$hidden['evidence'], ...(count($edges) > self::MAX_EVALUATED_DEPENDENCIES ? $chunk
                : $this->ids(array_values(array_filter($edges, static fn (array $edge): bool => isset($unreadable[$edge['cited']]))), 'proposal'))];

            $targets = Proposal::query()->useWritePdo()->join('items', static fn (JoinClause $join): JoinClause => $join
                ->on('proposals.source_id', '=', 'items.source_id')->on('proposals.path', '=', 'items.path'))
                ->whereIn('proposals.id', $chunk)->pluck('items.id', 'proposals.id')->all();
            $hiddenItems = array_fill_keys($this->hiddenItems($perimeter, $organisationId, array_values(array_unique($this->strings($targets))), $readable), true);
            $hidden['targets'] = [...$hidden['targets'], ...array_map(strval(...), array_keys(array_filter($targets, static fn (mixed $itemId): bool => is_string($itemId) && isset($hiddenItems[$itemId]))))];
        }

        return $hidden;
    }

    private function isUnlimitedOwner(PerimeterData $perimeter): bool
    {
        return $perimeter->canReadPersonalData() && $perimeter->role === RoleEnum::Owner
            && $perimeter->maxVisibility === VisibilityEnum::Restricted && $perimeter->areas === [] && $perimeter->pathPrefixes === [];
    }

    /** @return Builder<EvidenceDependency> */
    private function edges(string $organisationId): Builder
    {
        return EvidenceDependency::query()->useWritePdo()->where('organisation_id', $organisationId);
    }

    /**
     * One row more than the limit tells the caller that the answer is incomplete.
     *
     * @param  Builder<EvidenceDependency>  $edges
     * @return list<Edge>
     */
    private function read(Builder $edges): array
    {
        // Plain rows: hydrating thousands of models would dominate the check.
        return array_values($edges->limit(self::MAX_EVALUATED_DEPENDENCIES + 1)->toBase()
            ->get(['id', 'cited_item_id', 'derived_item_id', 'proposal_id'])->map(static fn (object $row): array => [
                'id' => is_string($row->id) ? $row->id : '',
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
        // Live items first, by key: the perimeter then never looks for sources that no longer exist.
        $live = [];
        foreach (array_chunk($citedIds, self::LOOKUP_CHUNK) as $chunk) {
            $live = [...$live, ...$this->strings(Item::query()->useWritePdo()->whereKey($chunk)->pluck('id')->all())];
        }
        $unreadable = $live === [] ? [] : array_diff($live, $readable(new Item, $live));
        $deleted = array_values(array_diff($citedIds, $live));

        return [...array_values($unreadable), ...($deleted === [] ? [] : $this->unreadableDeleted($deleted, $this->isUnlimitedOwner($perimeter), $readable))];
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
            // Only the last revision leaves the database, however long the history is.
            $ranked = ItemRevision::query()->useWritePdo()->whereIn('item_id', $chunk)->whereNull('withdrawn_at')->select(['id', 'item_id'])
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY item_id ORDER BY binding_generation DESC, revision_generation DESC, id DESC) AS age_rank');
            foreach (ItemRevision::query()->fromSub($ranked, 'item_revisions')->useWritePdo()->where('age_rank', 1)->get(['id', 'item_id']) as $revision) {
                $lastRevisions[$revision->item_id] = $revision->id;
            }
        }
        $readableRevisions = $lastRevisions === [] ? [] : array_fill_keys($readable(new ItemRevision, array_values($lastRevisions)), true);

        return array_values(array_filter($deletedIds, static fn (string $itemId): bool => isset($lastRevisions[$itemId])
            ? ! isset($readableRevisions[$lastRevisions[$itemId]])
            : ! $canRecover));
    }
}
