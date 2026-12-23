<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ClientTypeDisplayEnum;
use App\Enums\OffboardingStatusEnum;
use App\Services\BrainUsageTotalsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Decides once a day which client labels at least three people used in the last 30 days. Agents
 * count as the person who owns them. Only the decision is stored, never a person or a count.
 */
final class RefreshClientTypeGroupsAction
{
    private const int MINIMUM_PEOPLE = 3;

    /** A single hidden label could be found by subtraction from the total. */
    private const int MINIMUM_COMBINED_TYPES = 2;

    private const int WINDOW_DAYS = 30;

    public function __construct(private readonly BrainUsageTotalsService $totals) {}

    public function execute(): void
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $current = DB::table('brain_client_type_groups')->where('day', $today->toDateString())->distinct()->pluck('organisation_id')->flip();

        foreach (DB::table('organisations')->orderBy('id')->pluck('id') as $organisationId) {
            if ($current->has($organisationId)) {
                continue;
            }

            DB::transaction(function () use ($organisationId, $today): void {
                // Before the calls are read: a decision from before a client erasure must not be written after it.
                $this->totals->shareOrganisation($organisationId);
                $rows = [];
                foreach (self::displays($this->peopleByClientType($organisationId, $today->subDays(self::WINDOW_DAYS))) as $clientType => $display) {
                    $rows[] = ['organisation_id' => $organisationId, 'client_type' => $clientType, 'display' => $display->value, 'day' => $today->toDateString()];
                }

                DB::table('brain_client_type_groups')->where('organisation_id', $organisationId)->delete();
                DB::table('brain_client_type_groups')->insert($rows);
            }, attempts: 3);
        }
    }

    /**
     * Combines small labels, then the next smallest ones, until the combination has enough people and labels.
     *
     * @param  array<string, list<int>>  $people  User IDs by client label.
     * @return array<string, ClientTypeDisplayEnum>
     */
    public static function displays(array $people): array
    {
        uasort($people, static fn (array $left, array $right): int => count($left) <=> count($right));
        $combined = [];
        $combinedPeople = [];
        foreach ($people as $clientType => $users) {
            $isCombinationSafe = $combined === []
                || (count($combined) >= self::MINIMUM_COMBINED_TYPES && count($combinedPeople) >= self::MINIMUM_PEOPLE);
            if (count($users) >= self::MINIMUM_PEOPLE && $isCombinationSafe) {
                break;
            }
            $combined[] = $clientType;
            $combinedPeople += array_flip($users);
        }

        // One combination of everything says no more than the total.
        $combinedDisplay = count($combined) === count($people) ? ClientTypeDisplayEnum::Hidden : ClientTypeDisplayEnum::Small;
        $displays = array_fill_keys(array_keys($people), ClientTypeDisplayEnum::Own);

        return [...$displays, ...array_fill_keys($combined, $combinedDisplay)];
    }

    /**
     * Only people whose calls are in the daily totals count: the exclusions are those of the rollup.
     *
     * @return array<string, list<int>>
     */
    private function peopleByClientType(string $organisationId, CarbonImmutable $since): array
    {
        $people = [];
        // A call is counted after it was made, so the indexed column bounds the scan.
        $rows = DB::table('contract_calls')
            ->leftJoin('principals', 'principals.id', '=', 'contract_calls.principal_id')
            ->leftJoin('principals as owners', 'owners.id', '=', 'principals.owner_principal_id')
            ->where('contract_calls.organisation_id', $organisationId)
            ->where('contract_calls.rolled_up_at', '>=', $since)
            ->where('contract_calls.called_at', '>=', $since)
            ->leftJoin('products', 'products.id', '=', DB::raw('coalesce(contract_calls.target_product_id, contract_calls.product_id)'))
            ->whereIn('contract_calls.tool_or_endpoint', array_keys(RollUpBrainUsageAction::OPERATIONS))
            ->whereNotNull('contract_calls.client_type')
            ->where(static fn (Builder $answered) => $answered->whereNotNull('contract_calls.sections')
                ->orWhereNotIn('contract_calls.tool_or_endpoint', array_keys(RollUpBrainUsageAction::OPERATIONS, RollUpBrainUsageAction::ANSWERED_OPERATION, true)))
            ->whereNotExists(static fn (Builder $erased) => $erased->selectRaw('1')->from('offboarding_requests')
                ->where('status', OffboardingStatusEnum::Erased->value)
                ->whereRaw('offboarding_requests.company_id = coalesce(products.company_id, contract_calls.company_id)'))
            ->distinct()
            ->selectRaw('contract_calls.client_type, coalesce(principals.user_id, owners.user_id) as user_id')
            ->get();
        foreach ($rows as $row) {
            $people[$row->client_type] ??= [];
            if ($row->user_id !== null) {
                $people[$row->client_type][] = (int) $row->user_id;
            }
        }

        return $people;
    }
}
