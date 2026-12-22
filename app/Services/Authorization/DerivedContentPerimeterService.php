<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Models\EvidenceDependency;
use App\Models\Item;
use App\Models\ItemRevision;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Text drafted from cited items keeps their audience (#753): a perimeter reads a derived item or
 * its proposal only when it reads every source, directly or through other derived items.
 */
final readonly class DerivedContentPerimeterService
{
    private const int LOOKUP_CHUNK = 500;

    public function existsIn(string $organisationId): bool
    {
        return EvidenceDependency::query()->useWritePdo()->where('organisation_id', $organisationId)->exists();
    }

    /**
     * shortcut: evaluates every dependency of the organisation once per request and lists the hidden
     * IDs in SQL, move it into the perimeter views when an organisation has many thousands.
     *
     * @param  Closure(Model, list<string>): list<string>  $readable  The IDs of this model the perimeter reads, before this rule.
     * @return array{items: list<string>, proposals: list<string>}
     */
    public function hidden(PerimeterData $perimeter, string $organisationId, Closure $readable): array
    {
        $dependencies = EvidenceDependency::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->toBase()->get(['proposal_id', 'cited_item_id', 'derived_item_id']);
        $unreadable = array_fill_keys($this->unreadable($perimeter, array_values(array_unique(array_map(strval(...), $dependencies->pluck('cited_item_id')->all()))), $readable), true);
        $hidden = ['items' => [], 'proposals' => []];

        // An item can cite text that was itself derived, so repeat until nothing new is hidden.
        do {
            $known = count($hidden['items']);
            foreach ($dependencies as $dependency) {
                if (! isset($unreadable[$dependency->cited_item_id])) {
                    continue;
                }

                if ($dependency->derived_item_id !== null) {
                    $hidden['items'][$dependency->derived_item_id] = true;
                    $unreadable[$dependency->derived_item_id] = true;
                }
                if ($dependency->proposal_id !== null) {
                    $hidden['proposals'][$dependency->proposal_id] = true;
                }
            }
        } while (count($hidden['items']) > $known);

        return ['items' => array_map(strval(...), array_keys($hidden['items'])), 'proposals' => array_map(strval(...), array_keys($hidden['proposals']))];
    }

    /**
     * A deleted source is judged by its last revision. When erasure left none, only an owner without
     * area or folder limits still reads the derived text, to correct or remove it.
     *
     * @param  list<string>  $citedIds
     * @param  Closure(Model, list<string>): list<string>  $readable
     * @return list<string>
     */
    private function unreadable(PerimeterData $perimeter, array $citedIds, Closure $readable): array
    {
        $unreadable = [];
        $isUnlimitedOwner = $perimeter->role === RoleEnum::Owner && $perimeter->areas === [] && $perimeter->pathPrefixes === [];

        foreach (array_chunk($citedIds, self::LOOKUP_CHUNK) as $chunk) {
            $live = array_map(strval(...), Item::query()->useWritePdo()->whereKey($chunk)->pluck('id')->all());
            $unreadable = [...$unreadable, ...array_diff($live, $live === [] ? [] : $readable(new Item, array_values($live)))];
            $deleted = array_values(array_diff($chunk, $live));
            if ($deleted === []) {
                continue;
            }

            $lastRevisions = [];
            foreach (ItemRevision::query()->useWritePdo()->whereIn('item_id', $deleted)->whereNull('withdrawn_at')
                ->orderBy('binding_generation')->orderBy('revision_generation')->orderBy('id')->get(['id', 'item_id']) as $revision) {
                $lastRevisions[$revision->item_id] = $revision->id;
            }
            $readableRevisions = $lastRevisions === [] ? [] : $readable(new ItemRevision, array_values($lastRevisions));

            foreach ($deleted as $itemId) {
                $revisionId = $lastRevisions[$itemId] ?? null;
                if ($revisionId === null ? ! $isUnlimitedOwner : ! in_array($revisionId, $readableRevisions, true)) {
                    $unreadable[] = $itemId;
                }
            }
        }

        return array_values($unreadable);
    }
}
