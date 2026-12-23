<?php

declare(strict_types=1);

namespace App\Data;

/** The lesson switches of one product. */
final readonly class AgentLessonSettingsData
{
    /** @param array<string, bool> $signals Automatic drafts by signal value. */
    public function __construct(
        public bool $isCaptureEnabled,
        public bool $isRecallEnabled,
        public array $signals,
        public int $dailyDraftLimit,
    ) {}

    /** @return list<string> */
    public function enabledSignals(): array
    {
        return array_keys(array_filter($this->signals));
    }
}
