<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Data\PerimeterData;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewBlockEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tells a person before they try whether they may decide an open proposal (#784). The decision
 * itself runs every check again under its locks.
 */
final readonly class ReviewEligibilityService
{
    public function __construct(
        private BrainPerimeterQueryService $perimeters,
        private ProposalQueryService $proposals,
        private NativePublishingPolicyService $policy,
        private ProposerKeyService $proposers,
    ) {}

    /**
     * Call it as the person. Null means that they may decide the entry.
     *
     * @param  Collection<int, Proposal>  $entries  Open review entries.
     * @return array<string, ReviewBlockEnum|null>
     */
    public function blocks(PerimeterData $perimeter, User $person, Collection $entries): array
    {
        $ids = array_values($entries->map(static fn (Proposal $entry): string => $entry->id)->all());
        if ($ids === []) {
            return [];
        }

        (new ModelCollection($entries->all()))->loadMissing(['source', 'apiKey', 'proposedByPrincipal']);
        $decidable = $this->proposals->forDecision($perimeter, $ids)->pluck('id')->all();
        $documents = Proposal::query()->useWritePdo()->whereKey($ids)
            ->orWhereIn('batch_id', array_values($entries->pluck('batch_id')->filter()->all()))->get(['id', 'batch_id', 'action']);
        $documentIds = array_values($documents->map(static fn (Proposal $document): string => $document->id)->all());
        $reviewable = $this->allowed($perimeter, $documentIds, BrainResourceRegistryService::REVIEW);
        $deletable = $this->allowed($perimeter, $documentIds, BrainResourceRegistryService::DELETE);
        $openBatches = DB::table('proposal_batches')->useWritePdo()->whereIn('id', $entries->pluck('batch_id')->filter()->all())
            ->where('status', ProposalStatusEnum::Open->value)->where('expires_at', '>', now())->pluck('id')->all();
        // Only the author of a change can be stopped by four-eyes, so the rule is read for nobody else.
        $fourEyes = $entries->filter(static fn (Proposal $entry): bool => in_array(self::authorId($entry), [null, $person->id], true))
            ->pluck('source')->filter()->unique('id')->mapWithKeys(fn (Source $source): array => [$source->id => $this->policy->rule($source)['fourEyes']]);
        $refusals = $this->proposers->refusals($entries->filter(static fn (Proposal $entry): bool => $entry->source?->provider === SourceProviderEnum::Native));

        $blocks = [];
        foreach ($entries as $entry) {
            $isNative = $entry->source?->provider === SourceProviderEnum::Native;
            $own = $documents->filter(static fn (Proposal $document): bool => $document->id === $entry->id || ($entry->batch_id !== null && $document->batch_id === $entry->batch_id));
            $isAllowed = in_array($entry->id, $decidable, true) && (! $isNative || $own->every(
                static fn (Proposal $document): bool => in_array($document->id, $reviewable, true)
                    && ($document->action !== ProposalActionEnum::Delete || in_array($document->id, $deletable, true)),
            ));
            $authorId = self::authorId($entry);

            $blocks[$entry->id] = match (true) {
                ! $isAllowed => ReviewBlockEnum::Permission,
                // Instituta adds no second reviewer to a repository change: its pull request is the review.
                $isNative && $fourEyes->get($entry->source_id) === true && ($authorId === null || $authorId === $person->id) => ReviewBlockEnum::FourEyes,
                isset($refusals[$entry->id]) => $refusals[$entry->id]['block'],
                $entry->batch_id !== null && ! in_array($entry->batch_id, $openBatches, true) => ReviewBlockEnum::Expired,
                default => null,
            };
        }

        return $blocks;
    }

    private static function authorId(Proposal $entry): ?int
    {
        return $entry->api_key_id === null ? $entry->proposedByPrincipal?->user_id : $entry->apiKey?->created_by;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function allowed(PerimeterData $perimeter, array $ids, string $action): array
    {
        return array_values($this->perimeters->restrict(Proposal::query(), $perimeter, $action, recordIds: $ids)->pluck('id')->all());
    }
}
