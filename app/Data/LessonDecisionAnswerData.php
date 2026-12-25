<?php

declare(strict_types=1);

namespace App\Data;

/** The answer about one lesson that a person confirms with a decision set. The page suggests that it keeps every check. */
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
