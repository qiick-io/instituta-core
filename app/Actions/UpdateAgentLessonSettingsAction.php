<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use App\Services\Mcp\McpAgentBriefingService;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

/** Saves the lesson switches of a product with their audit entry, for the settings page and the console. */
final readonly class UpdateAgentLessonSettingsAction
{
    public function __construct(
        private SettingsContract $settings,
        private AgentLessonSettingsService $current,
        private ActivityEventLoggerService $audit,
    ) {}

    /** @param array<string, bool|int> $values Setting keys to change. Other switches keep their value. */
    public function execute(Product $product, array $values, ?User $actor): void
    {
        DB::transaction(function () use ($product, $values, $actor): void {
            // One writer at a time, so the audited old values are the ones this change replaced.
            Product::query()->lockForUpdate()->findOrFail($product->id);
            $organisationId = Company::query()->findOrFail($product->company_id)->organisation_id;
            $stored = $this->current->values($organisationId, $product->id, shouldLock: true);
            $changes = [];
            foreach ($values as $key => $value) {
                $previous = $stored[$key] ?? ($key === AgentLessonService::DAILY_DRAFT_LIMIT ? AgentLessonService::DEFAULT_DAILY_DRAFT_LIMIT : false);
                if ($previous !== $value) {
                    $changes[$key] = ['old' => $previous, 'new' => $value];
                }
            }
            if ($changes === []) {
                return;
            }

            $this->settings->set(array_intersect_key($values, $changes), ScopeRef::of('product', $product->id, $organisationId));
            $this->audit->logDurably('brain', 'lesson.settings_updated', 'lesson.settings_updated', $actor, [
                'organisation_id' => $organisationId,
                'product_id' => $product->id,
                'changes' => $changes,
            ], $product);
            DB::afterCommit(static fn () => McpAgentBriefingService::forgetDuties($product->id));
        });
    }
}
