<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Proposal;

/** Describes how already visible native revisions were published, without identifying their authors. */
final class NativePublicationProvenanceService
{
    /**
     * @param  list<string>  $revisionIds  Revision IDs already checked against a read perimeter.
     * @return array<string, 'agent_unreviewed'|'direct'|'reviewed'>
     */
    public function forRevisions(string $organisationId, array $revisionIds): array
    {
        if ($revisionIds === []) {
            return [];
        }

        $entries = [];
        $proposals = Proposal::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->whereIn('item_revision_id', $revisionIds)->whereIn('publication_method', ['direct', 'reviewed'])
            ->get(['item_revision_id', 'publication_method', 'client_kind']);
        foreach ($proposals as $proposal) {
            if ($proposal->item_revision_id === null) {
                continue;
            }

            $entries[$proposal->item_revision_id] = match (true) {
                $proposal->getRawOriginal('publication_method') === 'reviewed' => 'reviewed',
                in_array($proposal->getRawOriginal('client_kind'), ['api_key', 'oauth'], true) => 'agent_unreviewed',
                default => 'direct',
            };
        }

        return $entries;
    }
}
