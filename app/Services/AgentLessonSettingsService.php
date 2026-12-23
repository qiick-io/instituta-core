<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\ScopeTypeEnum;
use App\Data\AgentLessonSettingsData;
use App\Enums\AgentLessonSignalEnum;
use App\Models\Setting;

/** Reads every lesson switch of a product in one query, from the primary. */
final readonly class AgentLessonSettingsService
{
    public function forProduct(string $organisationId, string $productId): AgentLessonSettingsData
    {
        $values = $this->values($organisationId, $productId);
        $signals = [];
        foreach (AgentLessonSignalEnum::cases() as $signal) {
            $signals[$signal->value] = ($values[$signal->settingKey()] ?? null) === true;
        }
        $limit = $values[AgentLessonService::DAILY_DRAFT_LIMIT] ?? null;

        return new AgentLessonSettingsData(
            isCaptureEnabled: ($values[AgentLessonService::CAPTURE_ENABLED] ?? null) === true,
            isRecallEnabled: ($values[AgentLessonService::RECALL_ENABLED] ?? null) === true,
            signals: $signals,
            dailyDraftLimit: is_int($limit) ? $limit : AgentLessonService::DEFAULT_DAILY_DRAFT_LIMIT,
        );
    }

    /** @return array<string, mixed> Stored values by setting key, without defaults. */
    public function values(string $organisationId, string $productId): array
    {
        return Setting::query()->useWritePdo()
            ->where('scope', ScopeTypeEnum::Product->value)->where('scope_id', $productId)
            ->where('organisation_id', $organisationId)->where('group', AgentLessonService::GROUP)
            ->get(['key', 'value'])->mapWithKeys(static fn (Setting $setting): array => [$setting->key => $setting->value])->all();
    }
}
