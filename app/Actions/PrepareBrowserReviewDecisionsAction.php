<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Data\PerimeterData;
use App\Data\ReviewDecisionData;
use App\Enums\ReviewBlockEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Exceptions\ContractException;
use App\Models\Organisation;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\PerimeterScopeColumnsService;
use App\Services\ReviewDecisionSetService;
use Illuminate\Support\Facades\DB;

/**
 * Turns the rows a person selected under Review into the decision set an agent would prepare (#841).
 * What cannot be in the list is left out with its reason and never holds up the other rows. It decides
 * nothing: the person reads every change on the confirmation page and confirms once.
 */
final readonly class PrepareBrowserReviewDecisionsAction
{
    public function __construct(
        private ReviewDecisionSetService $sets,
        private PerimeterScopeColumnsService $scopeColumns,
        private StoreReviewDecisionSetAction $store,
    ) {}

    /**
     * @param  non-empty-list<ReviewDecisionData>  $decisions
     * @return array{set: ReviewDecisionSet|null, left_out: array<string, string>} No set when nothing can be in it. The reasons are by proposal or gap ID.
     *
     * @throws ContractException
     */
    public function execute(PerimeterData $perimeter, User $person, array $decisions): array
    {
        $organisationId = $this->scopeColumns->columnsFor($perimeter)[0];

        return DB::transaction(function () use ($perimeter, $person, $decisions, $organisationId): array {
            Organisation::query()->lockForUpdate()->findOrFail($organisationId);
            if ($decisions[0]->gapId !== null) {
                $gapIds = array_values(array_filter(array_column($decisions, 'gapId')));
                $digests = $this->sets->openGaps($perimeter, $gapIds)->map(ReviewDecisionSetService::gapDigest(...))->all();
                $leftOut = array_fill_keys(array_diff($gapIds, array_keys($digests)), ReviewBlockEnum::Changed->value);
            } else {
                $proposalIds = array_values(array_filter(array_column($decisions, 'proposalId')));
                $candidates = $this->sets->candidates($perimeter, $person, $proposalIds);
                $digests = array_column($candidates, 'digest', 'id');
                $missing = $this->sets->missingReasons($perimeter, array_values(array_diff($proposalIds, array_keys($candidates))));
                // The rules between entries apply to the ones that can be in the list at all.
                $refused = array_column(ReviewDecisionSetService::refusals($this->without($decisions, $missing), $candidates), 'reason', 'proposal_id');
                $leftOut = [...$missing, ...$refused];
            }

            $decisions = $this->without($decisions, $leftOut);
            if ($decisions === []) {
                return ['set' => null, 'left_out' => $leftOut];
            }

            // Selecting again replaces the list this person left unconfirmed, so going back never uses up the limit.
            ReviewDecisionSet::query()->where('organisation_id', $organisationId)->where('user_id', $person->id)
                ->where('is_prepared_in_browser', true)->where('state', ReviewDecisionSetStateEnum::Waiting)->delete();
            ReviewDecisionSetService::assertBelowLimit((string) $organisationId, $person->id);

            $set = $this->store->execute([
                'organisation_id' => $organisationId,
                'scope_type' => $perimeter->scopeType,
                'scope_id' => $perimeter->scopeId,
                'user_id' => $person->id,
                'is_prepared_in_browser' => true,
            ], $decisions, $digests);

            return ['set' => $set, 'left_out' => $leftOut];
        });
    }

    /**
     * @param  list<ReviewDecisionData>  $decisions
     * @param  array<string, string>  $leftOut
     * @return list<ReviewDecisionData>
     */
    private function without(array $decisions, array $leftOut): array
    {
        return array_values(array_filter($decisions, static fn (ReviewDecisionData $decision): bool => ! isset($leftOut[$decision->proposalId ?? $decision->gapId ?? ''])));
    }
}
