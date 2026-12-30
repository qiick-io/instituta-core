<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use Illuminate\Support\Str;

/** An agent's report about a published lesson. It has no free text, so nothing needs screening. */
final readonly class AgentLessonOutcomeData
{
    private const array FIELDS = ['lesson_id', 'outcome', 'session', 'occurrence_ref', 'was_delivered_first'];

    private function __construct(
        public string $lessonId,
        public AgentLessonOutcomeEnum $outcome,
        public string $session,
        /** Null when the outcome stands on the session alone. */
        public ?string $taskReference,
        public ?bool $wasDeliveredFirst,
    ) {}

    public static function fromInput(mixed $input): self
    {
        $fields = is_array($input) ? $input : [];
        $lessonId = $fields['lesson_id'] ?? null;
        $outcome = is_string($fields['outcome'] ?? null) ? AgentLessonOutcomeEnum::tryFrom($fields['outcome']) : null;
        $session = $fields['session'] ?? null;
        $hasReference = ($fields['occurrence_ref'] ?? null) !== null;
        $reference = $hasReference ? AgentLessonSignalData::taskReference($fields['occurrence_ref']) : null;
        $wasDeliveredFirst = $fields['was_delivered_first'] ?? null;
        if (array_diff(array_keys($fields), self::FIELDS) !== []) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson: send only lesson_id, outcome, session, optional occurrence_ref and was_delivered_first.');
        }
        if (! is_string($lessonId) || ! Str::isUuid($lessonId)) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson.lesson_id: send the published lesson UUID.');
        }
        if ($outcome === null) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson.outcome: use repeated, new_mistake, helped, applied or not_helped.');
        }
        if (! is_string($session) || ! Str::isUuid($session)) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson.session: send the instituta_context session UUID of the task.');
        }
        if ($hasReference && $reference === null) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson.occurrence_ref: send an item ID, URI, stable key or path, or omit it.');
        }
        if ($wasDeliveredFirst !== null && ! is_bool($wasDeliveredFirst)) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson.was_delivered_first: send true or false.');
        }

        return new self(strtolower($lessonId), $outcome, strtolower($session), $reference, $wasDeliveredFirst);
    }
}
