<?php

declare(strict_types=1);

namespace App\Data;

/** What a person answers about a lesson before they approve it in a decision set, alone or for several at once. */
final readonly class LessonDecisionAnswerData
{
    public function __construct(
        public bool $isRemovingCheck,
        #[\SensitiveParameter] public ?string $note,
    ) {}

    /** A removed check needs an explanation, as on the lesson page. */
    public function isComplete(): bool
    {
        return ! $this->isRemovingCheck || trim((string) $this->note) !== '';
    }
}
