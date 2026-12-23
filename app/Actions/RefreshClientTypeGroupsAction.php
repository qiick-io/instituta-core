<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ClientTypeDisplayEnum;
use Carbon\CarbonImmutable;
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

    public function execute(): void
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $current = DB::table('brain_client_type_groups')->where('day', $today->toDateString())->distinct()->pluck('organisation_id')->flip();

        foreach (DB::table('organisations')->orderBy('id')->pluck('id') as $organisationId) {
            if ($current->has($organisationId)) {
                continue;
            }

            $rows = [];
            foreach (self::displays($this->peopleByClientType($organisationId, $today->subDays(self::WINDOW_DAYS))) as $clientType => $display) {
                $rows[] = ['organisation_id' => $organisationId, 'client_type' => $clientType, 'display' => $display->value, 'day' => $today->toDateString()];
            }

            DB::transaction(function () use ($organisationId, $rows): void {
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

    /** @return array<string, list<int>> */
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
            ->whereIn('contract_calls.tool_or_endpoint', array_keys(RollUpBrainUsageAction::OPERATIONS))
            ->whereNotNull('contract_calls.client_type')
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
