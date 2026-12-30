<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonDraftRateService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use App\Services\Mcp\McpAgentBriefingService;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

/** Saves the lesson switches of a product, or the defaults of a client or organisation, with their audit entries. */
final readonly class UpdateAgentLessonSettingsAction
{
    public function __construct(
        private SettingsContract $settings,
        private AgentLessonSettingsService $current,
        private ActivityEventLoggerService $audit,
    ) {}

    /**
     * @param  array<string, bool|int|null>  $values  Setting keys to change. Null follows the scope above again. Other switches keep their value.
     * @param  bool  $shouldApplyBelow  Also makes every client and product below follow this scope for these keys.
     * @return list<Setting> The own values below that were removed.
     */
    public function execute(Organisation|Company|Product $scope, array $values, ?User $actor, bool $shouldApplyBelow = false): array
    {
        return DB::transaction(function () use ($scope, $values, $actor, $shouldApplyBelow): array {
            // One writer at a time in the organisation, so the audited old values are the ones this change replaced.
            $organisationId = AgentLessonSettingsService::organisationId($scope);
            Organisation::query()->lockForUpdate()->findOrFail($organisationId);
            $rateSettings = array_intersect_key($values, array_flip([AgentLessonService::DRAFT_RATE_PER_HOUR, AgentLessonService::DRAFT_BURST]));
            if ($scope instanceof Organisation && $rateSettings !== []) {
                [$oldRate, $oldBurst] = $this->current->sharedDraftLimits($organisationId);
                $newRate = $rateSettings[AgentLessonService::DRAFT_RATE_PER_HOUR] ?? $oldRate;
                $newBurst = $rateSettings[AgentLessonService::DRAFT_BURST] ?? $oldBurst;
                if ($newRate !== $oldRate || $newBurst !== $oldBurst) {
                    app(AgentLessonDraftRateService::class)->settleSettingsChange($organisationId, $oldRate, $oldBurst, (int) $newBurst);
                }
            }

            $this->write($scope, $organisationId, $values, $actor);
            $removed = $shouldApplyBelow
                ? array_values($this->current->overridesBelow($scope)->whereIn('key', array_keys($values))->all())
                : [];

            foreach (collect($removed)->groupBy('scope_id') as $scopeId => $settings) {
                $below = $this->current->scope((string) $scopeId);
                if ($below !== null) {
                    $this->write($below, $organisationId, array_fill_keys($settings->pluck('key')->all(), null), $actor);
                }
            }

            $productIds = match (true) {
                $scope instanceof Product => [$scope->id],
                $scope instanceof Company => $scope->products()->pluck('id')->all(),
                default => Product::query()->whereIn('company_id', Company::query()->select('id')->where('organisation_id', $scope->id))->pluck('id')->all(),
            };
            DB::afterCommit(static fn () => array_map(McpAgentBriefingService::forgetDuties(...), $productIds));

            return $removed;
        });
    }

    /** @param array<string, bool|int|null> $values */
    private function write(Organisation|Company|Product $scope, string $organisationId, array $values, ?User $actor): void
    {
        $own = $this->current->own($scope);
        $changes = [];
        foreach ($values as $key => $value) {
            $previous = $own[$key] ?? null;
            if ($previous !== $value) {
                // Null in the audit entry means that the scope followed, or now follows, the one above.
                $changes[$key] = ['old' => $previous, 'new' => $value];
            }
        }
        if ($changes === []) {
            return;
        }

        $scopeType = AgentLessonSettingsService::scopeType($scope);
        $this->settings->set(array_intersect_key($values, $changes), ScopeRef::of($scopeType->value, $scope->id, $organisationId));
        $this->audit->logDurably('brain', 'lesson.settings_updated', 'lesson.settings_updated', $actor, [
            'organisation_id' => $organisationId,
            ...match (true) {
                $scope instanceof Company => ['company_id' => $scope->id],
                $scope instanceof Product => ['product_id' => $scope->id],
                default => [],
            },
            'changes' => $changes,
        ], $scope);
    }
}
