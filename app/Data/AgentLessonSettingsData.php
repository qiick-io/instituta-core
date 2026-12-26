<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AgentLessonSignalEnum;
use App\Services\AgentLessonService;

/** The lesson switches in effect for one product, or as defaults for a client or an organisation. */
final readonly class AgentLessonSettingsData
{
    /** @param array<string, bool> $signals Automatic drafts by signal value. */
    public function __construct(
        public bool $isCaptureEnabled,
        public bool $isRecallEnabled,
        public array $signals,
        public int $dailyDraftLimit,
        public int $openDraftLimit,
    ) {}

    /** @param array<string, bool|int> $values Values by setting key. */
    public static function fromValues(array $values): self
    {
        $signals = [];
        foreach (AgentLessonSignalEnum::cases() as $signal) {
            $signals[$signal->value] = $values[$signal->settingKey()] === true;
        }

        return new self(
            isCaptureEnabled: $values[AgentLessonService::CAPTURE_ENABLED] === true,
            isRecallEnabled: $values[AgentLessonService::RECALL_ENABLED] === true,
            signals: $signals,
            dailyDraftLimit: (int) ($values[AgentLessonService::DAILY_DRAFT_LIMIT] ?? AgentLessonService::DEFAULT_DAILY_DRAFT_LIMIT),
            openDraftLimit: (int) ($values[AgentLessonService::OPEN_DRAFT_LIMIT] ?? AgentLessonService::DEFAULT_OPEN_DRAFT_LIMIT),
        );
    }

    /** @return list<string> */
    public function enabledSignals(): array
    {
        return array_keys(array_filter($this->signals));
    }

    /** @return array{is_capture_enabled: bool, is_recall_enabled: bool, signals: array<string, bool>, daily_draft_limit: int} */
    public function toArray(): array
    {
        return [
            'is_capture_enabled' => $this->isCaptureEnabled,
            'is_recall_enabled' => $this->isRecallEnabled,
            'signals' => $this->signals,
            'daily_draft_limit' => $this->dailyDraftLimit,
        ];
    }
}
