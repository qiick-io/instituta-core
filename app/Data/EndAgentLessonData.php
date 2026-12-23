<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AgentLessonEndingEnum;

/** A reviewer's decision to close a lesson. References are item IDs, URIs, stable keys or paths. */
final readonly class EndAgentLessonData
{
    /** @param list<string> $caseItemIds The task records the reviewer checked. Promotion only. */
    public function __construct(
        public AgentLessonEndingEnum $ending,
        public ?string $reference,
        public array $caseItemIds,
        public ?string $improvementReference,
        public ?string $note,
    ) {}
}
