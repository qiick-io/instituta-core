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
 * It decides nothing: the person reads every change on the confirmation page and confirms once.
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
     * @return ReviewDecisionSet|array<string, string> The set, or the reason for each proposal that cannot be part of it.
     *
     * @throws ContractException
     */
    public function execute(PerimeterData $perimeter, User $person, array $decisions): ReviewDecisionSet|array
    {
        $organisationId = $this->scopeColumns->columnsFor($perimeter)[0];

        return DB::transaction(function () use ($perimeter, $person, $decisions, $organisationId): ReviewDecisionSet|array {
            Organisation::query()->lockForUpdate()->findOrFail($organisationId);
            $proposalIds = array_values(array_filter(array_map(static fn (ReviewDecisionData $decision): ?string => $decision->proposalId, $decisions)));
            $candidates = $this->sets->candidates($perimeter, $person, $proposalIds);
            $refused = [
                ...array_fill_keys(array_diff($proposalIds, array_keys($candidates)), ReviewBlockEnum::ChangeUnavailable->value),
                ...array_column(ReviewDecisionSetService::refusals($decisions, $candidates), 'reason', 'proposal_id'),
            ];
            if ($refused !== []) {
                return $refused;
            }

            // Selecting again replaces the list this person left unconfirmed, so going back never uses up the limit.
            ReviewDecisionSet::query()->where('organisation_id', $organisationId)->where('user_id', $person->id)
                ->where('is_prepared_in_browser', true)->where('state', ReviewDecisionSetStateEnum::Waiting)->delete();
            ReviewDecisionSetService::assertBelowLimit((string) $organisationId, $person->id);

            return $this->store->execute([
                'organisation_id' => $organisationId,
                'scope_type' => $perimeter->scopeType,
                'scope_id' => $perimeter->scopeId,
                'user_id' => $person->id,
                'is_prepared_in_browser' => true,
            ], $decisions, array_column($candidates, 'digest', 'id'));
        });
    }
}
