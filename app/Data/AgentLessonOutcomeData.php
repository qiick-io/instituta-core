<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use Illuminate\Support\Str;

/** An agent's report about a published lesson, with an optional screened short reason. */
final readonly class AgentLessonOutcomeData
{
    public const int MAX_REASON_LENGTH = 200;

    private const array FIELDS = ['lesson_id', 'outcome', 'session', 'occurrence_ref', 'was_delivered_first', 'reason'];

    private function __construct(
        public string $lessonId,
        public AgentLessonOutcomeEnum $outcome,
        public string $session,
        /** Null when the outcome stands on the session alone. */
        public ?string $taskReference,
        public ?bool $wasDeliveredFirst,
        public ?string $reason,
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
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson: send only lesson_id, outcome, session, optional occurrence_ref, was_delivered_first and reason.');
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
        $reason = self::parseReason($fields['reason'] ?? null);

        return new self(strtolower($lessonId), $outcome, strtolower($session), $reference, $wasDeliveredFirst, $reason);
    }

    private static function parseReason(mixed $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        if (! is_string($reason)) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson.reason: send a string of at most 200 characters, or omit it.');
        }

        $trimmed = trim($reason);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > self::MAX_REASON_LENGTH) {
            throw new ContractException(ContractErrorCodeEnum::ValidationFailed, 'lesson.reason: use at most 200 characters.');
        }

        return $trimmed;
    }
}
